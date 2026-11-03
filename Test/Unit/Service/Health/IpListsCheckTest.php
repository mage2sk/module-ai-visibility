<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Health;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\IpListUpdaterInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\HealthResult;
use Panth\AiVisibility\Service\Health\IpListsCheck;
use PHPUnit\Framework\TestCase;

class IpListsCheckTest extends TestCase
{
    private const NOW = 1793934900; // 2026-11-06 03:15:00 UTC

    /**
     * @var bool ip_verification/enabled
     */
    private bool $enabled = true;

    /**
     * @var array Configured sources
     */
    private array $sources = [];

    /**
     * @var array Updater status
     */
    private array $status = [];

    /**
     * @var array Invalid source lines
     */
    private array $invalid = [];

    protected function setUp(): void
    {
        $this->enabled = true;
        $this->sources = [
            ['bot_code' => 'gptbot', 'url' => 'https://example.com/gptbot.json'],
            ['bot_code' => 'gptbot', 'url' => 'https://example.com/extra.txt'],
            ['bot_code' => 'ccbot', 'url' => 'https://example.org/ccbot.json'],
        ];
        $this->invalid = [];
        $this->status = [
            'gptbot' => ['ranges' => 18, 'ipv4' => 18, 'ipv6' => 0, 'fetched_at' => '2026-11-06 03:15:00'],
            'ccbot' => ['ranges' => 4, 'ipv4' => 3, 'ipv6' => 1, 'fetched_at' => '2026-10-30 03:15:00'],
        ];
    }

    public function testCodeAndLabel(): void
    {
        $check = $this->check();
        $this->assertSame('ip_lists', $check->code());
        $this->assertSame('Bot IP lists', $check->label());
    }

    public function testOffIsOkAndReadsNothing(): void
    {
        $this->enabled = false;
        $updater = $this->createMock(IpListUpdaterInterface::class);
        $updater->expects($this->never())->method('status');
        $updater->expects($this->never())->method('refresh');
        $result = $this->check($updater)->run();
        $this->assertSame(HealthResult::STATUS_OK, $result->status);
        $this->assertStringContainsString('off', $result->message);
    }

    public function testFreshListsAreOk(): void
    {
        $result = $this->check()->run();
        $this->assertSame(HealthResult::STATUS_OK, $result->status, 'ccbot is exactly 7 days old: still fresh');
        $this->assertSame('All 2 configured bot IP list(s) were refreshed within 7 days.', $result->message);
        $this->assertSame(['gptbot', 'ccbot'], array_column($result->details['lists'], 'bot_code'));
    }

    public function testStaleAndMissingListsWarn(): void
    {
        $this->status['ccbot']['fetched_at'] = '2026-10-30 03:14:59';
        $this->sources[] = ['bot_code' => 'applebot', 'url' => 'https://example.net/applebot.json'];
        $result = $this->check()->run();

        $this->assertSame(HealthResult::STATUS_WARN, $result->status);
        $this->assertStringStartsWith('IP lists stale', $result->message);
        $this->assertStringContainsString('never downloaded: applebot', $result->message);
        $this->assertStringContainsString('older than 7 days: ccbot (fetched 7 days ago)', $result->message);
        $this->assertStringNotContainsString('gptbot', $result->message);
        $this->assertStringContainsString('panth:aivisibility:ip-lists', $result->message);
    }

    public function testNoValidSourceIsAnError(): void
    {
        $this->sources = [];
        $result = $this->check()->run();
        $this->assertSame(HealthResult::STATUS_ERROR, $result->status);
        $this->assertStringContainsString('no valid IP list is configured', $result->message);
    }

    public function testInvalidLineIsNamedInsteadOfSilentlyDropped(): void
    {
        $this->invalid = [
            ['bot_code' => 'applebot', 'url' => 'http://example.net/applebot.json', 'reason' => 'only https:// URLs'],
        ];
        $result = $this->check()->run();
        $this->assertSame(HealthResult::STATUS_WARN, $result->status);
        $this->assertStringContainsString('applebot | http://example.net/applebot.json (only https:// URLs)', $result->message);
        $this->assertStringContainsString('keep the ranges they already had', $result->message);
    }

    public function testOnlyInvalidLinesAreAnError(): void
    {
        $this->sources = [];
        $this->invalid = [['bot_code' => '', 'url' => 'https://example.net/x.json', 'reason' => 'bad bot code']];
        $result = $this->check()->run();
        $this->assertSame(HealthResult::STATUS_ERROR, $result->status);
        $this->assertStringContainsString('no IP list line is valid: https://example.net/x.json (bad bot code)', $result->message);
    }

    public function testFreshnessBoundaryIsTheVerifiersOne(): void
    {
        // exactly stale_days old is fresh, one second more is stale (Freshness, same as the verifier and R11)
        $this->status['ccbot']['fetched_at'] = gmdate('Y-m-d H:i:s', self::NOW - 7 * 86400);
        $this->assertSame(HealthResult::STATUS_OK, $this->check()->run()->status);
        $this->status['ccbot']['fetched_at'] = gmdate('Y-m-d H:i:s', self::NOW - 7 * 86400 - 1);
        $this->assertSame(HealthResult::STATUS_WARN, $this->check()->run()->status);
    }

    public function testUnreadableStatusIsUnknown(): void
    {
        $updater = $this->createStub(IpListUpdaterInterface::class);
        $updater->method('status')->willThrowException(new \RuntimeException('table missing'));
        $result = $this->check($updater)->run();
        $this->assertSame(HealthResult::STATUS_UNKNOWN, $result->status);
    }

    /**
     * Check with stubbed config, updater and clock
     *
     * @param IpListUpdaterInterface|null $updater
     * @return IpListsCheck
     */
    private function check(?IpListUpdaterInterface $updater = null): IpListsCheck
    {
        $config = $this->createStub(Config::class);
        $config->method('ipVerificationEnabled')->willReturnCallback(fn (): bool => $this->enabled);
        $config->method('ipVerificationSources')->willReturnCallback(fn (): array => $this->sources);
        $config->method('ipVerificationInvalidSources')->willReturnCallback(fn (): array => $this->invalid);
        $config->method('ipVerificationStaleDays')->willReturn(7);
        if ($updater === null) {
            $updater = $this->createStub(IpListUpdaterInterface::class);
            $updater->method('status')->willReturnCallback(fn (): array => $this->status);
        }
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(self::NOW);
        return new IpListsCheck($config, $updater, $dateTime);
    }
}
