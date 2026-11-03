<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Observer;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Sales\Api\Data\OrderInterface;
use Panth\AiVisibility\Api\AttributionCookieInterface;
use Panth\AiVisibility\Model\Attribution;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Observer\AttributeOrder;
use Panth\AiVisibility\Service\Agent\AgentCookie;
use Panth\AiVisibility\Service\Learning\ProbableCookie;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AttributeOrderTest extends TestCase
{
    /**
     * @var array<int, array{0: string, 1: array}>
     */
    private array $queries = [];

    /**
     * @var array<int, string>
     */
    private array $warnings = [];

    /**
     * @var int
     */
    private int $cookieReads = 0;

    /**
     * @var int
     */
    private int $agentReads = 0;

    /**
     * @var int
     */
    private int $firstAt = 0;

    /**
     * @var int
     */
    private int $lastAt = 0;

    /**
     * @var \Throwable|null
     */
    private ?\Throwable $queryError = null;

    /**
     * Rows already stored, keyed by order id (emulates the primary key + INSERT IGNORE)
     *
     * @var array<int, array>
     */
    private array $stored = [];

    /**
     * @param Attribution|null|\Throwable $cookie
     * @param string|\Throwable $area
     * @param bool $enabled
     * @param array|null $probable Probable AI tag returned by the probable cookie
     * @param bool $hidden hidden/enabled
     * @param array|null|\Throwable|AgentCookie $agent Agent tag returned by the agent cookie, or a real cookie service
     * @param bool $webmcp webmcp/enabled
     * @param bool $track webmcp/track_calls
     * @return AttributeOrder
     */
    private function observer(
        $cookie,
        $area = 'frontend',
        bool $enabled = true,
        ?array $probable = null,
        bool $hidden = true,
        $agent = null,
        bool $webmcp = true,
        bool $track = true
    ): AttributeOrder {
        $cookieService = $this->createStub(AttributionCookieInterface::class);
        $cookieService->method('read')->willReturnCallback(function () use ($cookie) {
            $this->cookieReads++;
            if ($cookie instanceof \Throwable) {
                throw $cookie;
            }
            return $cookie;
        });

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('quoteIdentifier')->willReturnCallback(static fn ($name) => '`' . $name . '`');
        $connection->method('query')->willReturnCallback(function ($sql, $bind = []) {
            if ($this->queryError !== null) {
                throw $this->queryError;
            }
            $this->queries[] = [$sql, $bind];
            $orderId = (int)$bind[0];
            if (str_starts_with($sql, 'INSERT IGNORE ') && !isset($this->stored[$orderId])) {
                $this->stored[$orderId] = $bind;
            }
            return $this->createStub(\Zend_Db_Statement_Interface::class);
        });

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name) => 'pfx_' . $name);

        $state = $this->createStub(State::class);
        if ($area instanceof \Throwable) {
            $state->method('getAreaCode')->willThrowException($area);
        } else {
            $state->method('getAreaCode')->willReturn($area);
        }

        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturn($enabled);
        $config->method('attributionWindowDays')->willReturn(30);
        $config->method('hiddenEnabled')->willReturn($hidden);
        $config->method('hiddenProbableThreshold')->willReturn(80);
        $config->method('webmcpEnabled')->willReturn($webmcp);
        $config->method('webmcpTrackCalls')->willReturn($track);

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function ($message): void {
            $this->warnings[] = (string)$message;
        });

        $probableCookie = $this->createStub(ProbableCookie::class);
        $probableCookie->method('read')->willReturn($probable);

        if ($agent instanceof AgentCookie) {
            $agentCookie = $agent;
        } else {
            $agentCookie = $this->createStub(AgentCookie::class);
            $agentCookie->method('read')->willReturnCallback(function () use ($agent): ?array {
                $this->agentReads++;
                if ($agent instanceof \Throwable) {
                    throw $agent;
                }
                return $agent;
            });
        }

        return new AttributeOrder($cookieService, $resource, $state, $config, $logger, $probableCookie, $agentCookie);
    }

    private function event(?object $order): Observer
    {
        $event = new Event(['order' => $order]);
        return new Observer(['event' => $event]);
    }

    private function namedEvent(string $name, array $data): Observer
    {
        $event = new Event($data);
        $event->setName($name);
        return new Observer(['event' => $event]);
    }

    private function order(int $id = 1001, int $storeId = 1): OrderInterface
    {
        $order = $this->createStub(OrderInterface::class);
        $order->method('getEntityId')->willReturn($id);
        $order->method('getStoreId')->willReturn($storeId);
        return $order;
    }

    private function attribution(): Attribution
    {
        return new Attribution('chatgpt', $this->firstAt, 'perplexity', $this->lastAt, '/gear/tent.html');
    }

    protected function setUp(): void
    {
        $this->firstAt = time() - 2 * 86400;
        $this->lastAt = time() - 86400;
    }

    public function testNoCookieWritesNothing(): void
    {
        $this->observer(null)->execute($this->event($this->order()));
        $this->assertSame(1, $this->cookieReads);
        $this->assertSame([], $this->queries);
        $this->assertSame([], $this->warnings);
    }

    public function testProbableTagIsStoredWithoutConfirmedAttribution(): void
    {
        $at = time() - 3600;
        $probable = ['probability' => 0.86, 'at' => $at, 'landing_path' => '/gear/tent.html'];
        $this->observer(null, 'frontend', true, $probable)->execute($this->event($this->order(1001)));

        $this->assertCount(1, $this->queries);
        [$sql, $bind] = $this->queries[0];
        $this->assertStringStartsWith('INSERT IGNORE INTO `pfx_panth_aiv_order` (`order_id`, `channel`, ', $sql);
        $this->assertStringContainsString('`probability`', $sql);
        $this->assertSame(1001, $bind[0]);
        $this->assertSame('probable_ai', $bind[1], 'channel');
        $this->assertSame('probable_ai', $bind[2], 'neutral first source, never a confirmed source code');
        $this->assertSame(gmdate('Y-m-d H:i:s', $at), $bind[3]);
        $this->assertSame('probable_ai', $bind[4]);
        $this->assertSame('/gear/tent.html', $bind[6]);
        $this->assertSame(0.86, $bind[7]);
        $this->assertSame(0, $bind[9]);
    }

    public function testConfirmedAttributionAlwaysWinsOverProbable(): void
    {
        $probable = ['probability' => 0.99, 'at' => time(), 'landing_path' => '/x'];
        $this->observer($this->attribution(), 'frontend', true, $probable)->execute($this->event($this->order(1001)));
        $this->assertCount(1, $this->queries);
        $this->assertSame('referral', $this->queries[0][1][1]);
    }

    public function testExpiredConfirmedAttributionFallsBackToProbable(): void
    {
        $expired = new Attribution('chatgpt', time() - 40 * 86400, 'chatgpt', time() - 31 * 86400, '/a');
        $probable = ['probability' => 0.9, 'at' => time(), 'landing_path' => '/x'];
        $this->observer($expired, 'frontend', true, $probable)->execute($this->event($this->order(1001)));
        $this->assertSame('probable_ai', $this->queries[0][1][1]);
    }

    public function testProbableBelowThresholdOrFeatureOffWritesNothing(): void
    {
        $low = ['probability' => 0.79, 'at' => time(), 'landing_path' => '/x'];
        $this->observer(null, 'frontend', true, $low)->execute($this->event($this->order(1001)));
        $high = ['probability' => 0.95, 'at' => time(), 'landing_path' => '/x'];
        $this->observer(null, 'frontend', true, $high, false)->execute($this->event($this->order(1002)));
        $this->assertSame([], $this->queries);
    }

    public function testExpiredAttributionWritesNothing(): void
    {
        // The cookie service already returns null for expired values; the observer double-checks the window.
        $expired = new Attribution('chatgpt', time() - 40 * 86400, 'chatgpt', time() - 31 * 86400, '/a');
        $this->observer($expired)->execute($this->event($this->order()));
        $this->assertSame(1, $this->cookieReads);
        $this->assertSame([], $this->queries);
        $this->assertSame([], $this->warnings);
    }

    public function testAttributionInsideTheWindowIsWritten(): void
    {
        $recent = new Attribution('chatgpt', time() - 40 * 86400, 'gemini', time() - 29 * 86400, '/a');
        $this->observer($recent)->execute($this->event($this->order()));
        $this->assertCount(1, $this->queries);
    }

    public function testValidCookieInsertsReferralRow(): void
    {
        $before = time();
        $this->observer($this->attribution())->execute($this->event($this->order(1001)));
        $after = time();

        $this->assertCount(1, $this->queries);
        [$sql, $bind] = $this->queries[0];
        $this->assertStringStartsWith('INSERT IGNORE INTO `pfx_panth_aiv_order` (', $sql);
        $this->assertSame(
            'INSERT IGNORE INTO `pfx_panth_aiv_order` (`order_id`, `channel`, `first_source`, `first_at`, '
            . '`last_source`, `last_at`, `landing_path`, `created_at`, `is_simulated`) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            $sql
        );
        $this->assertSame(1001, $bind[0]);
        $this->assertSame('referral', $bind[1]);
        $this->assertSame('chatgpt', $bind[2]);
        $this->assertSame(gmdate('Y-m-d H:i:s', $this->firstAt), $bind[3]);
        $this->assertSame('perplexity', $bind[4]);
        $this->assertSame(gmdate('Y-m-d H:i:s', $this->lastAt), $bind[5]);
        $this->assertSame('/gear/tent.html', $bind[6]);
        $created = strtotime($bind[7] . ' UTC');
        $this->assertGreaterThanOrEqual($before, $created);
        $this->assertLessThanOrEqual($after, $created);
        $this->assertSame(0, $bind[8]);
        $this->assertSame([], $this->warnings);
    }

    public function testDuplicateOrderKeepsFirstRow(): void
    {
        $observer = $this->observer($this->attribution());
        $observer->execute($this->event($this->order(7)));
        $first = $this->stored[7];
        $observer->execute($this->event($this->order(7)));

        $this->assertCount(2, $this->queries);
        $this->assertStringStartsWith('INSERT IGNORE INTO', $this->queries[1][0]);
        $this->assertCount(1, $this->stored);
        $this->assertSame($first, $this->stored[7]);
        $this->assertSame([], $this->warnings);
    }

    public function testMultishippingOrdersAreAllAttributedWithOneCookieRead(): void
    {
        $observer = $this->observer($this->attribution());
        $observer->execute($this->namedEvent(
            AttributeOrder::EVENT_SUBMIT_ALL_AFTER,
            ['orders' => [$this->order(11), $this->order(12), $this->order(0), new \stdClass()], 'quote' => null]
        ));

        $this->assertSame([11, 12], array_keys($this->stored));
        $this->assertCount(2, $this->queries);
        $this->assertSame(1, $this->cookieReads);
        $this->assertSame('chatgpt', $this->stored[12][2]);
        $this->assertSame([], $this->warnings);
    }

    public function testMultishippingSkipsOrdersOfDisabledStores(): void
    {
        $this->observer($this->attribution(), 'frontend', false)->execute($this->namedEvent(
            AttributeOrder::EVENT_SUBMIT_ALL_AFTER,
            ['orders' => [$this->order(11), $this->order(12)]]
        ));
        $this->assertSame([], $this->queries);
        $this->assertSame(0, $this->cookieReads);
    }

    public function testOnePageCheckoutIsNotWrittenTwice(): void
    {
        $observer = $this->observer($this->attribution());
        $order = $this->order(7);
        $observer->execute($this->namedEvent('sales_model_service_quote_submit_success', ['order' => $order]));
        $observer->execute($this->namedEvent(AttributeOrder::EVENT_SUBMIT_ALL_AFTER, ['order' => $order]));

        $this->assertCount(1, $this->queries);
        $this->assertSame(1, $this->cookieReads);
        $this->assertSame([7], array_keys($this->stored));
    }

    public function testObserverIsRegisteredForOnePageAndMultishippingCheckout(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/etc/events.xml');
        $events = [];
        foreach ($xml->event as $event) {
            foreach ($event->observer as $observer) {
                $events[(string)$event['name']] = (string)$observer['instance'];
            }
        }
        $this->assertSame(AttributeOrder::class, $events['sales_model_service_quote_submit_success'] ?? null);
        $this->assertSame(AttributeOrder::class, $events[AttributeOrder::EVENT_SUBMIT_ALL_AFTER] ?? null);
    }

    public function testAdminAreaIsSkippedWithoutReadingTheCookie(): void
    {
        $this->observer($this->attribution(), 'adminhtml')->execute($this->event($this->order()));
        $this->assertSame(0, $this->cookieReads);
        $this->assertSame([], $this->queries);
    }

    public function testUnknownAreaIsTreatedAsStorefront(): void
    {
        $area = new \Magento\Framework\Exception\LocalizedException(__('Area code is not set'));
        $this->observer($this->attribution(), $area)->execute($this->event($this->order()));
        $this->assertCount(1, $this->queries);
    }

    public function testDisabledStoreIsSkipped(): void
    {
        $this->observer($this->attribution(), 'frontend', false)->execute($this->event($this->order()));
        $this->assertSame(0, $this->cookieReads);
        $this->assertSame([], $this->queries);
    }

    public function testMissingOrUnsavedOrderIsSkipped(): void
    {
        $observer = $this->observer($this->attribution());
        $observer->execute($this->event(null));
        $observer->execute($this->event(new \stdClass()));
        $observer->execute($this->event($this->order(0)));
        $this->assertSame([], $this->queries);
        $this->assertSame(0, $this->cookieReads);
    }

    public function testDatabaseErrorNeverEscapes(): void
    {
        $this->queryError = new \RuntimeException('SQLSTATE[23000] constraint');
        $this->observer($this->attribution())->execute($this->event($this->order()));
        $this->assertCount(1, $this->warnings);
        $this->assertStringContainsString('SQLSTATE[23000]', $this->warnings[0]);
    }

    public function testCookieErrorNeverEscapes(): void
    {
        $this->observer(new \Error('broken'))->execute($this->event($this->order()));
        $this->assertSame([], $this->queries);
        $this->assertCount(1, $this->warnings);
    }

    public function testLongValuesAreCutAndMissingTouchFallsBack(): void
    {
        $attribution = new Attribution('', 0, str_repeat('s', 80), $this->lastAt, '/' . str_repeat('p', 600));
        $this->observer($attribution)->execute($this->event($this->order()));

        $bind = $this->queries[0][1];
        $this->assertSame(str_repeat('s', 64), $bind[2]);
        $this->assertSame(str_repeat('s', 64), $bind[4]);
        $this->assertSame(gmdate('Y-m-d H:i:s', $this->lastAt), $bind[3]);
        $this->assertSame(512, strlen($bind[6]));
    }

    public function testEmptyLandingPathIsStoredAsNull(): void
    {
        $this->observer(new Attribution('claude', $this->lastAt, 'claude', $this->lastAt, ''))
            ->execute($this->event($this->order()));
        $this->assertNull($this->queries[0][1][6]);
    }

    public function testAttributionWithoutAnySourceIsIgnored(): void
    {
        $this->observer(new Attribution('', $this->lastAt, ' ', $this->lastAt, '/x'))
            ->execute($this->event($this->order()));
        $this->assertSame([], $this->queries);
    }

    // ------------------------------------------------------------------ browser agent (WebMCP) precedence

    /**
     * Valid agent tag: first and last tool call
     *
     * @return array{first_at: int, last_at: int}
     */
    private function agent(): array
    {
        return ['first_at' => time() - 1800, 'last_at' => time() - 300];
    }

    /**
     * Precedence matrix: referral cookie / agent cookie / probable cookie => stored channel (null = nothing)
     *
     * @return array<string, array{0: bool, 1: string, 2: bool, 3: string|null}>
     */
    public static function precedenceMatrix(): array
    {
        return [
            'referral + agent + probable' => [true, 'valid', true, 'referral'],
            'referral + agent' => [true, 'valid', false, 'referral'],
            'agent only' => [false, 'valid', false, 'webmcp'],
            'agent + probable' => [false, 'valid', true, 'webmcp'],
            'agent with bad signature (read null) + probable' => [false, 'bad', true, 'probable_ai'],
            'agent with bad signature (read null)' => [false, 'bad', false, null],
            'probable only' => [false, 'none', true, 'probable_ai'],
            'nothing' => [false, 'none', false, null],
        ];
    }

    /**
     * @dataProvider precedenceMatrix
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('precedenceMatrix')]
    public function testPrecedenceMatrix(bool $referral, string $agent, bool $probable, ?string $channel): void
    {
        $probableTag = $probable ? ['probability' => 0.95, 'at' => time() - 60, 'landing_path' => '/x'] : null;
        $this->observer(
            $referral ? $this->attribution() : null,
            'frontend',
            true,
            $probableTag,
            true,
            $agent === 'valid' ? $this->agent() : null
        )->execute($this->event($this->order(1001)));

        if ($channel === null) {
            $this->assertSame([], $this->queries);
        } else {
            $this->assertCount(1, $this->queries);
            $this->assertSame($channel, $this->queries[0][1][1]);
        }
        $this->assertSame([], $this->warnings);
        // A confirmed referral wins without reading the agent cookie.
        $this->assertSame($referral ? 0 : 1, $this->agentReads);
    }

    public function testAgentTagIsStoredAsWebmcpChannelWithoutProbabilityOrLandingPage(): void
    {
        $tag = $this->agent();
        $before = time();
        $this->observer(null, 'frontend', true, null, false, $tag)->execute($this->event($this->order(1001)));
        $after = time();

        $this->assertCount(1, $this->queries);
        [$sql, $bind] = $this->queries[0];
        $this->assertSame(
            'INSERT IGNORE INTO `pfx_panth_aiv_order` (`order_id`, `channel`, `first_source`, `first_at`, '
            . '`last_source`, `last_at`, `landing_path`, `probability`, `created_at`, `is_simulated`) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            $sql
        );
        $this->assertSame(1001, $bind[0]);
        $this->assertSame(AttributeOrder::CHANNEL_WEBMCP, $bind[1]);
        $this->assertSame('webmcp', $bind[1]);
        $this->assertSame(AttributeOrder::SOURCE_WEBMCP, $bind[2]);
        $this->assertSame(gmdate('Y-m-d H:i:s', $tag['first_at']), $bind[3], 'first_at = first tool call');
        $this->assertSame('webmcp', $bind[4]);
        $this->assertSame(gmdate('Y-m-d H:i:s', $tag['last_at']), $bind[5], 'last_at = last tool call');
        $this->assertNull($bind[6], 'no landing path');
        $this->assertNull($bind[7], 'no probability: not an estimate');
        $created = strtotime($bind[8] . ' UTC');
        $this->assertGreaterThanOrEqual($before, $created);
        $this->assertLessThanOrEqual($after, $created);
        $this->assertSame(0, $bind[9]);
        $this->assertSame([], $this->warnings);
    }

    public function testAgentTagWorksWithHiddenTrafficSwitchedOff(): void
    {
        $this->observer(null, 'frontend', true, null, false, $this->agent())->execute($this->event($this->order()));
        $this->assertSame('webmcp', $this->queries[0][1][1]);
    }

    public function testAgentTagWithOneTimeOnlyUsesItForBothTouches(): void
    {
        $at = time() - 120;
        $this->observer(null, 'frontend', true, null, true, ['first_at' => 0, 'last_at' => $at])
            ->execute($this->event($this->order()));
        $bind = $this->queries[0][1];
        $this->assertSame(gmdate('Y-m-d H:i:s', $at), $bind[3]);
        $this->assertSame(gmdate('Y-m-d H:i:s', $at), $bind[5]);
    }

    public function testExpiredConfirmedAttributionFallsBackToAgent(): void
    {
        $expired = new Attribution('chatgpt', time() - 40 * 86400, 'chatgpt', time() - 31 * 86400, '/a');
        $probable = ['probability' => 0.9, 'at' => time(), 'landing_path' => '/x'];
        $this->observer($expired, 'frontend', true, $probable, true, $this->agent())
            ->execute($this->event($this->order(1001)));
        $this->assertSame('webmcp', $this->queries[0][1][1]);
    }

    /**
     * @return array<string, array{0: bool, 1: bool}>
     */
    public static function webmcpSwitches(): array
    {
        return [
            'webmcp disabled' => [false, true],
            'tracking off' => [true, false],
            'both off' => [false, false],
        ];
    }

    /**
     * @dataProvider webmcpSwitches
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('webmcpSwitches')]
    public function testDisabledWebmcpOrTrackingOffIgnoresTheAgentCookie(bool $webmcp, bool $track): void
    {
        $probable = ['probability' => 0.9, 'at' => time(), 'landing_path' => '/x'];
        $this->observer(null, 'frontend', true, $probable, true, $this->agent(), $webmcp, $track)
            ->execute($this->event($this->order(1001)));
        $this->assertSame('probable_ai', $this->queries[0][1][1], 'falls back to the 1.2 probable AI path');
        $this->assertSame(0, $this->agentReads, 'the cookie is not even read');

        $this->queries = [];
        $this->observer(null, 'frontend', true, null, true, $this->agent(), $webmcp, $track)
            ->execute($this->event($this->order(1002)));
        $this->assertSame([], $this->queries);
    }

    public function testAgentCookieErrorIsLoggedAndFallsBackToProbable(): void
    {
        $probable = ['probability' => 0.9, 'at' => time(), 'landing_path' => '/x'];
        $this->observer(null, 'frontend', true, $probable, true, new \RuntimeException('broken'))
            ->execute($this->event($this->order(1001)));
        $this->assertSame('probable_ai', $this->queries[0][1][1]);
        $this->assertCount(1, $this->warnings);
        $this->assertStringContainsString('Agent cookie not read', $this->warnings[0]);
    }

    public function testMultishippingOrdersGetTheAgentTagWithOneCookieRead(): void
    {
        $observer = $this->observer(null, 'frontend', true, null, true, $this->agent());
        $observer->execute($this->namedEvent(AttributeOrder::EVENT_SUBMIT_ALL_AFTER, [
            'orders' => [$this->order(2001), $this->order(2002)],
        ]));
        $this->assertSame([2001, 2002], array_map(static fn ($query) => $query[1][0], $this->queries));
        $this->assertSame(['webmcp', 'webmcp'], array_map(static fn ($query) => $query[1][1], $this->queries));
        $this->assertSame(1, $this->agentReads);
    }

    public function testAdminOrdersNeverReadTheAgentCookie(): void
    {
        $this->observer(null, 'adminhtml', true, null, true, $this->agent())->execute($this->event($this->order()));
        $this->assertSame([], $this->queries);
        $this->assertSame(0, $this->agentReads);
    }

    /**
     * End to end with the real cookie services: an agent cookie whose signature does not match is not a browser
     * agent tag (whatever stage AgentCookie::read() is at, a tampered value never yields a webmcp row).
     */
    public function testTamperedAgentCookieWithTheRealCookieServiceIsNotAWebmcpOrder(): void
    {
        $deployment = $this->createStub(\Magento\Framework\App\DeploymentConfig::class);
        $deployment->method('get')->willReturn('unit-test-only-key');
        $cookieManager = $this->createStub(\Magento\Framework\Stdlib\CookieManagerInterface::class);
        $signer = new \Panth\AiVisibility\Service\AttributionCookie(
            $cookieManager,
            $this->createStub(\Magento\Framework\Stdlib\Cookie\CookieMetadataFactory::class),
            $deployment,
            $this->createStub(Config::class),
            $this->createStub(\Panth\AiVisibility\Service\ConsentChecker::class),
            $this->createStub(\Magento\Framework\App\RequestInterface::class),
            $this->createStub(\Magento\Framework\Stdlib\DateTime\DateTime::class),
            $this->createStub(LoggerInterface::class)
        );
        $signed = $signer->sign(['k' => AgentCookie::KIND, 'ft' => time() - 600, 't' => time() - 60]);
        $this->assertNotSame('', $signed);
        [$payload, $signature] = explode('.', $signed);
        $tampered = $payload . '.' . strrev($signature);
        $cookieManager->method('getCookie')->willReturnCallback(
            static fn ($name, $default = null) => $name === AgentCookie::COOKIE_NAME ? $tampered : $default
        );
        $dateTime = $this->createStub(\Magento\Framework\Stdlib\DateTime\DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(time());
        $agentCookie = new AgentCookie(
            $signer,
            $cookieManager,
            $this->createStub(\Magento\Framework\Stdlib\Cookie\CookieMetadataFactory::class),
            $this->createStub(\Panth\AiVisibility\Service\ConsentChecker::class),
            $this->createStub(\Magento\Framework\App\RequestInterface::class),
            $dateTime,
            $this->createStub(LoggerInterface::class)
        );
        $this->assertNull($agentCookie->read());

        $probable = ['probability' => 0.9, 'at' => time(), 'landing_path' => '/x'];
        $this->observer(null, 'frontend', true, $probable, true, $agentCookie)->execute($this->event($this->order()));
        $this->assertCount(1, $this->queries);
        $this->assertSame('probable_ai', $this->queries[0][1][1]);
    }
}
