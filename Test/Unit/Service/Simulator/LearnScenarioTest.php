<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Simulator;

use Panth\AiVisibility\Service\Simulator\Scenario;
use Panth\AiVisibility\Service\Simulator\TrafficGenerator;
use PHPUnit\Framework\TestCase;

/**
 * Planted effects for the 1.2 learning models: hidden share, a stopping crawler, a readiness plant.
 */
class LearnScenarioTest extends TestCase
{
    private const LAST_DAY = '2026-03-30';

    /**
     * Live-answer bot => AI source it links to (BotCatalogue::LIVE_BOT_SOURCES)
     */
    private const LINKED = [
        'chatgpt_user' => 'chatgpt',
        'perplexity_user' => 'perplexity',
        'claude_user' => 'claude',
        'claude_web' => 'claude',
        'mistralai_user' => 'mistral',
        'meta_externalfetcher' => 'meta_ai',
    ];

    /**
     * @return array<string, string[]>
     */
    private static function paths(): array
    {
        $paths = ['product' => [], 'category' => [], 'cms' => ['/about-us', '/contact']];
        for ($i = 1; $i <= 40; $i++) {
            $paths['product'][] = '/product-' . $i . '.html';
        }
        for ($i = 1; $i <= 8; $i++) {
            $paths['category'][] = '/category-' . $i . '.html';
        }
        return $paths;
    }

    /**
     * @param Scenario $scenario
     * @param int $seed
     * @param array $treatment
     * @return TrafficGenerator
     */
    private function generator(Scenario $scenario, int $seed = 7, array $treatment = []): TrafficGenerator
    {
        return new TrafficGenerator(
            $scenario,
            $seed,
            1,
            self::paths(),
            TrafficGenerator::dayStart(self::LAST_DAY) + 86399,
            $treatment
        );
    }

    /**
     * Generate the last $days days up to LAST_DAY
     *
     * @param TrafficGenerator $generator
     * @param int $days
     * @return array<string, array>
     */
    private static function days(TrafficGenerator $generator, int $days): array
    {
        $out = [];
        $first = TrafficGenerator::dayStart(self::LAST_DAY) - ($days - 1) * 86400;
        for ($index = 0; $index < $days; $index++) {
            $day = gmdate('Y-m-d', $first + $index * 86400);
            $out[$day] = $generator->generateDay($day, $index, $days, 11, 12);
        }
        return $out;
    }

    /**
     * Visits of catalogue sources (not the planted discovery candidate)
     *
     * @param array $result
     * @return array
     */
    private static function sourceVisits(array $result): array
    {
        return array_values(array_filter(
            $result['visits'],
            static fn(array $v): bool => strncmp($v['source_code'], 'cand:', 5) !== 0
        ));
    }

    /**
     * @dataProvider targetProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('targetProvider')]
    public function testHiddenTargetIsTheShareOfAllAiVisitsRoundedHalfUpAndCapped(
        int $share,
        int $clicks,
        int $direct,
        int $expected
    ): void {
        $this->assertSame($expected, TrafficGenerator::hiddenTarget($share, $clicks, $direct));
    }

    /**
     * Hand-computed: share x (clicks + direct) / 100, half up, never more than the clicks
     *
     * @return array<string, int[]>
     */
    public static function targetProvider(): array
    {
        return [
            '30% of 61 = 18.3' => [30, 36, 25, 18],
            '30% of 15 = 4.5 rounds up' => [30, 10, 5, 5],
            '30% of 5 = 1.5 rounds up' => [30, 3, 2, 2],
            '25% of 6 = 1.5 rounds up' => [25, 4, 2, 2],
            '10% of 4 = 0.4 rounds down' => [10, 4, 0, 0],
            'zero share' => [0, 40, 20, 0],
            'capped at the clicks' => [100, 10, 5, 10],
            '80% of 30 = 24 capped at 20' => [80, 20, 10, 20],
            'no clicks' => [30, 0, 9, 0],
        ];
    }

