<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Model\Config;
use PHPUnit\Framework\TestCase;

/**
 * Config getters of the 1.2 groups (learning, alerts, hidden, readiness, ranking, auto_actions, ip_verification).
 */
class ConfigLearnTest extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private array $values = [];

    protected function setUp(): void
    {
        $this->values = [];
    }

    public function testDefaultsWithEmptyConfiguration(): void
    {
        $config = $this->config();

        $this->assertSame(8, $config->learningBaselineWeeks());
        $this->assertSame(3, $config->learningMinWeeks());
        $this->assertSame(1.0, $config->alertsSensitivity());
        $this->assertSame(24, $config->alertsEmailThrottleHours());
        $this->assertSame(30, $config->hiddenMinConfirmed());
        $this->assertSame(80, $config->hiddenProbableThreshold());
        $this->assertSame(200, $config->readinessMinProducts());
        $this->assertSame(30, $config->readinessMinVisible());
        $this->assertSame(0.05, $config->readinessMaxWeeklyChange());
        $this->assertSame(100, $config->autoActionsDailyLimit());
        $this->assertSame(7, $config->ipVerificationStaleDays());
        $this->assertSame([], $config->autoActionsRules());
        $this->assertSame([], $config->ipVerificationSources());
        $this->assertFalse($config->learningEnabled());
        $this->assertFalse($config->alertsEnabled());
        $this->assertFalse($config->alertsEmailImmediately());
        $this->assertFalse($config->hiddenEnabled());
        $this->assertFalse($config->readinessEnabled());
        $this->assertFalse($config->rankingLearnFromVerdicts());
        $this->assertFalse($config->autoActionsEnabled());
        $this->assertFalse($config->ipVerificationEnabled());
    }

    public function testFlagsAreRead(): void
    {
        foreach (['learning/enabled', 'alerts/enabled', 'alerts/email_immediately', 'hidden/enabled',
                     'readiness/enabled', 'ranking/learn_from_verdicts', 'auto_actions/enabled',
                     'ip_verification/enabled'] as $path) {
            $this->values['panth_aivisibility/' . $path] = '1';
        }
        $config = $this->config();

        $this->assertTrue($config->learningEnabled());
        $this->assertTrue($config->alertsEnabled());
        $this->assertTrue($config->alertsEmailImmediately());
        $this->assertTrue($config->hiddenEnabled());
        $this->assertTrue($config->readinessEnabled());
        $this->assertTrue($config->rankingLearnFromVerdicts());
        $this->assertTrue($config->autoActionsEnabled());
        $this->assertTrue($config->ipVerificationEnabled());
    }

    /**
     * @dataProvider intProvider
     * @param string $path
     * @param mixed $raw
     * @param string $getter
     * @param int $expected
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('intProvider')]
    public function testIntegersAreClamped(string $path, $raw, string $getter, int $expected): void
    {
        $this->values['panth_aivisibility/' . $path] = $raw;

        $this->assertSame($expected, $this->config()->$getter());
    }

    /**
     * @return array
     */
    public static function intProvider(): array
    {
        return [
            'baseline weeks low' => ['learning/baseline_weeks', '1', 'learningBaselineWeeks', 4],
            'baseline weeks high' => ['learning/baseline_weeks', '99', 'learningBaselineWeeks', 10],
            'baseline weeks above the hourly retention' => ['learning/baseline_weeks', '11', 'learningBaselineWeeks', 10],
            'baseline weeks junk' => ['learning/baseline_weeks', 'eight', 'learningBaselineWeeks', 8],
            'min weeks' => ['learning/min_weeks', '5', 'learningMinWeeks', 5],
            'min weeks zero' => ['learning/min_weeks', '0', 'learningMinWeeks', 1],
            'throttle' => ['alerts/email_throttle_hours', '500', 'alertsEmailThrottleHours', 168],
            'min confirmed' => ['hidden/min_confirmed', '2', 'hiddenMinConfirmed', 5],
            'threshold low' => ['hidden/probable_threshold', '10', 'hiddenProbableThreshold', 50],
            'threshold high' => ['hidden/probable_threshold', '100', 'hiddenProbableThreshold', 99],
            'min products' => ['readiness/min_products', '5', 'readinessMinProducts', 20],
            'min visible' => ['readiness/min_visible', ' 45 ', 'readinessMinVisible', 45],
            'daily limit' => ['auto_actions/daily_limit', '0', 'autoActionsDailyLimit', 1],
            'daily limit int' => ['auto_actions/daily_limit', 250, 'autoActionsDailyLimit', 250],
            'stale days' => ['ip_verification/stale_days', '365', 'ipVerificationStaleDays', 90],
        ];
    }

    public function testMinWeeksNeverExceedsBaselineWeeks(): void
    {
        $this->values['panth_aivisibility/learning/baseline_weeks'] = '4';
        $this->values['panth_aivisibility/learning/min_weeks'] = '10';

        $this->assertSame(4, $this->config()->learningMinWeeks());
    }

    /**
     * @dataProvider floatProvider
     * @param string $path
     * @param mixed $raw
     * @param string $getter
     * @param float $expected
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('floatProvider')]
    public function testDecimalsAreClamped(string $path, $raw, string $getter, float $expected): void
    {
        $this->values['panth_aivisibility/' . $path] = $raw;

        $this->assertSame($expected, $this->config()->$getter());
    }

    /**
     * @return array
     */
    public static function floatProvider(): array
    {
        return [
            'sensitivity' => ['alerts/sensitivity', '1.5', 'alertsSensitivity', 1.5],
            'sensitivity comma' => ['alerts/sensitivity', '0,75', 'alertsSensitivity', 0.75],
            'sensitivity low' => ['alerts/sensitivity', '0.1', 'alertsSensitivity', 0.5],
            'sensitivity high' => ['alerts/sensitivity', '3', 'alertsSensitivity', 2.0],
            'sensitivity junk' => ['alerts/sensitivity', 'high', 'alertsSensitivity', 1.0],
            'sensitivity exponent' => ['alerts/sensitivity', '1e3', 'alertsSensitivity', 1.0],
            'sensitivity float' => ['alerts/sensitivity', 1.25, 'alertsSensitivity', 1.25],
            'weekly change' => ['readiness/max_weekly_change', '0.1', 'readinessMaxWeeklyChange', 0.1],
            'weekly change low' => ['readiness/max_weekly_change', '0', 'readinessMaxWeeklyChange', 0.01],
            'weekly change high' => ['readiness/max_weekly_change', '0.9', 'readinessMaxWeeklyChange', 0.5],
        ];
    }

    public function testAutoActionRulesFromMultiselect(): void
    {
        $this->values['panth_aivisibility/auto_actions/rules'] = ' never_crawled_products,Bot_404,,bad code!,bot_404 ';
        $this->assertSame(['never_crawled_products', 'bot_404'], $this->config()->autoActionsRules());

        $this->values['panth_aivisibility/auto_actions/rules'] = ['never_crawled_products', 7];
        $this->assertSame(['never_crawled_products'], $this->config()->autoActionsRules());
    }

    public function testIpSourcesKeepOnlyHttpsLines(): void
    {
        $this->values['panth_aivisibility/ip_verification/sources'] = implode("\n", [
            '# official lists',
            'GPTBot | https://lists.example.invalid/gptbot.json',
            'ccbot | http://lists.example.invalid/ccbot.json',
            'applebot | https://user:pw@lists.example.invalid/applebot.json',
            'bad code | https://lists.example.invalid/x.json',
            'perplexitybot | https://lists.example.invalid/pb.json',
            'perplexitybot | https://lists.example.invalid/pb.json',
            'perplexitybot | https://mirror.example.invalid/pb.txt',
            'chatgpt_user |',
            'oai_searchbot | https://lists.example.invalid/a b.json',
        ]);

        $this->assertSame([
            ['bot_code' => 'gptbot', 'url' => 'https://lists.example.invalid/gptbot.json'],
            ['bot_code' => 'perplexitybot', 'url' => 'https://lists.example.invalid/pb.json'],
            ['bot_code' => 'perplexitybot', 'url' => 'https://mirror.example.invalid/pb.txt'],
        ], $this->config()->ipVerificationSources());
    }

    public function testInvalidIpSourceLinesAreReportedWithTheirBot(): void
    {
        $this->values['panth_aivisibility/ip_verification/sources'] = implode("\n", [
            '# comment',
            'GPTBot | https://lists.example.invalid/gptbot.json',
            'ccbot | http://lists.example.invalid/ccbot.json',
            'bad code | https://lists.example.invalid/x.json',
            'chatgpt_user |',
        ]);

        $config = $this->config();
        $this->assertSame(
            [['bot_code' => 'gptbot', 'url' => 'https://lists.example.invalid/gptbot.json']],
            $config->ipVerificationSources()
        );
        $invalid = $config->ipVerificationInvalidSources();
        $this->assertSame(['ccbot', '', 'chatgpt_user'], array_column($invalid, 'bot_code'));
        $this->assertSame('http://lists.example.invalid/ccbot.json', $invalid[0]['url']);
        $this->assertStringContainsString('https://', $invalid[0]['reason']);
        $this->assertStringContainsString('bot code', $invalid[1]['reason']);
    }

    public function testIpSourcesAreCappedAtTwenty(): void
    {
        $lines = [];
        for ($i = 1; $i <= 25; $i++) {
            $lines[] = 'bot' . $i . ' | https://lists.example.invalid/' . $i . '.json';
        }
        $this->values['panth_aivisibility/ip_verification/sources'] = implode("\r\n", $lines);

        $sources = $this->config()->ipVerificationSources();
        $this->assertCount(Config::IP_MAX_SOURCES, $sources);
        $this->assertSame('bot20', end($sources)['bot_code']);
    }

    /**
     * @dataProvider urlProvider
     * @param string $url
     * @param bool $expected
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('urlProvider')]
    public function testIsHttpsUrl(string $url, bool $expected): void
    {
        $this->assertSame($expected, Config::isHttpsUrl($url));
    }

    /**
     * @return array
     */
    public static function urlProvider(): array
    {
        return [
            'https' => ['https://lists.example.invalid/a.json', true],
            'upper scheme' => ['HTTPS://lists.example.invalid/a.json', true],
            'http' => ['http://lists.example.invalid/a.json', false],
            'no host' => ['https:///a.json', false],
            'relative' => ['/a.json', false],
            'empty' => ['', false],
            'credentials' => ['https://u@lists.example.invalid/a.json', false],
            'space' => ['https://lists.example.invalid/a b', false],
            'too long' => ['https://lists.example.invalid/' . str_repeat('a', 240), false],
        ];
    }

    public function testDefaultConfigXmlListsTheSevenOfficialSources(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/etc/config.xml');
        $raw = (string)($xml->xpath('//panth_aivisibility/ip_verification/sources')[0] ?? '');
        $this->values['panth_aivisibility/ip_verification/sources'] = $raw;

        $codes = array_column($this->config()->ipVerificationSources(), 'bot_code');
        $this->assertSame(
            ['gptbot', 'oai_searchbot', 'chatgpt_user', 'perplexitybot', 'perplexity_user', 'applebot', 'ccbot'],
            $codes
        );
        $this->assertSame('0', (string)($xml->xpath('//panth_aivisibility/ip_verification/enabled')[0] ?? ''));
        $this->assertSame('0', (string)($xml->xpath('//panth_aivisibility/auto_actions/enabled')[0] ?? ''));
    }

    /**
     * Config over the in-memory values
     *
     * @return Config
     */
    private function config(): Config
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(fn (string $path) => $this->values[$path] ?? null);
        $scopeConfig->method('isSetFlag')->willReturnCallback(
            fn (string $path): bool => (bool)($this->values[$path] ?? false)
        );
        return new Config($scopeConfig, $this->createStub(StoreManagerInterface::class));
    }
}
