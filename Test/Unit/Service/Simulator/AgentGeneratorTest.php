<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Simulator;

use Panth\AiVisibility\Model\Source\WebmcpTools;
use Panth\AiVisibility\Service\Simulator\AgentGenerator;
use PHPUnit\Framework\TestCase;

class AgentGeneratorTest extends TestCase
{
    private const DAYS = ['2026-03-01', '2026-03-02', '2026-03-03'];

    public function testSessionsAreSpreadExactlyByWeekdayWeight(): void
    {
        // Sunday weighs 7, Monday and Tuesday 10 (27 in all): 300 x 7 / 27 = 77.8, 300 x 10 / 27 = 111.1.
        // 299 given by the whole parts; the one left goes to the largest remainder (Sunday, 21 / 27).
        $spread = (new AgentGenerator(7, 1, 300))->sessionsPerDay(self::DAYS);
        $this->assertSame(['2026-03-01' => 78, '2026-03-02' => 111, '2026-03-03' => 111], $spread);
        $this->assertSame(
            ['2026-03-01' => 0, '2026-03-02' => 0, '2026-03-03' => 0],
            (new AgentGenerator(7, 1, 0))->sessionsPerDay(self::DAYS)
        );
        $this->assertSame([], (new AgentGenerator(7, 1, 5))->sessionsPerDay([]));
    }

    /**
     * @dataProvider totalProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('totalProvider')]
    public function testTheTotalIsAlwaysExact(int $sessions, int $days, int $seed): void
    {
        $list = [];
        for ($i = 0; $i < $days; $i++) {
            $list[] = gmdate('Y-m-d', 1767225600 + $i * 86400);
        }
        $spread = (new AgentGenerator($seed, 1, $sessions))->sessionsPerDay($list);
        $this->assertSame($sessions, array_sum($spread));
        $this->assertSame($list, array_keys($spread));
        foreach ($spread as $count) {
            $this->assertGreaterThanOrEqual(0, $count);
        }
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: int}>
     */
    public static function totalProvider(): array
    {
        return [
            'one session, many days' => [1, 60, 7],
            'fewer sessions than days' => [13, 60, 3],
            'one day' => [17, 1, 7],
            'many' => [100000, 400, 99],
            'odd' => [997, 31, 0],
        ];
    }

    public function testDayRowsHaveTheTableShapeAndCountSessionsOnTheFirstTool(): void
    {
        $rows = (new AgentGenerator(7, 3, 1))->dayRows('2026-03-02', 500);
        $this->assertNotEmpty($rows);
        $sessions = 0;
        $byTool = [];
        foreach ($rows as $row) {
            $this->assertSame(
                ['day', 'store_id', 'tool', 'calls', 'errors', 'sessions', 'is_simulated'],
                array_keys($row)
            );
            $this->assertSame('2026-03-02', $row['day']);
            $this->assertSame(3, $row['store_id']);
            $this->assertSame(1, $row['is_simulated']);
            $this->assertTrue(WebmcpTools::isTool($row['tool']));
            $this->assertGreaterThan(0, $row['calls']);
            $this->assertLessThanOrEqual($row['calls'], $row['errors']);
            $this->assertLessThanOrEqual($row['calls'], $row['sessions']);
            $sessions += $row['sessions'];
            $byTool[$row['tool']] = $row;
        }
        $this->assertSame(500, $sessions);
        // Nobody starts a session by adding to the cart.
        $this->assertSame(0, $byTool[WebmcpTools::TOOL_ADD_TO_CART]['sessions']);
        // Realistic mix: search > product details > cart > add to cart, and some errors.
        $this->assertGreaterThan($byTool['get_product']['calls'], $byTool['search_products']['calls']);
        $this->assertGreaterThan($byTool['get_cart']['calls'], $byTool['get_product']['calls']);
        $this->assertGreaterThan($byTool['add_to_cart']['calls'], $byTool['get_cart']['calls']);
        $this->assertGreaterThan(0, $byTool['add_to_cart']['calls']);
        $errors = array_sum(array_column($rows, 'errors'));
        $calls = array_sum(array_column($rows, 'calls'));
        $this->assertGreaterThan(0, $errors);
        $this->assertLessThan(intdiv($calls, 10), $errors, 'only a few calls fail');
        // Rows come in WebmcpTools::TOOLS order.
        $this->assertSame(
            array_values(array_intersect(WebmcpTools::TOOLS, array_column($rows, 'tool'))),
            array_column($rows, 'tool')
        );
    }