    public function testHiddenShareIsExactPerDayAndOverall(): void
    {
        $days = self::days($this->generator(Scenario::standard()->withHiddenShare(30)), 30);
        $hidden = 0;
        $all = 0;
        foreach ($days as $day => $result) {
            $stats = $result['stats'];
            $confirmed = count(self::sourceVisits($result));
            $direct = $confirmed - ($stats['clicks'] - $stats['hidden']);
            $this->assertGreaterThan(0, $direct, $day);
            $this->assertSame(TrafficGenerator::hiddenTarget(30, $stats['clicks'], $direct), $stats['hidden'], $day);
            $hidden += $stats['hidden'];
            $all += $confirmed + $stats['hidden'];
        }
        $this->assertGreaterThan(400, $hidden);
        $share = $hidden / $all;
        $this->assertGreaterThan(0.295, $share);
        $this->assertLessThan(0.305, $share);
    }

    public function testHiddenShareZeroHidesNothing(): void
    {
        $plain = self::days($this->generator(Scenario::standard()->withHiddenShare(0)), 7);
        foreach ($plain as $day => $result) {
            $this->assertSame(0, $result['stats']['hidden'], $day);
            $this->assertSame(0, $result['stats']['hidden_sampled'], $day);
            $this->assertSame(
                $result['stats']['clicks'] + $result['stats']['candidate_visits'],
                count($result['visits']) - self::directVisits($result),
                $day
            );
        }
    }

    /**
     * Direct source visits of a day (visits that are neither a click nor a candidate visit)
     *
     * @param array $result
     * @return int
     */
    private static function directVisits(array $result): int
    {
        $stats = $result['stats'];
        return count($result['visits']) - ($stats['clicks'] - $stats['hidden']) - $stats['candidate_visits'];
    }

    public function testHiddenLandingsFollowALiveFetchOfTheLinkedBotOnTheSamePath(): void
    {
        $scenario = Scenario::standard()->withHiddenShare(30)->with(['landing_sample_permille' => 1000]);
        // No ordinary direct landings, so every landing is a hidden AI visit.
        $scenario = $scenario->with(['direct_landings_per_day' => 0]);
        $days = self::days($this->generator($scenario), 5);
        $checked = 0;
        foreach ($days as $day => $result) {
            $this->assertSame($result['stats']['hidden'], $result['stats']['hidden_sampled'], $day);
            $this->assertCount($result['stats']['hidden'], $result['landings'], $day);
            $live = [];
            foreach ($result['hits'] as $hit) {
                if (isset(self::LINKED[$hit['bot_code']]) && $hit['status'] === 200) {
                    $live[$hit['path']][] = strtotime($hit['created_at'] . ' UTC');
                }
            }
            foreach ($result['landings'] as $landing) {
                $this->assertNotSame('/', $landing['path']);
                $this->assertSame(1, $landing['is_simulated']);
                $at = strtotime($landing['created_at'] . ' UTC');
                $matched = false;
                foreach ($live[$landing['path']] ?? [] as $fetchedAt) {
                    $matched = $matched || ($at - $fetchedAt >= 4 && $at - $fetchedAt <= 900);
                }
                $this->assertTrue($matched, $day . ': no live fetch before the landing on ' . $landing['path']);
                $checked++;
            }
        }
        $this->assertGreaterThan(50, $checked);
    }

    public function testLandingSampleRateAppliesToHiddenAndOrdinaryLandings(): void
    {
        $none = self::days($this->generator(Scenario::standard()->withHiddenShare(30)->with([
            'landing_sample_permille' => 0,
        ])), 3);
        foreach ($none as $result) {
            $this->assertSame([], $result['landings']);
            $this->assertGreaterThan(0, $result['stats']['hidden']);
        }
        $quarter = self::days($this->generator(Scenario::standard()->withHiddenShare(30)), 30);
        $hidden = 0;
        $sampled = 0;
        foreach ($quarter as $result) {
            $hidden += $result['stats']['hidden'];
            $sampled += $result['stats']['hidden_sampled'];
        }
        $this->assertGreaterThan(0.20 * $hidden, $sampled);
        $this->assertLessThan(0.30 * $hidden, $sampled);
    }

