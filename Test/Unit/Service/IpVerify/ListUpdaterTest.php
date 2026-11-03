<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\IpVerify;

use Magento\Framework\HTTP\ClientFactory;
use Magento\Framework\HTTP\ClientInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\IpVerify\ListParser;
use Panth\AiVisibility\Service\IpVerify\ListUpdater;
use Panth\AiVisibility\Service\IpVerify\RangeStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Every HTTP response here is served by a stubbed client: no test makes a real request.
 */
class ListUpdaterTest extends TestCase
{
    private const NOW = 1793934900; // 2026-11-06 03:15:00 UTC

    /**
     * @var bool ip_verification/enabled
     */
    private bool $enabled = true;

    /**
     * @var array<int, array{bot_code: string, url: string}>
     */
    private array $sources = [];

    /**
     * @var array<string, array|\Throwable> Response per URL: [status, body, headers] or an exception
     */
    private array $responses = [];

    /**
     * @var string[] Requested URLs
     */
    private array $requested = [];

    /**
     * @var array<int, array> Options set per client
     */
    private array $options = [];

    /**
     * @var array<int, mixed> Timeouts set per client
     */
    private array $timeouts = [];

    /**
     * @var array<int, array{0: string, 1: mixed, 2: mixed}> Range store calls
     */
    private array $storeCalls = [];

    /**
     * @var string[] Logged warnings
     */
    private array $warnings = [];

    /**
     * @var int HTTP clients created
     */
    private int $clientsCreated = 0;

    /**
     * @var array<int, array{bot_code: string, url: string, reason: string}> Invalid source lines
     */
    private array $invalidSources = [];

    protected function setUp(): void
    {
        $this->enabled = true;
        $this->sources = [
            ['bot_code' => 'gptbot', 'url' => 'https://example.com/gptbot.json'],
            ['bot_code' => 'ccbot', 'url' => 'https://example.org/ccbot.json'],
        ];
        $this->responses = [
            'https://example.com/gptbot.json' => [200, self::fixture('gptbot.json')],
            'https://example.org/ccbot.json' => [200, self::fixture('ccbot.json')],
        ];
        $this->requested = [];
        $this->options = [];
        $this->timeouts = [];
        $this->storeCalls = [];
        $this->warnings = [];
        $this->clientsCreated = 0;
        $this->invalidSources = [];
    }

    public function testFeatureOffMakesNoRequestAndTouchesNothing(): void
    {
        $this->enabled = false;
        $result = $this->updater()->refresh();

        $this->assertFalse($result['enabled']);
        $this->assertSame([], $result['lists']);
        $this->assertStringContainsString('no request was made', $result['message']);
        $this->assertSame(0, $this->clientsCreated, 'Not even an HTTP client is created');
        $this->assertSame([], $this->storeCalls);
    }

    public function testNoValidSourceMakesNoRequest(): void
    {
        $this->sources = [];
        $result = $this->updater()->refresh();
        $this->assertTrue($result['enabled']);
        $this->assertStringContainsString('No valid IP list is configured', $result['message']);
        $this->assertSame(0, $this->clientsCreated);
        $this->assertSame([], $this->storeCalls);
    }

    public function testSuccessfulRefreshReplacesEachBotPurgesOthersAndRebuildsTheCache(): void
    {
        // gptbot.json publishes 18 blocks; 6 pairs are adjacent (20.171.206/24 + 20.171.207/24,
        // 74.7.227.0/25 + .128/25 + 74.7.228.0/25, 74.7.241.0/25 + .128/25 + 74.7.242.0/25,
        // 74.7.243.128/25 + 74.7.244.0/25), so 12 merged ranges are stored.
        $result = $this->updater()->refresh();

        $this->assertSame(['https://example.com/gptbot.json', 'https://example.org/ccbot.json'], $this->requested);
        $this->assertSame([
            ['bot_code' => 'gptbot', 'url' => 'https://example.com/gptbot.json', 'ok' => true, 'ranges' => 12,
                'error' => ''],
            ['bot_code' => 'ccbot', 'url' => 'https://example.org/ccbot.json', 'ok' => true, 'ranges' => 4,
                'error' => ''],
        ], $result['lists']);
        $this->assertSame(['replace', 'replace', 'purgeExcept', 'rebuildCache'], array_column($this->storeCalls, 0));
        [, $bot, $args] = $this->storeCalls[1];
        $this->assertSame('ccbot', $bot);
        [$ranges, $fetchedAt] = $args;
        $this->assertSame('2026-11-06 03:15:00', $fetchedAt);
        $this->assertCount(4, $ranges);
        $this->assertSame(
            [4, inet_pton('3.41.188.32'), inet_pton('3.41.188.39'), 'https://example.org/ccbot.json'],
            $ranges[0]
        );
        $this->assertSame(['gptbot', 'ccbot'], $this->storeCalls[2][1]);
        $this->assertSame('2 of 2 list(s) fetched and parsed. Ranges replaced for 2 bot(s).', $result['message']);
    }

