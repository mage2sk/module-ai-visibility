<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Model\Config\Backend;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\Config\Backend\OriginTrialToken;
use PHPUnit\Framework\TestCase;

/**
 * Chrome origin trial token: a pasted meta tag or wrapped token is cleaned, anything else is refused.
 */
class OriginTrialTokenTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function accepted(): array
    {
        return [
            'empty' => ['', ''],
            'only whitespace' => ["  \n\t ", ''],
            'plain token' => ['AAAAtest==', 'AAAAtest=='],
            'trimmed' => ["  AAAAtest==\n", 'AAAAtest=='],
            'wrapped with newlines' => ["AAAA\nBBBB\r\nCC+/", 'AAAABBBBCC+/'],
            'inner spaces' => ['AAAA BBBB', 'AAAABBBB'],
            'whole meta tag' => ['<meta http-equiv="origin-trial" content="AAAA">', 'AAAA'],
            'meta tag single quotes' => ["<meta http-equiv='origin-trial' content='AB/+CD=='>", 'AB/+CD=='],
            'meta tag content first, wrapped' => ["<META CONTENT=\"AAAA\nBBBB\" http-equiv=\"origin-trial\" />", 'AAAABBBB'],
            'max length' => [str_repeat('A', 2048), str_repeat('A', 2048)],
        ];
    }

    /**
     * @dataProvider accepted
     * @param string $raw
     * @param string $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('accepted')]
    public function testAcceptedValuesAreNormalised(string $raw, string $expected): void
    {
        $this->assertSame($expected, OriginTrialToken::normalize($raw));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refused(): array
    {
        return [
            'three pads' => ['AAAA===', 'may only contain'],
            'attribute breakout' => ['AAAA"><script>x</script>', 'may only contain'],
            'base64url characters' => ['AAAA-_BB', 'may only contain'],
            'pad in the middle' => ['AA=AA', 'may only contain'],
            'meta tag without content' => ['<meta http-equiv="origin-trial">', 'paste only the token'],
            'meta tag with a bad token' => ['<meta http-equiv="origin-trial" content="A<B">', 'may only contain'],
            'too long' => [str_repeat('A', 2049), 'longer than 2048'],
        ];
    }

    /**
     * @dataProvider refused
     * @param string $raw
     * @param string $message
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function testInvalidValuesAreRefusedWithAClearMessage(string $raw, string $message): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        OriginTrialToken::normalize($raw);
    }

    public function testEverySavedTokenIsOneTheStorefrontPrints(): void
    {
        foreach (self::accepted() as [$raw]) {
            $saved = OriginTrialToken::normalize($raw);
            $scope = $this->createStub(ScopeConfigInterface::class);
            $scope->method('getValue')->willReturn($saved);
            $config = new Config($scope, $this->createStub(StoreManagerInterface::class));
            $this->assertSame($saved, $config->webmcpOriginTrialToken(1));
        }
    }
}