    public function testHiddenShareDoesNotChangeCrawlerHitsOrDirectVisits(): void
    {
        $legacy = self::days($this->generator(Scenario::standard()), 3);
        $share = self::days($this->generator(Scenario::standard()->withHiddenShare(30)), 3);
        foreach ($legacy as $day => $result) {
            $this->assertSame($result['hits'], $share[$day]['hits'], $day);
            // Click counts may differ: the 1.0 click stream also draws the hidden / sample / utm decisions.
            $this->assertSame(self::directVisits($result), self::directVisits($share[$day]), $day);
        }
    }

    public function testBotStopPicksTheBusiestCrawlerAndRejectsLiveBots(): void
    {
        $this->assertSame('gptbot', Scenario::standard()->busiestCrawler());
        $this->assertSame(['bot' => 'gptbot', 'hour' => 14], Scenario::standard()->withBotStop()->stop());
        $this->assertSame(['bot' => 'ccbot', 'hour' => 14], Scenario::standard()->withBotStop('ccbot')->stop());
        $this->assertNull(Scenario::standard()->stop());
        foreach (['chatgpt_user', 'no_such_bot'] as $code) {
            try {
                Scenario::standard()->withBotStop($code);
                $this->fail('Expected an exception for ' . $code);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($code, $e->getMessage());
            }
        }
    }

    public function testBotStopsAtTwoPmOnTheLastDayOnly(): void
    {
        $plain = self::days($this->generator(Scenario::standard()), 3);
        $generator = $this->generator(Scenario::standard()->withBotStop());
        $this->assertSame(self::LAST_DAY . ' 14:00:00', gmdate('Y-m-d H:i:s', (int) $generator->stopAt()));
        $stopped = self::days($generator, 3);
        foreach ($plain as $day => $result) {
            $other = static fn(array $hits): array => array_values(
                array_filter($hits, static fn(array $h): bool => $h['bot_code'] !== 'gptbot')
            );
            // Every other bot, every visit and landing is unchanged.
            $this->assertSame($other($result['hits']), $other($stopped[$day]['hits']), $day);
            $this->assertSame($result['visits'], $stopped[$day]['visits'], $day);
            $this->assertSame($result['landings'], $stopped[$day]['landings'], $day);
            $gpt = static fn(array $hits): array => array_values(
                array_filter($hits, static fn(array $h): bool => $h['bot_code'] === 'gptbot')
            );
            if ($day !== self::LAST_DAY) {
                $this->assertSame($gpt($result['hits']), $gpt($stopped[$day]['hits']), $day);
                $this->assertSame(0, $stopped[$day]['stats']['stopped_hits']);
                continue;
            }
            $before = array_values(array_filter(
                $gpt($result['hits']),
                static fn(array $h): bool => $h['created_at'] < self::LAST_DAY . ' 14:00:00'
            ));
            $this->assertNotEmpty($before);
            $this->assertSame($before, $gpt($stopped[$day]['hits']));
            $removed = count($gpt($result['hits'])) - count($before);
            $this->assertGreaterThan(50, $removed);
            $this->assertSame($removed, $stopped[$day]['stats']['stopped_hits']);
            // The hour before the stop still has the usual volume (a 1-hour stopped window has a baseline).
            $hour13 = array_filter(
                $before,
                static fn(array $h): bool => substr($h['created_at'], 11, 2) === '13'
            );
            $this->assertGreaterThanOrEqual(3, count($hour13));
        }
    }

    public function testPlantRequiresAKnownName(): void
    {
        $this->assertSame(
            ['name' => 'sd-2x', 'factor' => 2, 'categories' => ['live', 'search']],
            Scenario::standard()->withPlant('sd-2x')->plant()
        );
        $this->assertSame(1, Scenario::standard()->withPlant('none')->plant()['factor']);
        $this->expectException(\InvalidArgumentException::class);
        Scenario::standard()->withPlant('sd-3x');
    }

