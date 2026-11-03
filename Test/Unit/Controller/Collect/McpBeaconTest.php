<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Controller\Collect;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\Cookie\PublicCookieMetadata;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\AttributionCookieInterface;
use Panth\AiVisibility\Api\BotClassifierInterface;
use Panth\AiVisibility\Api\ProbableAiInterface;
use Panth\AiVisibility\Api\SourceClassifierInterface;
use Panth\AiVisibility\Controller\Collect\Index;
use Panth\AiVisibility\Model\BotMatch;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\Source\WebmcpTools;
use Panth\AiVisibility\Service\Agent\AgentCookie;
use Panth\AiVisibility\Service\Agent\AgentWriter;
use Panth\AiVisibility\Service\AttributionCookie;
use Panth\AiVisibility\Service\ConsentChecker;
use Panth\AiVisibility\Service\Learning\ProbableCookie;
use Panth\AiVisibility\Service\RateLimiter;
use Panth\AiVisibility\Service\VisitWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The collector's WebMCP "mcp" beacon end to end: real AgentWriter (SQL captured) and real AgentCookie
 * (signed with the real attribution signer into a cookie jar).
 */
class McpBeaconTest extends TestCase
{
    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/149.0';
    private const NOW = 1793000000;

    /**
     * Captured queries: [sql, bind]
     *
     * @var array<int, array{0: string, 1: array}>
     */
    private array $queries = [];

    /**
     * Visit writer / attribution / probable calls (must stay empty for mcp beacons)
     *
     * @var array<int, string>
     */
    private array $visitCalls = [];

    /**
     * @var array<string, string>
     */
    private array $jar = [];

    /**
     * Every cookie write: [name, value, metadata]
     *
     * @var array<int, array{0: string, 1: string, 2: PublicCookieMetadata}>
     */
    private array $cookieWrites = [];

    /**
     * @var array<int, string>
     */
    private array $warnings = [];

    /**
     * @var int
     */
    private int $rateCalls = 0;

    /**
     * @var int|null
     */
    private ?int $status = null;

    /**
     * Body of the next request
     *
     * @var string
     */
    private string $body = '';

    protected function setUp(): void
    {
        $this->queries = [];
        $this->visitCalls = [];
        $this->jar = [];
        $this->cookieWrites = [];
        $this->warnings = [];
        $this->rateCalls = 0;
    }