    public function testRowsAreDeterministicPerSeedAndDay(): void
    {
        $a = new AgentGenerator(7, 1, 100);
        $first = $a->dayRows('2026-03-02', 40);
        // Another day generated in between changes nothing (one Prng stream per day).
        $a->dayRows('2026-03-01', 70);
        $this->assertSame($first, $a->dayRows('2026-03-02', 40));
        $this->assertSame($first, (new AgentGenerator(7, 1, 999))->dayRows('2026-03-02', 40));
        $this->assertNotSame($first, (new AgentGenerator(8, 1, 100))->dayRows('2026-03-02', 40));
        $this->assertNotSame($first, $a->dayRows('2026-03-03', 40));
        $this->assertSame([], $a->dayRows('2026-03-02', 0));
    }

    public function testOrderAttributionIsAWebmcpRowLikeTheObserverWritesIt(): void
    {
        $generator = new AgentGenerator(7, 1, 10);
        $orderTs = 1772446800; // 2026-03-02 10:20:00 UTC
        $row = $generator->orderAttribution(62, $orderTs);
        $this->assertSame([
            'order_id', 'channel', 'first_source', 'first_at', 'last_source', 'last_at', 'landing_path',
            'probability', 'created_at', 'is_simulated',
        ], array_keys($row));
        $this->assertSame(62, $row['order_id']);
        $this->assertSame('webmcp', $row['channel']);
        $this->assertSame('webmcp', $row['first_source']);
        $this->assertSame('webmcp', $row['last_source']);
        $this->assertNull($row['landing_path']);
        $this->assertNull($row['probability']);
        $this->assertSame('2026-03-02 10:20:00', $row['created_at']);
        $this->assertSame(1, $row['is_simulated']);
        $first = strtotime($row['first_at'] . ' UTC');
        $last = strtotime($row['last_at'] . ' UTC');
        $this->assertGreaterThanOrEqual($orderTs - 3 * 86400, $first);
        $this->assertLessThanOrEqual($orderTs - 600, $first);
        $this->assertGreaterThanOrEqual($first, $last);
        $this->assertLessThanOrEqual($orderTs - 60, $last);
        $this->assertSame($row, (new AgentGenerator(7, 2, 500))->orderAttribution(62, $orderTs));
    }

    public function testAgentOrdersAreASmallSeededShare(): void
    {
        $generator = new AgentGenerator(7, 1, 50);
        $picked = 0;
        for ($id = 1; $id <= 2000; $id++) {
            $picked += $generator->isAgentOrder($id) ? 1 : 0;
            $this->assertSame($generator->isAgentOrder($id), (new AgentGenerator(7, 1, 3))->isAgentOrder($id));
        }
        // 6% of 2000 = 120.
        $this->assertGreaterThan(80, $picked);
        $this->assertLessThan(160, $picked);
        $this->assertFalse((new AgentGenerator(7, 1, 0))->isAgentOrder(1));
        $this->assertSame(50, $generator->sessions());
    }

    /**
     * @dataProvider invalidProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidProvider')]
    public function testOutOfRangeSessionCountsAreRejected(int $sessions): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AgentGenerator(7, 1, $sessions);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function invalidProvider(): array
    {
        return ['negative' => [-1], 'too many' => [AgentGenerator::MAX_SESSIONS + 1]];
    }
}