    public function testSd2xDoublesLiveAndSearchFetchesOfBoostedProductsOnly(): void
    {
        $boost = ['/product-1.html', '/product-4.html', '/product-9.html', '/product-30.html'];
        $base = self::days($this->generator(Scenario::standard()->withPlant('none'), 7, ['boost_paths' => $boost]), 4);
        $plain = self::days($this->generator(Scenario::standard()), 4);
        $planted = self::days($this->generator(Scenario::standard()->withPlant('sd-2x'), 7, ['boost_paths' => $boost]), 4);
        $categories = [];
        foreach (Scenario::standard()->bots() as $code => $bot) {
            $categories[$code] = $bot['category'];
        }
        $boosted = array_flip($boost);
        $extraTotal = 0;
        foreach ($base as $day => $result) {
            // "none" changes nothing in the generator (the simulator shuffles popularity before it).
            $this->assertSame($plain[$day], $result, $day);
            $count = static function (array $hits): array {
                $out = [];
                foreach ($hits as $hit) {
                    $key = $hit['bot_code'] . '|' . $hit['path'];
                    $out[$key] = ($out[$key] ?? 0) + 1;
                }
                return $out;
            };
            $before = $count($result['hits']);
            $after = $count($planted[$day]['hits']);
            $extra = 0;
            foreach ($after + $before as $key => $unused) {
                [$bot, $path] = explode('|', $key, 2);
                $times = isset($boosted[$path]) && in_array($categories[$bot] ?? '', ['live', 'search'], true) ? 2 : 1;
                $this->assertSame(($before[$key] ?? 0) * $times, $after[$key] ?? 0, $day . ' ' . $key);
                $extra += ($after[$key] ?? 0) - ($before[$key] ?? 0);
            }
            $this->assertSame($extra, $planted[$day]['stats']['plant_extra_fetches'], $day);
            // Extra fetches are never followed by a click: visits and landings are unchanged.
            $this->assertSame($result['visits'], $planted[$day]['visits'], $day);
            $this->assertSame($result['landings'], $planted[$day]['landings'], $day);
            $extraTotal += $extra;
        }
        $this->assertGreaterThan(20, $extraTotal);
    }

    public function testShuffledPathsIsADeterministicPermutationPerSeed(): void
    {
        $paths = self::paths()['product'];
        $a = TrafficGenerator::shuffledPaths($paths, 7);
        $sorted = $a;
        sort($sorted);
        $expected = $paths;
        sort($expected);
        $this->assertSame($expected, $sorted);
        $this->assertSame($a, TrafficGenerator::shuffledPaths($paths, 7));
        $this->assertNotSame($a, TrafficGenerator::shuffledPaths($paths, 8));
        $this->assertNotSame($paths, $a);
        $this->assertSame([], TrafficGenerator::shuffledPaths([], 7));
        $this->assertSame(['/a'], TrafficGenerator::shuffledPaths(['/a'], 7));
        // Over seeds every path reaches the popular head about equally often.
        $head = [];
        for ($seed = 1; $seed <= 400; $seed++) {
            $first = TrafficGenerator::shuffledPaths(['/a', '/b', '/c', '/d'], $seed)[0];
            $head[$first] = ($head[$first] ?? 0) + 1;
        }
        $this->assertCount(4, $head);
        foreach ($head as $path => $times) {
            $this->assertGreaterThan(70, $times, $path);
            $this->assertLessThan(130, $times, $path);
        }
    }

    public function testNewPlantsAreDeterministic(): void
    {
        $scenario = Scenario::standard()->withHiddenShare(30)->withBotStop()->withPlant('sd-2x');
        $treatment = ['boost_paths' => ['/product-2.html', '/product-5.html']];
        $first = self::days($this->generator($scenario, 7, $treatment), 3);
        $second = self::days($this->generator($scenario, 7, $treatment), 3);
        $other = self::days($this->generator($scenario, 8, $treatment), 3);
        $this->assertSame($first, $second);
        $this->assertNotSame($first[self::LAST_DAY]['hits'], $other[self::LAST_DAY]['hits']);
        $this->assertSame('765c591144d7231da5e197c561e6fbd980a55c1f', sha1((string) json_encode($first)));
    }
}
