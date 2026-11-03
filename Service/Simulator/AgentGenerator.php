<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Simulator;

use Panth\AiVisibility\Model\Source\WebmcpTools;
use Panth\AiVisibility\Observer\AttributeOrder;

/**
 * Pure generator of simulated browser agent (WebMCP) sessions (no database access).
 *
 * The --webmcp-sessions total is spread over the simulated days (weekdays weigh more), then every
 * session gets a sequence of tool calls: most sessions start with a search, look at one or two
 * products, some read the cart and a few add something to it; a small share of calls fail.
 * Each day draws from its own Prng stream ("webmcp:2026-01-31"), so a day's rows depend only on the
 * seed, the session total and the day list, and runs without the option never touch these streams.
 * Rows use the exact columns of panth_aiv_agent_daily; sessions count on the first tool's row, like
 * the collector does, so SUM(sessions) over tools is the number of agent sessions.
 */
class AgentGenerator
{
    public const MAX_SESSIONS = 100000;

    /**
     * Relative session volume per weekday (ISO 1 = Monday ... 7 = Sunday)
     */
    private const WEEKDAY_WEIGHTS = [1 => 10, 2 => 10, 3 => 10, 4 => 10, 5 => 9, 6 => 7, 7 => 7];

    /**
     * First tool of a session
     */
    private const FIRST_TOOL = [
        WebmcpTools::TOOL_SEARCH_PRODUCTS => 72,
        WebmcpTools::TOOL_GET_PRODUCT => 20,
        WebmcpTools::TOOL_GET_CART => 8,
    ];

    /**
     * Error chance per call, per mille (add_to_cart fails more often: options, stock, form key)
     */
    private const ERROR_PERMILLE = [
        WebmcpTools::TOOL_SEARCH_PRODUCTS => 20,
        WebmcpTools::TOOL_GET_PRODUCT => 30,
        WebmcpTools::TOOL_GET_CART => 10,
        WebmcpTools::TOOL_ADD_TO_CART => 90,
    ];

    /**
     * Share of attributed orders (--with-orders) that get the webmcp channel, per mille
     */
    public const ORDER_PERMILLE = 60;

    /**
     * @param int $seed
     * @param int $storeId
     * @param int $sessions Total agent sessions over the run (0 = none)
     */
    public function __construct(
        private readonly int $seed,
        private readonly int $storeId,
        private readonly int $sessions
    ) {
        if ($sessions < 0 || $sessions > self::MAX_SESSIONS) {
            throw new \InvalidArgumentException('The number of agent sessions is out of range.');
        }
    }

    /**
     * Total agent sessions of the run
     *
     * @return int
     */
    public function sessions(): int
    {
        return $this->sessions;
    }

    /**
     * Sessions per day: the exact total, spread by weekday weight (largest remainder, ties by a seeded order)
     *
     * @param string[] $days 'Y-m-d', in order
     * @return array<string, int> day => sessions
     */
    public function sessionsPerDay(array $days): array
    {
        $days = array_values($days);
        $result = array_fill_keys($days, 0);
        if ($this->sessions === 0 || !$days) {
            return $result;
        }
        $weights = [];
        foreach ($days as $day) {
            $weekday = (int) gmdate('N', TrafficGenerator::dayStart($day));
            $weights[$day] = self::WEEKDAY_WEIGHTS[$weekday];
        }
        $total = array_sum($weights);
        $remainders = [];
        $given = 0;
        foreach ($weights as $day => $weight) {
            $result[$day] = intdiv($this->sessions * $weight, $total);
            $given += $result[$day];
            $remainders[$day] = ($this->sessions * $weight) % $total;
        }
        $tieBreak = [];
        $prng = new Prng($this->seed, 'webmcp:spread');
        foreach ($days as $day) {
            $tieBreak[$day] = $prng->nextInt32();
        }
        uksort($remainders, static function (string $a, string $b) use ($remainders, $tieBreak): int {
            return [$remainders[$b], $tieBreak[$a], $a] <=> [$remainders[$a], $tieBreak[$b], $b];
        });
        foreach (array_keys($remainders) as $day) {
            if ($given >= $this->sessions) {
                break;
            }
            $result[$day]++;
            $given++;
        }
        return $result;
    }

