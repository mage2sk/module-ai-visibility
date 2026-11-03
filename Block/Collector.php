<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Block;

use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Panth\AiVisibility\Api\SourceClassifierInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\Source\WebmcpTools;
use Panth\AiVisibility\Service\Learning\ProbableAi;

/**
 * Storefront AI visit snippet (Hyva and Luma).
 *
 * Renders an inert JSON config block plus a small vanilla JS snippet through SecureHtmlRenderer,
 * so Magento CSP adds the script hash / nonce and the snippet runs under a strict policy. The
 * output holds no visitor data, so it is safe in the full page cache.
 *
 * The snippet sends at most one AI/candidate beacon per browser session (a direct landing beacon
 * does not prevent a later AI beacon), never sends full referrer URLs or query strings: only the
 * referrer host name, the utm_source value and the landing path.
 *
 * Direct deep landings (no referrer, no utm_source, not the home page, once per session): the
 * landing sample (config r) decides whether the collector stores the landing (s = 1). While the
 * store's hidden traffic model can tag probable AI visits (config q, ProbableAi::canTag()), the
 * other landings are sent too with s = 0, for the probable AI check only (nothing is stored).
 * q lives in the full page cache, so it switches on with the next cache refresh after the model
 * becomes active.
 *
 * WebMCP (1.3, experimental): when webmcp/enabled = 1 the config gains "wm" and the snippet injects
 * webmcp.js (one async script element, same-origin static file) on every page view, but only in
 * browsers that expose document.modelContext or navigator.modelContext; other browsers download
 * nothing. "wm" holds store-level values only (URLs, store code, tool list), no session data.
 */
class Collector extends Template
{
    public const CONFIG_ELEMENT_ID = 'panth-aiv-cfg';

    /**
     * Vanilla JS, no dependencies. Config keys: u collect URL, h host => code, s utm => code,
     * c candidate regex ('' = discovery off), n non-AI hosts, r landing sample rate (0-100),
     * q 1 = also send unsampled direct landings for the probable AI check, wm WebMCP loader (only u is
     * read here). The loader runs before the once-per-session beacon logic, so on every page view;
     * script elements created by script are async by default.
     */
    public const SCRIPT = <<<'JS'
(function(){var w=window,d=document;try{var M=d.modelContext||navigator.modelContext,W;if(M&&!w.panthWm){
W=JSON.parse(d.getElementById('panth-aiv-cfg').textContent).wm;if(W){w.panthWm=M=d.createElement('script');M.src=W.u;
d.head.append(M)}}}catch(z){}function run(){try{var e=d.getElementById('panth-aiv-cfg'),s=w.sessionStorage,
k='panth_aiv',v;if(!e||!w.fetch||!s)return;v=s.getItem(k);if(v==='2')return;var c=JSON.parse(e.textContent),
l=w.location,h='',u='',p=(l.pathname||'/').slice(0,512),t='',x,re,m=0,b;try{x=new URL(d.referrer);
if(/^https?:$/.test(x.protocol))h=x.hostname.toLowerCase()}catch(z){}if(h&&h===l.hostname.toLowerCase())return;
try{u=(new URLSearchParams(l.search).get('utm_source')||'').trim().toLowerCase()}catch(z){}
if(!/^[a-z0-9._-]{1,64}$/.test(u))u='';function has(m,y){return Object.prototype.hasOwnProperty.call(m,y)}
function known(y){for(;y;){if(has(c.h,y))return 1;var i=y.indexOf('.');if(i<0)return 0;y=y.slice(i+1)}return 0}
function non(y){return c.n.some(function(n){if(n.slice(-2)==='.*'){n=n.slice(0,-1);
return y.indexOf(n)===0||y.indexOf('.'+n)>=0}return y===n||y.slice(-n.length-1)==='.'+n})}
re=c.c?new RegExp(c.c,'i'):0;if((h&&known(h))||(u&&has(c.s,u)))t='ai';
else if(re&&((h&&!non(h)&&re.test(h))||(u&&re.test(u))))t='cand';
else if(!h&&!u&&!v&&p!=='/'){m=Math.random()*100<c.r?1:0;if(m||c.q)t='land'}if(!t)return;
s.setItem(k,t==='land'?'1':'2');b=t==='land'?{t:t,p:p}:{t:t,h:h,u:u,p:p};if(t==='land')b.s=m;
fetch(c.u,{method:'POST',body:JSON.stringify(b),keepalive:true,
credentials:'same-origin',headers:{'Content-Type':'text/plain'}}).catch(function(){})}catch(z){}}
function idle(){w.requestIdleCallback?w.requestIdleCallback(run,{timeout:3000}):setTimeout(run,1)}
d.readyState==='complete'?idle():w.addEventListener('load',idle)})();
JS;

