<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Block;

use Magento\Framework\Escaper;
use Magento\Framework\View\Element\Template\Context;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Block\OriginTrial;
use Panth\AiVisibility\Model\Config;
use PHPUnit\Framework\TestCase;

/**
 * WebMCP origin trial meta tag in the storefront head (1.3, experimental).
 */
class OriginTrialTest extends TestCase
{
    private const TEMPLATE = __DIR__ . '/../../../view/frontend/templates/origin_trial.phtml';

    private const TOKEN = 'QXBwVG9rZW5Gb3JUZXN0cw+/AAAA==';

    /**
     * @var array<int, int|null>
     */
    private array $tokenReads = [];

    private function block(
        bool $enabled = true,
        bool $webmcp = true,
        string $token = self::TOKEN,
        int $storeId = 2,
        bool $storeFails = false
    ): OriginTrial {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn($storeId);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        if ($storeFails) {
            $storeManager->method('getStore')->willThrowException(new \RuntimeException('no store'));
        } else {
            $storeManager->method('getStore')->willReturn($store);
        }
        $context = $this->createStub(Context::class);
        $context->method('getStoreManager')->willReturn($storeManager);

        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturnCallback(fn ($id = null) => $id === 2 && $enabled);
        $config->method('webmcpEnabled')->willReturn($webmcp);
        $config->method('webmcpOriginTrialToken')->willReturnCallback(
            function ($id = null) use ($token) {
                $this->tokenReads[] = $id;
                return $token;
            }
        );
        return new OriginTrial($context, $config);
    }

    /**
     * Real escaper without the global object manager (Laminas escaper + inline translation off)
     */
    private function escaper(): Escaper
    {
        $escaper = new Escaper();
        $ref = new \ReflectionProperty(Escaper::class, 'escaper');
        $ref->setAccessible(true);
        $ref->setValue($escaper, new \Magento\Framework\ZendEscaper());
        $inline = $this->createStub(\Magento\Framework\Translate\InlineInterface::class);
        $inline->method('isAllowed')->willReturn(false);
        $translate = new \ReflectionProperty(Escaper::class, 'translateInline');
        $translate->setAccessible(true);
        $translate->setValue($escaper, $inline);
        return $escaper;
    }

    private function render(OriginTrial $block, ?Escaper $escaper = null): string
    {
        $escaper = $escaper ?? $this->escaper();
        ob_start();
        try {
            (static function (OriginTrial $block, Escaper $escaper, string $file): void {
                include $file;
            })($block, $escaper, self::TEMPLATE);
        } finally {
            $html = (string)ob_get_clean();
        }
        return $html;
    }

    public function testTokenIsReadForTheCurrentStoreView(): void
    {
        $this->assertSame(self::TOKEN, $this->block()->getToken());
        $this->assertSame([2], $this->tokenReads);
    }

    public function testMetaTagWhenEnabledWithToken(): void
    {
        $html = trim($this->render($this->block()));
        $this->assertSame(1, preg_match('#^<meta http-equiv="origin-trial" content="([^"<>]+)"/>$#', $html, $m), $html);
        // Base64 + / = may be written as character references; the browser reads the same token.
        $this->assertSame(self::TOKEN, html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5));
    }

    /**
     * @return array<string, array{0: bool, 1: bool, 2: string, 3: bool}>
     */
    public static function absentProvider(): array
    {
        return [
            'module disabled for the store' => [false, true, self::TOKEN, false],
            'webmcp off' => [true, false, self::TOKEN, false],
            'no token' => [true, true, '', false],
            'store lookup fails' => [true, true, self::TOKEN, true],
        ];
    }

    /**
     * @dataProvider absentProvider
     * @param bool $enabled
     * @param bool $webmcp
     * @param string $token
     * @param bool $storeFails
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('absentProvider')]
    public function testNothingPrinted(bool $enabled, bool $webmcp, string $token, bool $storeFails): void
    {
        $block = $this->block($enabled, $webmcp, $token, 2, $storeFails);
        $this->assertSame('', $block->getToken());
        $this->assertSame('', trim($this->render($block)));
    }

    public function testDisabledStoreNeverReadsTheToken(): void
    {
        $this->block(false)->getToken();
        $this->block(true, false)->getToken();
        $this->assertSame([], $this->tokenReads);
    }

    public function testTemplateEscapesTheAttribute(): void
    {
        // The Config getter only lets base64 through; the template still escapes on its own.
        $html = $this->render($this->block(true, true, 'a"><script>x</script>&'));
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('"><', $html);
        $this->assertSame(1, preg_match('#content="([^"<>]+)"/>#', $html, $m), $html);
        $this->assertSame('a"><script>x</script>&', html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5));
    }
}