    /**
     * @param array $options
     * @return array{0: Index, 1: AttributionCookie}
     */
    private function build(array $options = []): array
    {
        $o = array_merge([
            'enabled' => true,
            'trackVisits' => true,
            'webmcp' => true,
            'trackCalls' => true,
            'tools' => WebmcpTools::DEFAULT_TOOLS,
            'ua' => self::BROWSER,
            'origin' => 'https://shop.test',
            'allow' => true,
            'knownBot' => false,
            'consent' => true,
            'dbThrows' => false,
            'now' => self::NOW,
            'secure' => true,
        ], $options);

        $request = $this->createStub(HttpRequest::class);
        $request->method('getServer')->willReturnCallback(fn (string $key) => match ($key) {
            'HTTP_USER_AGENT' => $o['ua'],
            'HTTP_ORIGIN' => $o['origin'],
            default => null,
        });
        $request->method('isSecure')->willReturn($o['secure']);
        $request->method('getContent')->willReturnCallback(fn () => $this->body);

        $result = $this->createStub(Raw::class);
        $result->method('setHttpResponseCode')->willReturnCallback(function (int $code) use (&$result) {
            $this->status = $code;
            return $result;
        });
        $result->method('setHeader')->willReturnSelf();
        $result->method('setContents')->willReturnSelf();
        $rawFactory = $this->createStub(RawFactory::class);
        $rawFactory->method('create')->willReturn($result);

        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(2);
        $store->method('getBaseUrl')->willReturn('https://shop.test/');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $storeManager->method('getStores')->willReturn([$store]);

        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturn($o['enabled']);
        $config->method('trackVisits')->willReturn($o['trackVisits']);
        $config->method('rateLimitPerMinute')->willReturn(20);
        $config->method('landingSampleRate')->willReturn(100);
        $config->method('discoveryEnabled')->willReturn(true);
        $config->method('hiddenEnabled')->willReturn(true);
        $config->method('hiddenProbableThreshold')->willReturn(0);
        $config->method('attributionWindowDays')->willReturn(30);
        $config->method('webmcpEnabled')->willReturn($o['webmcp']);
        $config->method('webmcpTrackCalls')->willReturn($o['trackCalls']);
        $config->method('webmcpTools')->willReturn($o['tools']);

        $bots = $this->createStub(BotClassifierInterface::class);
        $bots->method('classify')->willReturn(
            $o['knownBot'] ? new BotMatch('gptbot', 'GPTBot', 'OpenAI', 'training') : null
        );
        $bots->method('isDiscoveryCandidate')->willReturn(false);

        $sources = $this->createStub(SourceClassifierInterface::class);
        $sources->method('classifyHost')->willReturnCallback(function () {
            $this->visitCalls[] = 'classifyHost';
            return null;
        });

        $limiter = $this->createStub(RateLimiter::class);
        $limiter->method('allow')->willReturnCallback(function () use ($o) {
            $this->rateCalls++;
            return $o['allow'];
        });

        $visitWriter = $this->createStub(VisitWriter::class);
        foreach (['insertVisit', 'insertLanding', 'upsertSourceCandidate'] as $method) {
            $visitWriter->method($method)->willReturnCallback(function () use ($method) {
                $this->visitCalls[] = $method;
                return null;
            });
        }
        $attribution = $this->createStub(AttributionCookieInterface::class);
        $attribution->method('touch')->willReturnCallback(function () {
            $this->visitCalls[] = 'attributionTouch';
        });
        $probableAi = $this->createStub(ProbableAiInterface::class);
        $probableAi->method('probabilityForLanding')->willReturnCallback(function () {
            $this->visitCalls[] = 'probability';
            return null;
        });

        $remote = $this->createStub(RemoteAddress::class);
        $remote->method('getRemoteAddress')->willReturn('198.51.100.7');
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message) {
            $this->warnings[] = $message;
        });

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('quoteIdentifier')->willReturnCallback(static fn ($name): string => '`' . $name . '`');
        $connection->method('query')->willReturnCallback(function (string $sql, array $bind) use ($o) {
            if ($o['dbThrows']) {
                throw new \RuntimeException('deadlock');
            }
            $this->queries[] = [$sql, $bind];
            return $this->createStub(\Zend_Db_Statement_Interface::class);
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name): string => 'pfx_' . $name);

        $cookieManager = $this->createStub(CookieManagerInterface::class);
        $cookieManager->method('getCookie')->willReturnCallback(fn (string $name) => $this->jar[$name] ?? null);
        $cookieManager->method('setPublicCookie')->willReturnCallback(
            function (string $name, string $value, PublicCookieMetadata $metadata) {
                $this->jar[$name] = $value;
                $this->cookieWrites[] = [$name, $value, $metadata];
            }
        );
        $metadataFactory = $this->createStub(CookieMetadataFactory::class);
        $metadataFactory->method('createPublicCookieMetadata')->willReturnCallback(fn () => new PublicCookieMetadata());
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturnCallback(fn ($path) => $path === 'crypt/key' ? 'testkey0001' : null);
        $consent = $this->createStub(ConsentChecker::class);
        $consent->method('canSetCookie')->willReturn($o['consent']);
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn($o['now']);

        $signer = new AttributionCookie(
            $cookieManager,
            $metadataFactory,
            $deployment,
            $config,
            $consent,
            $request,
            $dateTime,
            $logger
        );
        $agentCookie = new AgentCookie(
            $signer,
            $cookieManager,
            $metadataFactory,
            $consent,
            $request,
            $dateTime,
            $logger
        );
        $probableCookie = new ProbableCookie(
            $signer,
            $cookieManager,
            $metadataFactory,
            $consent,
            $request,
            $dateTime,
            $config,
            $logger
        );

        $controller = new Index(
            $request,
            $rawFactory,
            $storeManager,
            $config,
            $bots,
            $sources,
            $limiter,
            $visitWriter,
            $attribution,
            $remote,
            $logger,
            $probableAi,
            $probableCookie,
            new AgentWriter($resource, $logger),
            $agentCookie
        );
        return [$controller, $signer];
    }

    /**
     * Send one beacon body through a fresh controller (the cookie jar and captured SQL persist)
     *
     * @param array|string $payload
     * @param array $options
     * @return void
     */
    private function send($payload, array $options = []): void
    {
        $this->body = is_string($payload) ? $payload : (string)json_encode($payload);
        $this->status = null;
        [$controller] = $this->build($options);
        $controller->execute();
        $this->assertSame(204, $this->status, 'always 204');
    }

    public function testFirstCallOfASessionCountsOneUpsertWithBoundValues(): void
    {
        $before = gmdate('Y-m-d');
        $this->send(['t' => 'mcp', 'tool' => 'search_products', 'ok' => 1, 'n' => 1]);
        $after = gmdate('Y-m-d');

        $this->assertCount(1, $this->queries, 'exactly one statement');
        [$sql, $bind] = $this->queries[0];
        $this->assertSame(
            'INSERT INTO `pfx_panth_aiv_agent_daily` (day, store_id, tool, calls, errors, sessions, is_simulated)'
            . ' VALUES (?, ?, ?, 1, ?, ?, 0) ON DUPLICATE KEY UPDATE calls = calls + 1,'
            . ' errors = errors + VALUES(errors), sessions = sessions + VALUES(sessions)',
            $sql
        );
        $this->assertContains($bind[0], [$before, $after], 'UTC day');
        $this->assertSame([2, 'search_products', 0, 1], array_slice($bind, 1));
        $this->assertSame([], $this->visitCalls, 'no visit, landing, attribution or probable work');
        $this->assertSame(1, $this->rateCalls, 'rate limited like other beacons');
    }

    public function testFailedCallCountsAnErrorAndFollowUpCallsNoSession(): void
    {
        $this->send(['t' => 'mcp', 'tool' => 'get_cart', 'ok' => 0, 'n' => 0]);
        $this->send(['t' => 'mcp', 'tool' => 'get_product', 'ok' => 1]);
        $this->assertSame([2, 'get_cart', 1, 0], array_slice($this->queries[0][1], 1));
        $this->assertSame([2, 'get_product', 0, 0], array_slice($this->queries[1][1], 1), 'n missing = 0');
    }

    public function testAgentCookieIsSetOnceWithConsentAndIsValid(): void
    {
        $this->send(['t' => 'mcp', 'tool' => 'search_products', 'ok' => 1, 'n' => 1]);
        $this->send(['t' => 'mcp', 'tool' => 'get_product', 'ok' => 1, 'n' => 0], ['now' => self::NOW + 60]);
        $this->send(['t' => 'mcp', 'tool' => 'get_cart', 'ok' => 0, 'n' => 0], ['now' => self::NOW + 90]);

        $this->assertCount(1, $this->cookieWrites, 'set on the first call only');
        [$name, $value, $metadata] = $this->cookieWrites[0];
        $this->assertSame(AgentCookie::COOKIE_NAME, $name);
        [, $signer] = $this->build();
        $this->assertSame(['k' => 'ag', 'ft' => self::NOW, 't' => self::NOW], $signer->verifySigned($value));
        $this->assertNull($signer->verify($value), 'never accepted as an attribution');
        $this->assertTrue($metadata->getHttpOnly());
        $this->assertTrue($metadata->getSecure());
        $this->assertSame('Lax', $metadata->getSameSite());
        $this->assertSame('/', $metadata->getPath());
        $this->assertSame(30 * 86400, $metadata->getDuration());
        $this->assertCount(3, $this->queries);
    }

    public function testNewSessionRefreshesTheLastCallButKeepsTheFirst(): void
    {
        $this->send(['t' => 'mcp', 'tool' => 'search_products', 'ok' => 1, 'n' => 1]);
        $this->send(['t' => 'mcp', 'tool' => 'get_cart', 'ok' => 1, 'n' => 1], ['now' => self::NOW + 86400]);
        [, $signer] = $this->build();
        $this->assertCount(2, $this->cookieWrites);
        $this->assertSame(
            ['k' => 'ag', 'ft' => self::NOW, 't' => self::NOW + 86400],
            $signer->verifySigned($this->jar[AgentCookie::COOKIE_NAME])
        );
    }

    public function testMissingCookieIsSetAgainOnALaterCall(): void
    {
        $this->send(['t' => 'mcp', 'tool' => 'get_product', 'ok' => 1, 'n' => 0]);
        $this->assertCount(1, $this->cookieWrites, 'no valid tag yet: tagged even without n');
        $this->send(['t' => 'mcp', 'tool' => 'get_product', 'ok' => 1, 'n' => 0]);
        $this->assertCount(1, $this->cookieWrites);
    }

    public function testNoCookieWithoutConsentButTheCallIsCounted(): void
    {
        $this->send(['t' => 'mcp', 'tool' => 'search_products', 'ok' => 1, 'n' => 1], ['consent' => false]);
        $this->send(['t' => 'mcp', 'tool' => 'get_cart', 'ok' => 1, 'n' => 0], ['consent' => false]);
        $this->assertSame([], $this->cookieWrites);
        $this->assertSame([], $this->jar);
        $this->assertCount(2, $this->queries, 'aggregate counts hold no personal data');
    }

    public function testDatabaseFailureIsLoggedAndStill204(): void
    {
        $this->send(['t' => 'mcp', 'tool' => 'get_cart', 'ok' => 1, 'n' => 1], ['dbThrows' => true]);
        $this->assertSame([], $this->queries);
        $this->assertCount(1, $this->warnings);
        $this->assertStringContainsString('deadlock', $this->warnings[0]);
    }

    public function testHumanBeaconsNeverTouchTheAgentCounters(): void
    {
        $this->send(['t' => 'land', 'p' => '/deep', 's' => 1]);
        $this->send(['t' => 'ai', 'h' => 'assistant.example.invalid', 'u' => '', 'p' => '/x']);
        $this->send(['t' => 'land', 'p' => '/deep', 'tool' => 'get_cart', 'ok' => 1, 'n' => 1]);
        $this->assertSame([], $this->queries);
        $this->assertArrayNotHasKey(AgentCookie::COOKIE_NAME, $this->jar);
        $this->assertNotSame([], $this->visitCalls, 'the human beacons themselves were processed');
    }

    /**
     * @return array<string, array{0: array, 1: array}>
     */
    public static function rejectedBeacons(): array
    {
        $ok = ['t' => 'mcp', 'tool' => 'search_products', 'ok' => 1, 'n' => 1];
        return [
            'module disabled' => [$ok, ['enabled' => false]],
            'visit tracking off' => [$ok, ['trackVisits' => false]],
            'webmcp disabled' => [$ok, ['webmcp' => false]],
            'call tracking off' => [$ok, ['trackCalls' => false]],
            'tool not selected' => [['tool' => 'add_to_cart'] + $ok, []],
            'no tool selected' => [$ok, ['tools' => []]],
            'unknown tool' => [['tool' => 'delete_everything'] + $ok, ['tools' => WebmcpTools::TOOLS]],
            'tool upper case' => [['tool' => 'GET_CART'] + $ok, []],
            'tool padded' => [['tool' => 'get_cart '] + $ok, []],
            'tool missing' => [['t' => 'mcp', 'ok' => 1, 'n' => 1], []],
            'tool not string' => [['tool' => ['get_cart']] + $ok, []],
            'tool number' => [['tool' => 3] + $ok, []],
            'ok missing' => [['t' => 'mcp', 'tool' => 'get_cart', 'n' => 1], []],
            'ok true' => [['ok' => true] + $ok, []],
            'ok string' => [['ok' => '1'] + $ok, []],
            'ok two' => [['ok' => 2] + $ok, []],
            'ok negative' => [['ok' => -1] + $ok, []],
            'ok null' => [['ok' => null] + $ok, []],
            'n true' => [['n' => true] + $ok, []],
            'n string' => [['n' => '1'] + $ok, []],
            'n two' => [['n' => 2] + $ok, []],
            'n null' => [['n' => null] + $ok, []],
            'type upper case' => [['t' => 'MCP'] + $ok, []],
            'rate limited' => [$ok, ['allow' => false]],
            'foreign origin' => [$ok, ['origin' => 'https://evil.example.invalid']],
            'look-alike origin' => [$ok, ['origin' => 'https://shop.test.example.invalid']],
            'no origin' => [$ok, ['origin' => null]],
            'known ai bot' => [$ok, ['knownBot' => true]],
            'headless agent' => [$ok, ['ua' => 'Mozilla/5.0 (X11; Linux x86_64) HeadlessChrome/149.0 Safari/537.36']],
            'generic crawler' => [$ok, ['ua' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot)']],
            'not a browser' => [$ok, ['ua' => 'curl/8.0']],
            'oversized' => [$ok + ['pad' => str_repeat('a', Index::MAX_BODY)], []],
        ];
    }

    /**
     * @dataProvider rejectedBeacons
     * @param array $payload
     * @param array $options
     */
    #[DataProvider('rejectedBeacons')]
    public function testRejectedBeaconsWriteNothing(array $payload, array $options): void
    {
        $this->send($payload, $options);
        $this->assertSame([], $this->queries);
        $this->assertSame([], $this->cookieWrites);
        $this->assertSame([], $this->visitCalls);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rejectedBodies(): array
    {
        return [
            'empty' => [''],
            'bad json' => ['{"t":"mcp","tool":"get_cart",'],
            'json list' => ['["mcp","get_cart",1]'],
            'too deep' => [(string)json_encode(['t' => 'mcp', 'tool' => 'get_cart', 'ok' => 1, 'x' => [[[[1]]]]])],
            'ok float' => ['{"t":"mcp","tool":"get_cart","ok":1.0,"n":0}'],
            'ok exponent' => ['{"t":"mcp","tool":"get_cart","ok":1e0,"n":0}'],
            'n float' => ['{"t":"mcp","tool":"get_cart","ok":1,"n":1.0}'],
        ];
    }

    /**
     * @dataProvider rejectedBodies
     * @param string $body
     */
    #[DataProvider('rejectedBodies')]
    public function testMalformedBodiesWriteNothing(string $body): void
    {
        $this->send($body);
        $this->assertSame([], $this->queries);
        $this->assertSame([], $this->cookieWrites);
    }

    public function testBodyAtTheSizeLimitIsAcceptedAndOneByteMoreIsNot(): void
    {
        $base = (string)json_encode(['t' => 'mcp', 'tool' => 'get_cart', 'ok' => 1, 'n' => 0, 'x' => '']);
        $body = substr($base, 0, -2) . str_repeat('a', Index::MAX_BODY - strlen($base)) . '"}';
        $this->assertSame(Index::MAX_BODY, strlen($body));
        $this->send($body);
        $this->assertCount(1, $this->queries, 'extra fields are ignored');
        $this->send(substr($body, 0, -2) . 'a"}');
        $this->assertCount(1, $this->queries);
    }

    public function testEveryKnownToolIsAcceptedWhenSelected(): void
    {
        foreach (WebmcpTools::TOOLS as $tool) {
            $this->send(['t' => 'mcp', 'tool' => $tool, 'ok' => 1, 'n' => 0], ['tools' => WebmcpTools::TOOLS]);
        }
        $this->assertSame(WebmcpTools::TOOLS, array_map(static fn (array $q) => $q[1][2], $this->queries));
    }

    public function testCallsWithinAnHourOfTheLastRefreshSetNoCookie(): void
    {
        $this->send(['t' => 'mcp', 'tool' => 'search_products', 'ok' => 1, 'n' => 1]);
        foreach ([1, 60, 1800, 3599, 3600] as $offset) {
            $this->send(['t' => 'mcp', 'tool' => 'get_product', 'ok' => 1, 'n' => 0], ['now' => self::NOW + $offset]);
        }
        $this->assertCount(1, $this->cookieWrites, 'no Set-Cookie on every call');
        $this->assertCount(6, $this->queries, 'every call is still counted');
    }

    public function testACallMoreThanAnHourAfterTheLastCallRefreshesTAndKeepsFt(): void
    {
        $this->send(['t' => 'mcp', 'tool' => 'search_products', 'ok' => 1, 'n' => 1]);
        $this->send(['t' => 'mcp', 'tool' => 'get_product', 'ok' => 1, 'n' => 0], ['now' => self::NOW + 3601]);
        [, $signer] = $this->build();
        $this->assertCount(2, $this->cookieWrites);
        $this->assertSame(
            ['k' => 'ag', 'ft' => self::NOW, 't' => self::NOW + 3601],
            $signer->verifySigned($this->jar[AgentCookie::COOKIE_NAME])
        );
        $this->assertSame(30 * 86400, $this->cookieWrites[1][2]->getDuration(), 'the 30 days count from the refresh');

        // The next refresh happens an hour after the refreshed t, not after the first call.
        $this->send(['t' => 'mcp', 'tool' => 'get_cart', 'ok' => 1, 'n' => 0], ['now' => self::NOW + 7000]);
        $this->assertCount(2, $this->cookieWrites);
        $this->send(['t' => 'mcp', 'tool' => 'get_cart', 'ok' => 0, 'n' => 0], ['now' => self::NOW + 7202]);
        $this->assertCount(3, $this->cookieWrites);
        $this->assertSame(
            ['k' => 'ag', 'ft' => self::NOW, 't' => self::NOW + 7202],
            $signer->verifySigned($this->jar[AgentCookie::COOKIE_NAME])
        );
    }

    public function testAnActiveAgentKeepsItsTagPastThirtyDaysFromTheFirstCall(): void
    {
        $this->send(['t' => 'mcp', 'tool' => 'search_products', 'ok' => 1, 'n' => 1]);
        for ($day = 10; $day <= 40; $day += 10) {
            $this->send(['t' => 'mcp', 'tool' => 'get_product', 'ok' => 1, 'n' => 0], ['now' => self::NOW + $day * 86400]);
        }
        [, $signer] = $this->build();
        $this->assertSame(
            ['k' => 'ag', 'ft' => self::NOW, 't' => self::NOW + 40 * 86400],
            $signer->verifySigned($this->jar[AgentCookie::COOKIE_NAME]),
            'first call kept, last call follows the agent'
        );
        $this->assertCount(5, $this->cookieWrites);
    }

    public function testNoRefreshWithoutConsent(): void
    {
        $this->send(['t' => 'mcp', 'tool' => 'search_products', 'ok' => 1, 'n' => 1]);
        $this->send(['t' => 'mcp', 'tool' => 'get_cart', 'ok' => 1, 'n' => 0], ['now' => self::NOW + 7200, 'consent' => false]);
        $this->assertCount(1, $this->cookieWrites);
    }
}