    /**
     * @param Context $context
     * @param Config $config
     * @param SourceClassifierInterface $sourceClassifier
     * @param SecureHtmlRenderer $secureRenderer
     * @param ProbableAi $probableAi
     * @param ModuleManager $moduleManager
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly SourceClassifierInterface $sourceClassifier,
        private readonly SecureHtmlRenderer $secureRenderer,
        private readonly ProbableAi $probableAi,
        private readonly ModuleManager $moduleManager,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Whether the snippet is rendered for the current store view
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        try {
            $storeId = (int)$this->_storeManager->getStore()->getId();
            return $this->config->isEnabled($storeId) && $this->config->trackVisits();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Collector URL for the current store view
     *
     * @return string
     */
    public function getCollectUrl(): string
    {
        return $this->getUrl('panth_aiv/collect/index', ['_secure' => $this->getRequest()->isSecure()]);
    }

    /**
     * JSON config for the snippet, safe to place inside a script element
     *
     * @return string
     */
    public function getConfigJson(): string
    {
        $client = $this->sourceClassifier->clientConfig();
        $config = [
            'u' => $this->getCollectUrl(),
            'h' => (object)($client['hosts'] ?? []),
            's' => (object)($client['utm'] ?? []),
            'c' => $this->config->discoveryEnabled() ? (string)($client['candidateRegex'] ?? '') : '',
            'n' => array_values($client['nonAiHosts'] ?? []),
            'r' => $this->config->landingSampleRate(),
            'q' => $this->probableTagging() ? 1 : 0,
        ];
        $webmcp = $this->webmcpConfig();
        if ($webmcp !== null) {
            $config['wm'] = $webmcp;
        }
        return (string)json_encode(
            $config,
            JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
    }

    /**
     * WebMCP loader config, null when shop tools are off or no usable tool is left
     *
     * Keys: u webmcp.js static URL (theme and locale aware), t tools, n max results, g GraphQL URL (the store
     * is chosen by the Store header), sc store code, b store link base URL (all storefront paths are
     * built from it), k 1 = count tool calls. Same values for every visitor: safe in the full page cache.
     * The GraphQL tools are dropped when Magento_CatalogGraphQl is disabled (get_cart still works).
     *
     * @return array|null
     */
    private function webmcpConfig(): ?array
    {
        try {
            if (!$this->config->webmcpEnabled()) {
                return null;
            }
            $store = $this->_storeManager->getStore();
            if (!$this->config->isEnabled((int)$store->getId())) {
                return null;
            }
            $tools = $this->config->webmcpTools();
            if (!$this->moduleManager->isEnabled('Magento_CatalogGraphQl')) {
                $tools = array_diff($tools, WebmcpTools::GRAPHQL_TOOLS);
            }
            $tools = array_values($tools);
            if ($tools === []) {
                return null;
            }
            $secure = $this->getRequest()->isSecure();
            return [
                'u' => $this->getViewFileUrl('Panth_AiVisibility::js/webmcp.js'),
                't' => $tools,
                'n' => $this->config->webmcpMaxResults(),
                'g' => $store->getBaseUrl(UrlInterface::URL_TYPE_WEB, $secure) . 'graphql',
                'sc' => (string)$store->getCode(),
                'b' => $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $secure),
                'k' => $this->config->webmcpTrackCalls() ? 1 : 0,
            ];
        } catch (\Throwable $e) {
            $this->_logger->warning('AI Visibility: WebMCP loader config skipped: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Whether unsampled direct landings are worth sending for the probable AI check
     *
     * @return bool
     */
    private function probableTagging(): bool
    {
        try {
            return $this->probableAi->canTag((int)$this->_storeManager->getStore()->getId());
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The snippet as an inline script registered with Magento CSP
     *
     * @return string
     */
    public function renderScript(): string
    {
        return $this->secureRenderer->renderTag('script', [], self::SCRIPT, false);
    }
}
