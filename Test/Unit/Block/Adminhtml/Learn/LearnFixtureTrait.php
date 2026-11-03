<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Block\Adminhtml\Learn;

use Panth\AiVisibility\Api\AlertRepositoryInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Api\SourceClassifierInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Report\BotDirectory;
use Panth\AiVisibility\Test\Unit\Block\Adminhtml\RecommendationFixtureTrait;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;

/**
 * Stubs for the 1.2 Learn blocks: in-memory model store and alert repository, switchable config,
 * a real presenter over stubbed bot / source names. Block context and template rendering come from
 * RecommendationFixtureTrait (store views 1 "Main View" and 2 "Second <b>View</b>").
 */
trait LearnFixtureTrait
{
    use RecommendationFixtureTrait;

    /** @var array<string, array|null> "code:store" => current() row */
    private array $currentModels = [];

    /** @var array<string, array[]> "code:store" => list() rows */
    private array $modelHistory = [];

    private bool $modelStoreFails = false;

    /** @var array<string, bool> Config switches */
    private array $switches = [
        'learningEnabled' => true,
        'alertsEnabled' => true,
        'hiddenEnabled' => true,
        'readinessEnabled' => true,
        'rankingLearnFromVerdicts' => true,
    ];

    /** @var array[] */
    private array $alertRows = [];

    /** @var array<string, int> */
    private array $alertCounts = ['open' => 0, 'acknowledged' => 0, 'resolved' => 0];

    /** @var array<int, ?int> listOpen() store arguments */
    private array $listOpenStores = [];

    /** @var array<int, ?int> counts() store arguments */
    private array $countStores = [];

    private function learnPresenter(): LearnPresenter
    {
        $bots = $this->createStub(BotDirectory::class);
        $bots->method('describe')->willReturnCallback(static fn (string $code): array => [
            'name' => $code === 'gptbot' ? 'GPTBot' : $code,
            'company' => 'Co',
            'category' => 'training',
        ]);
        $sources = $this->createStub(SourceClassifierInterface::class);
        $sources->method('nameFor')->willReturnCallback(
            static fn (string $code): string => ['chatgpt' => 'ChatGPT', 'perplexity' => 'Perplexity'][$code] ?? ''
        );
        return new LearnPresenter($bots, $sources);
    }

    private function modelStore(): ModelStoreInterface
    {
        $store = $this->createStub(ModelStoreInterface::class);
        $store->method('current')->willReturnCallback(function (string $code, int $storeId): ?array {
            if ($this->modelStoreFails) {
                throw new \RuntimeException('db down');
            }
            return $this->currentModels[$code . ':' . $storeId] ?? null;
        });
        $store->method('list')->willReturnCallback(
            fn ($code, $storeId): array => $this->modelHistory[$code . ':' . $storeId] ?? []
        );
        return $store;
    }

    private function learnConfig(): Config
    {
        $config = $this->createStub(Config::class);
        foreach (array_keys($this->switches) as $method) {
            $config->method($method)->willReturnCallback(fn (): bool => $this->switches[$method]);
        }
        return $config;
    }

    private function alertRepository(): AlertRepositoryInterface
    {
        $repository = $this->createStub(AlertRepositoryInterface::class);
        $repository->method('listOpen')->willReturnCallback(function (?int $storeId, int $limit): array {
            $this->listOpenStores[] = $storeId;
            $rows = array_values(array_filter(
                $this->alertRows,
                static fn (array $r): bool => in_array($r['status'], ['open', 'acknowledged'], true)
                    && ($storeId === null || (int)$r['store_id'] === $storeId)
            ));
            return array_slice($rows, 0, $limit);
        });
        $repository->method('listRecent')->willReturnCallback(
            fn (int $limit): array => array_slice($this->alertRows, 0, $limit)
        );
        $repository->method('counts')->willReturnCallback(function (?int $storeId = null): array {
            $this->countStores[] = $storeId;
            return $this->alertCounts;
        });
        return $repository;
    }

    private static function alert(int $id, array $overrides = []): array
    {
        return array_merge([
            'alert_id' => $id,
            'store_id' => 1,
            'series' => 'bot:gptbot',
            'alert_type' => 'stopped',
            'status' => 'open',
            'observed' => '0.0000',
            'expected' => '42.5000',
            'expected_low' => '30.0000',
            'expected_high' => '55.0000',
            'p_value' => '0.0000001000',
            'window_hours' => 1,
            'first_at' => '2026-11-01 14:00:00',
            'last_at' => '2026-11-01 16:00:00',
            'occurrences' => 3,
            'normal_streak' => 0,
            'resolved_at' => null,
            'feedback' => null,
            'details' => '{}',
            'is_simulated' => 0,
        ], $overrides);
    }

    private static function modelRow(string $code, int $version, string $status, array $overrides = []): array
    {
        return array_merge([
            'model_id' => $version,
            'model_code' => $code,
            'store_id' => 1,
            'version' => $version,
            'status' => $status,
            'metrics' => [],
            'data_points' => 1234,
            'needed' => 0,
            'trained_at' => '2026-11-01 04:50:00',
            'activated_at' => $status === 'active' ? '2026-11-01 04:50:00' : null,
            'is_simulated' => 0,
        ], $overrides);
    }
}