    public function testRequestIsHttpsOnlyWithTimeoutAndSizeCap(): void
    {
        $this->sources = [$this->sources[0]];
        $this->updater()->refresh();

        $this->assertSame([10], $this->timeouts);
        $options = $this->options[0];
        $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_REDIR_PROTOCOLS], 'A redirect to http:// is refused');
        $this->assertSame(10, $options[CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame(2097152, $options[CURLOPT_MAXFILESIZE]);
        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        $this->assertFalse($options[CURLOPT_NOPROGRESS]);
        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION], 'redirects are followed by the updater, not by curl');
        $progress = $options[CURLOPT_PROGRESSFUNCTION];
        $this->assertSame(0, $progress(null, 0, 2097152, 0, 0));
        $this->assertSame(1, $progress(null, 0, 2097153, 0, 0), 'A body without Content-Length is cut at 2 MB');
        $this->assertSame(1, $progress(null, 5000000, 10, 0, 0), 'A larger announced size stops at once');
    }

    /**
     * @dataProvider failures
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function testFailedListKeepsTheBotsStoredRanges($response, string $error): void
    {
        $this->responses['https://example.com/gptbot.json'] = $response;
        $result = $this->updater()->refresh();

        $this->assertFalse($result['lists'][0]['ok']);
        $this->assertSame(0, $result['lists'][0]['ranges']);
        $this->assertStringContainsString($error, $result['lists'][0]['error']);
        $this->assertTrue($result['lists'][1]['ok']);
        $replaced = array_column(array_filter($this->storeCalls, static fn ($c) => $c[0] === 'replace'), 1);
        $this->assertSame(['ccbot'], $replaced, 'gptbot rows are not touched');
        $this->assertSame(['gptbot', 'ccbot'], $this->storeCalls[1][1], 'and not purged either');
        $this->assertStringContainsString('failed bots keep their previous ranges', $result['message']);
        $this->assertCount(1, $this->warnings);
    }

    public static function failures(): array
    {
        return [
            'timeout' => [new \Exception('Operation timed out after 10001 milliseconds'), 'timed out'],
            'server error' => [[503, 'busy'], 'HTTP status 503'],
            'not found' => [[404, '{"prefixes": [{"ipv4Prefix": "20.171.207.0/24"}]}'], 'HTTP status 404'],
            'redirect not followed' => [[301, ''], 'HTTP status 301'],
            'oversized body' => [[200, str_repeat("20.171.207.5\n", 170000)], 'larger than 2097152 bytes'],
            'malformed json' => [[200, '{"prefixes": [{"ipv4Prefix"'], 'not valid JSON'],
            'html page' => [[200, '<html><body>Please enable cookies</body></html>'], 'no valid IP range'],
            'empty body' => [[200, ''], 'empty'],
            'everything too wide' => [[200, "0.0.0.0/0\n::/0\n"], 'no valid IP range'],
        ];
    }

    public function testMovedListIsFollowedAndStored(): void
    {
        // Real curl without FOLLOWLOCATION: the first response is the 301 with its own small body.
        $this->sources = [['bot_code' => 'gptbot', 'url' => 'https://example.com/old/gptbot.json']];
        $this->responses = [
            'https://example.com/old/gptbot.json' => [301, 'Moved', ['location' => '/v2/gptbot.json']],
            'https://example.com/v2/gptbot.json' => [302, '', ['Location' => 'https://cdn.example.net/gptbot.json']],
            'https://cdn.example.net/gptbot.json' => [200, self::fixture('gptbot.json')],
        ];

        $result = $this->updater()->refresh();

        $this->assertSame(array_keys($this->responses), $this->requested);
        $this->assertTrue($result['lists'][0]['ok'], (string)$result['lists'][0]['error']);
        $this->assertSame(12, $result['lists'][0]['ranges']);
        $this->assertSame('replace', $this->storeCalls[0][0]);
        $this->assertSame('https://example.com/old/gptbot.json', $this->storeCalls[0][2][0][0][3], 'configured URL');
        $this->assertCount(3, $this->options, 'one request per hop');
        foreach ($this->options as $options) {
            $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
            $this->assertSame(2097152, $options[CURLOPT_MAXFILESIZE], 'size cap on every hop');
        }
        $this->assertSame([10, 10, 10], $this->timeouts, 'timeout on every hop');
    }

    /**
     * @dataProvider badRedirects
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('badRedirects')]
    public function testBadRedirectKeepsTheBotsStoredRanges(array $responses, string $error, int $requests): void
    {
        $this->sources = [$this->sources[0]];
        $this->responses = $responses;

        $result = $this->updater()->refresh();

        $this->assertFalse($result['lists'][0]['ok']);
        $this->assertStringContainsString($error, $result['lists'][0]['error']);
        $this->assertCount($requests, $this->requested);
        $this->assertSame(['purgeExcept', 'rebuildCache'], array_column($this->storeCalls, 0), 'nothing replaced');
    }

    public static function badRedirects(): array
    {
        $start = 'https://example.com/gptbot.json';
        return [
            'to http' => [
                [$start => [301, '', ['Location' => 'http://example.com/gptbot.json']]],
                'only https:// URLs are followed',
                1,
            ],
            'to another scheme' => [
                [$start => [302, '', ['Location' => 'ftp://example.com/gptbot.json']]],
                'only https:// URLs are followed',
                1,
            ],
            'without location' => [[$start => [307, '']], 'HTTP status 307 without a Location header', 1],
            'loop' => [
                [$start => [308, '', ['Location' => $start]]],
                'more than 3 redirects',
                4,
            ],
            'redirect then 404' => [
                [$start => [301, '', ['Location' => '/gone.json']]],
                'HTTP status 404',
                2,
            ],
        ];
    }

    /**
     * @dataProvider locations
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('locations')]
    public function testLocationIsResolvedAgainstTheAnsweringUrl(string $location, ?string $expected): void
    {
        $this->assertSame(
            $expected,
            ListUpdater::resolve('https://example.com:8443/lists/a/gptbot.json?x=1', $location)
        );
    }

    public static function locations(): array
    {
        return [
            'absolute' => ['https://cdn.example.net/g.json', 'https://cdn.example.net/g.json'],
            'protocol relative' => ['//cdn.example.net/g.json', 'https://cdn.example.net/g.json'],
            'root relative' => ['/v2/g.json', 'https://example.com:8443/v2/g.json'],
            'relative' => ['g2.json', 'https://example.com:8443/lists/a/g2.json'],
            'query only' => ['?x=2', 'https://example.com:8443/lists/a/gptbot.json?x=2'],
            'http stays http (refused later)' => ['http://example.com/g.json', 'http://example.com/g.json'],
            'empty' => ['', null],
            'control characters' => ["/a\r\nSet-Cookie: x", null],
        ];
    }

    public function testInvalidSourceLineKeepsThatBotsRangesAndIsReported(): void
    {
        // "gptbot | http://..." (typo) next to a valid ccbot line, plus a line with a broken bot code
        $this->sources = [$this->sources[1]];
        $this->invalidSources = [
            ['bot_code' => 'gptbot', 'url' => 'http://example.com/gptbot.json', 'reason' => 'only https:// URLs'],
            ['bot_code' => '', 'url' => 'https://example.com/x.json', 'reason' => 'the bot code must be 1-64'],
        ];

        $result = $this->updater()->refresh();

        $this->assertSame(['https://example.org/ccbot.json'], $this->requested, 'an invalid line is never requested');
        $this->assertSame(['replace', 'purgeExcept', 'rebuildCache'], array_column($this->storeCalls, 0));
        $this->assertSame('ccbot', $this->storeCalls[0][1]);
        $this->assertSame(['ccbot', 'gptbot'], $this->storeCalls[1][1], 'gptbot ranges are not purged');
        $byUrl = array_column($result['lists'], null, 'url');
        $typo = $byUrl['http://example.com/gptbot.json'];
        $this->assertFalse($typo['ok']);
        $this->assertStringContainsString('invalid source line', $typo['error']);
        $this->assertStringContainsString('stored ranges of this bot are kept', $typo['error']);
        $this->assertFalse($byUrl['https://example.com/x.json']['ok']);
        $this->assertTrue($byUrl['https://example.org/ccbot.json']['ok']);
        $this->assertStringContainsString('failed bots keep their previous ranges', $result['message']);
    }

    public function testInvalidLineNextToAValidLineOfTheSameBotKeepsItsRanges(): void
    {
        $this->sources = [$this->sources[0]];
        $this->invalidSources = [
            ['bot_code' => 'gptbot', 'url' => 'http://example.com/extra.txt', 'reason' => 'only https:// URLs'],
        ];

        $result = $this->updater()->refresh();

        $this->assertSame(['purgeExcept', 'rebuildCache'], array_column($this->storeCalls, 0), 'not half replaced');
        $this->assertSame(['gptbot'], $this->storeCalls[0][1]);
        $this->assertCount(2, $result['lists']);
    }

    public function testOnlyInvalidLinesPurgeNothing(): void
    {
        $this->sources = [];
        $this->invalidSources = [['bot_code' => '', 'url' => 'nonsense', 'reason' => 'the bot code must be 1-64']];

        $result = $this->updater()->refresh();

        $this->assertSame([], $this->requested);
        $this->assertSame(['rebuildCache'], array_column($this->storeCalls, 0), 'no bot is purged because of a typo');
        $this->assertFalse($result['lists'][0]['ok']);
    }

    public function testListsOfOneBotThatAreTooWideTogetherAreNotStored(): void
    {
        // Each list holds one /8 (allowed alone); together they cover two /8s, over the cap.
        $this->sources = [
            ['bot_code' => 'gptbot', 'url' => 'https://example.com/a.txt'],
            ['bot_code' => 'gptbot', 'url' => 'https://example.com/b.txt'],
        ];
        $this->responses = [
            'https://example.com/a.txt' => [200, "20.0.0.0/8\n"],
            'https://example.com/b.txt' => [200, "52.0.0.0/8\n"],
        ];

        $result = $this->updater()->refresh();

        $this->assertSame(['purgeExcept', 'rebuildCache'], array_column($this->storeCalls, 0));
        $this->assertFalse($result['lists'][0]['ok']);
        $this->assertStringContainsString('too wide', $result['lists'][0]['error']);
        $this->assertStringContainsString('33,554,432 IPv4 addresses', $result['lists'][1]['error']);
    }

    public function testNonHttpsSourceIsNeverRequested(): void
    {
        // Config already drops such lines; the updater checks again before any request.
        $this->sources[0]['url'] = 'http://example.com/gptbot.json';
        $result = $this->updater()->refresh();

        $this->assertSame(['https://example.org/ccbot.json'], $this->requested);
        $this->assertFalse($result['lists'][0]['ok']);
        $this->assertSame('only https:// URLs are fetched', $result['lists'][0]['error']);
    }

    public function testOctetStreamBodyIsParsedLikeAnyOther(): void
    {
        // chatgpt-user.json is served as application/octet-stream: the updater never looks at headers.
        $this->sources = [['bot_code' => 'chatgpt_user', 'url' => 'https://example.com/chatgpt-user.json']];
        $this->responses = ['https://example.com/chatgpt-user.json' => [200, self::fixture('chatgpt-user.json')]];
        $result = $this->updater()->refresh();
        $this->assertTrue($result['lists'][0]['ok']);
        $this->assertGreaterThan(100, $result['lists'][0]['ranges']);
    }

    public function testPlainTextListWithInvalidLinesIsStoredAndReportsTheSkippedLines(): void
    {
        $this->sources = [['bot_code' => 'custombot', 'url' => 'https://example.com/ranges.txt']];
        $body = "# ranges\n20.171.207.0/24\nbad\n52.230.152.0/24\n";
        $this->responses = ['https://example.com/ranges.txt' => [200, $body]];
        $result = $this->updater()->refresh();
        $this->assertSame(
            ['bot_code' => 'custombot', 'url' => 'https://example.com/ranges.txt', 'ok' => true, 'ranges' => 2,
                'error' => '1 invalid entry skipped'],
            $result['lists'][0]
        );
        $this->assertSame('replace', $this->storeCalls[0][0]);
    }

    public function testABotWithTwoListsIsOnlyReplacedWhenBothSucceed(): void
    {
        $this->sources = [
            ['bot_code' => 'gptbot', 'url' => 'https://example.com/gptbot.json'],
            ['bot_code' => 'gptbot', 'url' => 'https://example.com/gptbot-extra.txt'],
        ];
        $this->responses['https://example.com/gptbot-extra.txt'] = [200, "52.230.152.0/24\n"];
        $this->updater()->refresh();
        $this->assertSame('replace', $this->storeCalls[0][0]);
        $this->assertCount(13, $this->storeCalls[0][2][0], '12 + 1 ranges of both lists, each with its URL');
        $this->assertSame('https://example.com/gptbot-extra.txt', $this->storeCalls[0][2][0][12][3]);

        $this->storeCalls = [];
        $this->responses['https://example.com/gptbot-extra.txt'] = [500, ''];
        $result = $this->updater()->refresh();
        $this->assertSame(['purgeExcept', 'rebuildCache'], array_column($this->storeCalls, 0));
        $this->assertFalse($result['lists'][0]['ok']);
        $this->assertSame('not stored, because another list of this bot failed', $result['lists'][0]['error']);
        $this->assertSame(12, $result['lists'][0]['ranges']);
    }

    public function testDryRunFetchesButStoresNothing(): void
    {
        $result = $this->updater()->refresh(true);
        $this->assertCount(2, $this->requested);
        $this->assertSame([], $this->storeCalls);
        $this->assertSame('2 of 2 list(s) fetched and parsed. Dry run: nothing was stored.', $result['message']);
    }

    public function testAtMostTwentyListsAreFetched(): void
    {
        $this->sources = [];
        $this->responses = [];
        for ($i = 1; $i <= 25; $i++) {
            $url = 'https://example.com/list' . $i . '.txt';
            $this->sources[] = ['bot_code' => 'bot' . $i, 'url' => $url];
            $this->responses[$url] = [200, "20.171.207.0/24\n"];
        }
        $this->updater()->refresh();
        $this->assertCount(20, $this->requested);
    }

    public function testStatusNeverMakesARequest(): void
    {
        $status = $this->updater()->status();
        $this->assertSame(['gptbot' => ['ranges' => 18, 'ipv4' => 18, 'ipv6' => 0, 'fetched_at' => null]], $status);
        $this->assertSame(0, $this->clientsCreated);
    }

    /**
     * Updater with stubbed config, HTTP client, store, clock and logger
     *
     * @return ListUpdater
     */
    private function updater(): ListUpdater
    {
        $config = $this->createStub(Config::class);
        $config->method('ipVerificationEnabled')->willReturnCallback(fn (): bool => $this->enabled);
        $config->method('ipVerificationSources')->willReturnCallback(fn (): array => $this->sources);
        $config->method('ipVerificationInvalidSources')->willReturnCallback(fn (): array => $this->invalidSources);

        $factory = $this->createStub(ClientFactory::class);
        $factory->method('create')->willReturnCallback(fn () => $this->client());

        $store = $this->createStub(RangeStore::class);
        $store->method('replace')->willReturnCallback(function (string $bot, array $ranges, string $at): int {
            $this->storeCalls[] = ['replace', $bot, [$ranges, $at]];
            return count($ranges);
        });
        $store->method('purgeExcept')->willReturnCallback(function (array $keep): int {
            $this->storeCalls[] = ['purgeExcept', $keep, null];
            return 0;
        });
        $store->method('rebuildCache')->willReturnCallback(function (): array {
            $this->storeCalls[] = ['rebuildCache', null, null];
            return [];
        });
        $store->method('status')->willReturn(
            ['gptbot' => ['ranges' => 18, 'ipv4' => 18, 'ipv6' => 0, 'fetched_at' => null]]
        );

        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(self::NOW);
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function ($message): void {
            $this->warnings[] = (string)$message;
        });
        return new ListUpdater($config, $factory, new ListParser(), $store, $dateTime, $logger);
    }

    /**
     * Stubbed HTTP client answering from $this->responses
     *
     * @return ClientInterface
     */
    private function client(): ClientInterface
    {
        $this->clientsCreated++;
        $index = $this->clientsCreated - 1;
        $state = ['url' => null];
        $client = $this->createStub(ClientInterface::class);
        $client->method('setTimeout')->willReturnCallback(function ($value) {
            $this->timeouts[] = $value;
        });
        $client->method('setOptions')->willReturnCallback(function (array $options) use ($index) {
            $this->options[$index] = $options;
        });
        $client->method('get')->willReturnCallback(function (string $url) use (&$state) {
            $this->requested[] = $url;
            $state['url'] = $url;
            $response = $this->responses[$url] ?? [404, ''];
            if ($response instanceof \Throwable) {
                throw $response;
            }
        });
        $client->method('getStatus')->willReturnCallback(function () use (&$state) {
            return $this->responses[$state['url']][0] ?? 404;
        });
        $client->method('getBody')->willReturnCallback(function () use (&$state) {
            return $this->responses[$state['url']][1] ?? '';
        });
        $client->method('getHeaders')->willReturnCallback(function () use (&$state) {
            return $this->responses[$state['url']][2] ?? [];
        });
        return $client;
    }

    /**
     * Fixture body
     *
     * @param string $file
     * @return string
     */
    private static function fixture(string $file): string
    {
        return (string)file_get_contents(__DIR__ . '/_files/' . $file);
    }
}