    /**
     * Rows for panth_aiv_agent_daily of one day (tools without calls are left out)
     *
     * @param string $day 'Y-m-d'
     * @param int $sessions Sessions of the day (from sessionsPerDay())
     * @return array<int, array{day: string, store_id: int, tool: string, calls: int, errors: int,
     *     sessions: int, is_simulated: int}>
     */
    public function dayRows(string $day, int $sessions): array
    {
        $counts = [];
        foreach (WebmcpTools::TOOLS as $tool) {
            $counts[$tool] = ['calls' => 0, 'errors' => 0, 'sessions' => 0];
        }
        $prng = new Prng($this->seed, 'webmcp:' . $day);
        for ($i = 0; $i < $sessions; $i++) {
            $calls = $this->sessionCalls($prng);
            $counts[$calls[0]]['sessions']++;
            foreach ($calls as $tool) {
                $counts[$tool]['calls']++;
                if ($prng->chance(self::ERROR_PERMILLE[$tool])) {
                    $counts[$tool]['errors']++;
                }
            }
        }
        $rows = [];
        foreach ($counts as $tool => $count) {
            if ($count['calls'] === 0) {
                continue;
            }
            $rows[] = [
                'day' => $day,
                'store_id' => $this->storeId,
                'tool' => $tool,
                'calls' => $count['calls'],
                'errors' => $count['errors'],
                'sessions' => $count['sessions'],
                'is_simulated' => 1,
            ];
        }
        return $rows;
    }

    /**
     * Tool calls of one session, in order (never empty)
     *
     * @param Prng $prng
     * @return string[]
     */
    private function sessionCalls(Prng $prng): array
    {
        $first = (string) $prng->weighted(self::FIRST_TOOL);
        $calls = [];
        $viewed = false;
        if ($first === WebmcpTools::TOOL_GET_CART) {
            $calls[] = WebmcpTools::TOOL_GET_CART;
            if (!$prng->chance(500)) {
                return $calls;
            }
            $first = WebmcpTools::TOOL_SEARCH_PRODUCTS;
        }
        if ($first === WebmcpTools::TOOL_SEARCH_PRODUCTS) {
            $searches = $prng->int(1, 4);
            for ($s = 0; $s < $searches; $s++) {
                $calls[] = WebmcpTools::TOOL_SEARCH_PRODUCTS;
            }
            if ($prng->chance(700)) {
                $views = $prng->int(1, 2);
                for ($v = 0; $v < $views; $v++) {
                    $calls[] = WebmcpTools::TOOL_GET_PRODUCT;
                }
                $viewed = true;
            }
        } else {
            $views = $prng->int(1, 2);
            for ($v = 0; $v < $views; $v++) {
                $calls[] = WebmcpTools::TOOL_GET_PRODUCT;
            }
            $viewed = true;
        }
        if ($viewed && $prng->chance(200)) {
            $calls[] = WebmcpTools::TOOL_ADD_TO_CART;
        }
        if ($prng->chance(350)) {
            $calls[] = WebmcpTools::TOOL_GET_CART;
        }
        return $calls;
    }

    /**
     * Whether an attributed order of a --with-orders run gets the webmcp channel (keyed by the order ID)
     *
     * @param int $orderId
     * @return bool
     */
    public function isAgentOrder(int $orderId): bool
    {
        return $this->sessions > 0 && (new Prng($this->seed, 'webmcp:pick:' . $orderId))->chance(self::ORDER_PERMILLE);
    }

    /**
     * Row for panth_aiv_order with channel webmcp, shaped like the order observer writes it
     *
     * First tool call 10 minutes to 3 days before the order, last call between that and the order;
     * no landing path and no probability.
     *
     * @param int $orderId sales_order.entity_id
     * @param int $orderTs Order creation time (unix, UTC)
     * @return array<string, int|string|null>
     */
    public function orderAttribution(int $orderId, int $orderTs): array
    {
        $prng = new Prng($this->seed, 'webmcp:order:' . $orderId);
        $firstAt = $orderTs - $prng->int(600, 3 * 86400);
        $lastAt = $prng->int($firstAt, $orderTs - 60);
        return [
            'order_id' => $orderId,
            'channel' => AttributeOrder::CHANNEL_WEBMCP,
            'first_source' => AttributeOrder::SOURCE_WEBMCP,
            'first_at' => gmdate('Y-m-d H:i:s', $firstAt),
            'last_source' => AttributeOrder::SOURCE_WEBMCP,
            'last_at' => gmdate('Y-m-d H:i:s', $lastAt),
            'landing_path' => null,
            'probability' => null,
            'created_at' => gmdate('Y-m-d H:i:s', $orderTs),
            'is_simulated' => 1,
        ];
    }
}
