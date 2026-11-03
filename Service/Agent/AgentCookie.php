<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Agent;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Service\AttributionCookie;
use Panth\AiVisibility\Service\ConsentChecker;
use Psr\Log\LoggerInterface;

/**
 * Signed first-party "browser agent" cookie (name panth_aiv_a).
 *
 * Set by the visit collector on the first WebMCP tool call of an agent session and refreshed by a later call
 * once its last call time is older than REFRESH_SECONDS; read by the order observer,
 * which stores channel "webmcp" when there is no confirmed AI referral. Signed exactly like the attribution
 * cookie (AttributionCookie::sign() / verifySigned(), same key); the payload {k: 'ag', ft, t} (first and last
 * tool call, unix UTC) lacks the attribution fields f, l, lt and lp, and has a different kind than the
 * probable AI cookie (k = 'pa'), so no cookie value is accepted as another. No personal data. HttpOnly,
 * SameSite=Lax, Secure on https, path '/', lifetime LIFETIME_DAYS; never written without cookie consent
 * when consent is respected. Deleted on customer logout (clear(), consent-independent), so a different
 * shopper ordering later in the same browser is not counted as a browser agent order.
 */
class AgentCookie
{
    public const COOKIE_NAME = 'panth_aiv_a';
    public const KIND = 'ag';
    public const LIFETIME_DAYS = 30;

    /**
     * A tag whose last call is older than this is refreshed on the next tool call (keeps t = the last call
     * within an hour, and the lifetime counting from it, without a Set-Cookie on every call)
     */
    public const REFRESH_SECONDS = 3600;

    /**
     * @param AttributionCookie $signer
     * @param CookieManagerInterface $cookieManager
     * @param CookieMetadataFactory $cookieMetadataFactory
     * @param ConsentChecker $consentChecker
     * @param RequestInterface $request
     * @param DateTime $dateTime
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly AttributionCookie $signer,
        private readonly CookieManagerInterface $cookieManager,
        private readonly CookieMetadataFactory $cookieMetadataFactory,
        private readonly ConsentChecker $consentChecker,
        private readonly RequestInterface $request,
        private readonly DateTime $dateTime,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Whether the cookie may be written for the current visitor (consent)
     *
     * @return bool
     */
    public function canWrite(): bool
    {
        return $this->consentChecker->canSetCookie();
    }

    /**
     * Create the cookie (first call) or refresh its last call time; no-op without consent or signing key
     *
     * @return void
     */
    public function touch(): void
    {
        try {
            if (!$this->canWrite()) {
                return;
            }
            $now = $this->now();
            $current = $this->read();
            // Keep the first call time of a tag that is still valid; a new tag starts now.
            $first = $current !== null ? min($current['first_at'], $now) : $now;
            $value = $this->signer->sign(['k' => self::KIND, 'ft' => $first, 't' => $now]);
            if ($value === '') {
                return;
            }
            $metadata = $this->cookieMetadataFactory->createPublicCookieMetadata()
                ->setDuration(self::LIFETIME_DAYS * 86400)
                ->setPath('/')
                ->setHttpOnly(true)
                ->setSecure($this->request->isSecure())
                ->setSameSite('Lax');
            $this->cookieManager->setPublicCookie(self::COOKIE_NAME, $value, $metadata);
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] browser agent cookie could not be set: ' . $e->getMessage());
        }
    }

    /**
     * Whether a valid tag should be refreshed: its last call is older than REFRESH_SECONDS
     *
     * @param array{first_at: int, last_at: int} $tag
     * @return bool
     */
    public function isStale(array $tag): bool
    {
        return (int)$tag['last_at'] + self::REFRESH_SECONDS < $this->now();
    }

    /**
     * Delete the cookie when the request carries one (customer logout); never needs consent, never throws
     *
     * @return void
     */
    public function clear(): void
    {
        try {
            $value = $this->cookieManager->getCookie(self::COOKIE_NAME);
            if (!is_string($value) || $value === '') {
                return;
            }
            $metadata = $this->cookieMetadataFactory->createCookieMetadata()->setPath('/');
            $this->cookieManager->deleteCookie(self::COOKIE_NAME, $metadata);
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] browser agent cookie could not be deleted: ' . $e->getMessage());
        }
    }

    /**
     * Valid, untampered, unexpired agent tag of the request, or null
     *
     * @return array{first_at: int, last_at: int}|null
     */
    public function read(): ?array
    {
        try {
            $value = $this->cookieManager->getCookie(self::COOKIE_NAME);
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        $tag = self::validPayload($this->signer->verifySigned($value));
        if ($tag === null || $tag['last_at'] + self::LIFETIME_DAYS * 86400 < $this->now()) {
            return null;
        }
        return $tag;
    }

    /**
     * Typed tag from a verified payload, or null when it is not an agent payload
     *
     * @param array|null $data
     * @return array{first_at: int, last_at: int}|null
     */
    public static function validPayload(?array $data): ?array
    {
        if ($data === null || ($data['k'] ?? null) !== self::KIND) {
            return null;
        }
        $first = $data['ft'] ?? null;
        $last = $data['t'] ?? null;
        if (!is_int($first) || !is_int($last) || $first <= 0 || $last < $first) {
            return null;
        }
        return ['first_at' => $first, 'last_at' => $last];
    }

    /**
     * Current unix time (UTC)
     *
     * @return int
     */
    private function now(): int
    {
        return (int)$this->dateTime->gmtTimestamp();
    }
}
