<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\DeepTest;

use Panth\AiVisibility\Service\Learning\ProbableCookie;
use PHPUnit\Framework\TestCase;

/**
 * Deep test F6 (1.2): compatibility of the test suite with PHPUnit 9 (Magento 2.4.7) and README accuracy for 1.2.
 */
class V12F6Test extends TestCase
{
    /**
     * Static methods of PHPUnit 9's TestCase: a test class that declares a method with one of these names is a
     * fatal error on PHPUnit 9 ("Cannot make static method ... non static"), which stops the whole suite.
     */
    private const PHPUNIT9_STATIC = [
        'any', 'never', 'once', 'atLeast', 'atLeastOnce', 'atMost', 'exactly', 'at',
        'returnValue', 'returnValueMap', 'returnArgument', 'returnCallback', 'returnSelf',
        'throwException', 'onConsecutiveCalls',
    ];

    private static function moduleDir(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function readme(): string
    {
        return (string)file_get_contents(self::moduleDir() . '/README.md');
    }

    public function testNoTestClassRedeclaresAStaticPhpunit9TestCaseMethod(): void
    {
        $pattern = '/function\s+(' . implode('|', self::PHPUNIT9_STATIC) . ')\s*\(/';
        $hits = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::moduleDir() . '/Test/Unit'));
        foreach ($files as $file) {
            if (substr((string)$file, -8) !== 'Test.php') {
                continue;
            }
            foreach (file((string)$file) as $no => $line) {
                if (preg_match($pattern, $line)) {
                    $hits[] = substr((string)$file, strlen(self::moduleDir()) + 1) . ':' . ($no + 1);
                }
            }
        }
        $this->assertSame([], $hits, 'These test methods break the whole suite on PHPUnit 9 (Magento 2.4.7)');
    }

    public function testReadmeNamesEveryCookieTheCollectorMaySet(): void
    {
        $this->assertStringContainsString(
            ProbableCookie::COOKIE_NAME,
            self::readme(),
            'The 1.2 "probable AI" cookie is not documented; "Data and privacy" says panth_aiv is the only cookie'
        );
    }

    public function testReadmeHasTheBotIpVerificationSectionItRefersTo(): void
    {
        $readme = self::readme();
        $this->assertStringContainsString('see Bot IP Verification', $readme);
        $this->assertMatchesRegularExpression('/^#+ .*Bot IP Verification/m', $readme);
    }

    public function testReadmeListsTheEleventhRule(): void
    {
        $readme = self::readme();
        $this->assertDoesNotMatchRegularExpression('/\bten rules\b/i', $readme, 'README still says ten rules');
        $this->assertMatchesRegularExpression('/spoof/i', $readme, 'Rule spoofed_bots (R11) is not in the README');
    }

    public function testReadmeSimulateDefaultDaysMatchesTheCommand(): void
    {
        $command = (string)file_get_contents(self::moduleDir() . '/Console/Command/SimulateCommand.php');
        $this->assertSame(1, preg_match("/OPT_DAYS, null, InputOption::VALUE_REQUIRED, '[^']*', '(\\d+)'/", $command, $m));
        $this->assertStringContainsString('simulate --days=' . $m[1], self::readme());
    }
}
