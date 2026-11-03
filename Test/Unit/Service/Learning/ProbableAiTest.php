<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Model\Catalogue\BotCatalogue;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Learning\ProbableAi;
use Panth\AiVisibility\Test\Unit\Service\Simulator\FakeSelect;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ProbableAiTest extends TestCase
{
    /**
     * @var array<string, string>
     */
    private array $cache = [];

    /**
     * @var array<int, string[]>
     */
    private array $cleanedTags = [];

    /**
     * @var FakeSelect[]
     */
    private array $selects = [];

    private int $modelReads = 0;

    /**
     * @var array<int, string>
     */
    private array $warnings = [];

    private function probable(
        ?array $activeRow,
        $found = '42',
        bool $enabled = true,
        int $threshold = 80
    ): ProbableAi {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function () {
            return $this->selects[] = new FakeSelect();
        });
        $connection->method('fetchOne')->willReturnCallback(function () use ($found) {
            if ($found instanceof \Throwable) {
                throw $found;
            }
            return $found;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name) => 'pfx_' . $name);

        $models = $this->createStub(ModelStoreInterface::class);
        $models->method('active')->willReturnCallback(function (string $code, int $storeId) use ($activeRow) {
            $this->modelReads++;
            $this->assertSame('hidden', $code);
            return $storeId === 2 ? $activeRow : null;
        });

        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn (string $id) => $this->cache[$id] ?? false);
        $cache->method('save')->willReturnCallback(function ($data, $id, $tags = [], $lifetime = null) {
            $this->assertSame(['PANTH_AIV_HIDDEN'], $tags);
            $this->assertSame(3600, $lifetime);
            $this->cache[$id] = $data;
            return true;
        });
        $cache->method('remove')->willReturnCallback(function (string $id) {
            unset($this->cache[$id]);
            return true;
        });
        $cache->method('clean')->willReturnCallback(function ($tags = []) {
            // Every entry here carries the one tag; cleaning it empties the fake cache
            $this->cleanedTags[] = $tags;
            $this->cache = [];
            return true;
        });

        $config = $this->createStub(Config::class);
        $config->method('hiddenEnabled')->willReturn($enabled);
        $config->method('hiddenProbableThreshold')->willReturn($threshold);

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message) {
            $this->warnings[] = $message;
        });
        return new ProbableAi($resource, $models, $cache, $config, $logger);
    }

    private function row(float $precision = 0.85, int $window = 600, ?float $low = null, int $observed = 120): array
    {
        return ['version' => 3, 'status' => 'active', 'params' => [
            'window' => $window,
            'precision' => $precision,
            'precision_low' => $low ?? $precision,
            'observed' => $observed,
            'excluded' => [sha1('/always-fetched.html')],
        ]];
    }

    private function landingAt(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-02 10:00:00', new \DateTimeZone('UTC'));
    }

    public function testLandingAfterALiveFetchGetsTheWindowPrecisionWithOneBoundQuery(): void
    {
        $probable = $this->probable($this->row());
        // The browser sends the percent-encoded path; hits store the decoded form.
        $this->assertSame(0.85, $probable->probabilityForLanding(2, '/caf%C3%A9.html', $this->landingAt()));

        $this->assertCount(1, $this->selects);
        $select = $this->selects[0];
        $this->assertSame('pfx_panth_aiv_hit', $select->table());
        $this->assertSame(sha1('/café.html'), $select->whereValue('path_hash = ?'));
        $this->assertSame('2026-11-02 09:50:00', $select->whereValue('created_at >= ?'));
        $this->assertSame('2026-11-02 10:00:00', $select->whereValue('created_at <= ?'));
        $this->assertSame(array_keys(BotCatalogue::LIVE_BOT_SOURCES), $select->whereValue('bot_code IN (?)'));
        $this->assertSame(2, $select->whereValue('store_id = ?'));
        $this->assertSame(0, $select->whereValue('is_simulated = ?'), 'real fetches only');
        $this->assertContains(['limit', [1]], $select->calls);
    }

    public function testNoFetchInTheWindowGivesNull(): void
    {
        $this->assertNull($this->probable($this->row(), false)->probabilityForLanding(2, '/p.html', $this->landingAt()));
    }

    public function testLeftOutPathIsNeverTaggedAndNotQueried(): void
    {
        $this->assertNull($this->probable($this->row())->probabilityForLanding(2, '/always-fetched.html', $this->landingAt()));
        $this->assertSame([], $this->selects);
    }

    public function testNoActiveModelOrFeatureOffGivesNullWithoutQuery(): void
    {
        $this->assertNull($this->probable(null)->probabilityForLanding(2, '/p.html', $this->landingAt()));
        $this->assertNull($this->probable($this->row(), '1', false)->probabilityForLanding(2, '/p.html', $this->landingAt()));
        $this->assertNull($this->probable($this->row())->probabilityForLanding(5, '/p.html', $this->landingAt()), 'other store');
        $this->assertSame([], $this->selects);
    }

    public function testParametersComeFromTheCacheAfterTheFirstLoad(): void
    {
        $this->probable($this->row())->probabilityForLanding(2, '/p.html', $this->landingAt());
        $this->assertSame(1, $this->modelReads);
        $this->assertSame(
            ['a' => 1, 'w' => 600, 'p' => 0.85, 'pl' => 0.85, 'n' => 120, 'x' => [sha1('/always-fetched.html') => true]],
            json_decode($this->cache['panth_aiv_hidden_model_2'], true)
        );

        // A new request (new instance) reads the cache, not the model table.
        $second = $this->probable(null);
        $this->assertSame(0.85, $second->probabilityForLanding(2, '/p.html', $this->landingAt()));
        $this->assertNull($second->probabilityForLanding(2, '/always-fetched.html', $this->landingAt()));
        $this->assertSame(1, $this->modelReads);

        // "No active model" is cached too.
        $this->probable(null)->probabilityForLanding(7, '/p.html', $this->landingAt());
        $this->assertSame('{"a":0}', $this->cache['panth_aiv_hidden_model_7']);

        $second->forget(2);
        $this->assertArrayNotHasKey('panth_aiv_hidden_model_2', $this->cache);
        $this->assertSame([['PANTH_AIV_HIDDEN']], $this->cleanedTags, 'the cache tag is cleaned too');
        $this->assertArrayNotHasKey('panth_aiv_hidden_model_7', $this->cache);
        $this->assertNull($second->probabilityForLanding(2, '/p.html', $this->landingAt()), 'reloaded: now no model');
    }

    public function testCanTagNeedsPrecisionAtTheThreshold(): void
    {
        $this->assertTrue($this->probable($this->row(0.8))->canTag(2));
        $this->assertFalse($this->probable($this->row(0.7999), '1', true, 80)->canTag(5));
        $this->cache = [];
        $this->assertFalse($this->probable($this->row(0.7999))->canTag(2));
        $this->cache = [];
        $this->assertFalse($this->probable($this->row(0.95), '1', false)->canTag(2));
        $this->assertFalse($this->probable(null)->canTag(3));
    }

    public function testDatabaseErrorGivesNullAndIsLogged(): void
    {
        $probable = $this->probable($this->row(), new \RuntimeException('gone away'));
        $this->assertNull($probable->probabilityForLanding(2, '/p.html', $this->landingAt()));
        $this->assertCount(1, $this->warnings);
        $this->assertStringContainsString('gone away', $this->warnings[0]);
    }

    public function testFromModelRejectsUnusableParameters(): void
    {
        $this->assertNull(ProbableAi::fromModel(null));
        $this->assertNull(ProbableAi::fromModel(['params' => []]));
        $this->assertNull(ProbableAi::fromModel($this->row(0.0)));
        $this->assertNull(ProbableAi::fromModel($this->row(0.9, 29)));
        $this->assertNull(ProbableAi::fromModel($this->row(0.9, 1801)));
        $this->assertSame(
            ['w' => 30, 'p' => 1.0, 'pl' => 1.0, 'n' => 120, 'x' => [sha1('/always-fetched.html') => true]],
            ProbableAi::fromModel($this->row(1.2, 30))
        );
        // A model trained before the lower end was stored cannot tag
        $old = $this->row();
        unset($old['params']['precision_low'], $old['params']['observed']);
        $this->assertSame([0.0, 0], [ProbableAi::fromModel($old)['pl'], ProbableAi::fromModel($old)['n']]);
    }

    /**
     * Regression (re-verifier H-N1): a small store without hidden traffic reached a point precision of 80% in
     * 3 of 100 runs. Tagging now needs the LOWER end of the precision range at the threshold and at least
     * MIN_WINDOW_LANDINGS in-window landings; otherwise no landing gets a probability and nothing is queried.
     */
    public function testTaggingNeedsTheLowerEndAndEnoughWindowLandings(): void
    {
        $lucky = $this->probable($this->row(0.82, 600, 0.31, 12));
        $this->assertFalse($lucky->canTag(2));
        $this->assertNull($lucky->probabilityForLanding(2, '/p.html', $this->landingAt()));
        $this->assertSame([], $this->selects);

        $this->cache = [];
        $this->assertFalse($this->probable($this->row(0.9, 600, 0.79, 500))->canTag(2), 'lower end below 80%');
        $this->cache = [];
        $this->assertFalse($this->probable($this->row(0.9, 600, 0.85, 29))->canTag(2), '29 landings are too few');
        $this->cache = [];
        $sure = $this->probable($this->row(0.9, 600, 0.8, 30));
        $this->assertTrue($sure->canTag(2));
        $this->assertSame(0.9, $sure->probabilityForLanding(2, '/p.html', $this->landingAt()), 'the point precision is the probability');
        $this->cache = [];
        $this->assertTrue($this->probable($this->row(0.7, 600, 0.55, 40), '1', true, 50)->canTag(2), 'a lower threshold');
    }
}
