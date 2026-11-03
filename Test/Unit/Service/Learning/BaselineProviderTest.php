<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Service\Learning\BaselineProvider;
use PHPUnit\Framework\TestCase;

/**
 * The provider hands out the levels of the active version only, so a Rollback uses the earlier levels.
 */
class BaselineProviderTest extends TestCase
{
    /**
     * Stored level rows
     *
     * @var array<int, array>
     */
    private array $rows = [];

    private ?array $active = null;

    /**
     * where() conditions per select object
     *
     * @var array<int, array>
     */
    private array $conditions = [];

    protected function setUp(): void
    {
        $this->rows = [];
        $this->active = null;
        // Two versions kept: v4 (newer, rolled away from) and v3 (re-activated by a Rollback).
        foreach ([3 => 10.0, 4 => 99.0] as $version => $median) {
            $this->rows[] = ['store_id' => 1, 'series' => 'bot:a', 'weekday' => 1, 'hour' => 9, 'median' => $median,
                'spread' => 2.0, 'samples' => 8, 'model_version' => $version, 'is_simulated' => 0];
        }
    }

    public function testRolledBackVersionReadsItsOwnLevels(): void
    {
        $this->active = ['version' => 3];
        $provider = $this->provider();
        $this->assertTrue($provider->isActive(1, false));
        $this->assertSame(3, $provider->activeVersion(1, false));
        $this->assertSame(
            ['median' => 10.0, 'spread' => 2.0, 'samples' => 8],
            $provider->expected(1, 'bot:a', '2026-11-02 09:00:00')
        );
        $levels = $provider->levelsFor(1, [(int)strtotime('2026-11-02 09:00:00 UTC')], false);
        $this->assertSame(10.0, $levels['bot:a']['2026-11-02 09:00:00']['median']);
    }

    public function testNewestVersionWhenItIsActive(): void
    {
        $this->active = ['version' => 4];
        $this->assertSame(99.0, $this->provider()->expected(1, 'bot:a', '2026-11-02 09:00:00')['median']);
    }

    public function testVersionWithoutStoredLevelsIsNotActive(): void
    {
        $this->active = ['version' => 1];
        $provider = $this->provider();
        $this->assertFalse($provider->isActive(1, false));
        $this->assertNull($provider->expected(1, 'bot:a', '2026-11-02 09:00:00'));
        $this->assertSame([], $provider->levelsFor(1, [(int)strtotime('2026-11-02 09:00:00 UTC')], false));
    }

    public function testResetOrLearningGivesNoLevels(): void
    {
        $provider = $this->provider();
        $this->assertFalse($provider->isActive(1, false));
        $this->assertNull($provider->expected(1, 'bot:a', '2026-11-02 09:00:00'));
        $this->assertSame([], $provider->profiles(1, false));
    }

    public function testProfilesOfTheActiveVersion(): void
    {
        $this->active = ['version' => 3, 'params' => ['profiles' => [
            'bot:a' => ['trend' => 1.2, 'disp' => ['1' => 0.1, '24' => 0.05]],
            'bot:broken' => 'x',
        ]]];
        $this->assertSame(
            ['bot:a' => ['trend' => 1.2, 'disp' => [1 => 0.1, 24 => 0.05]]],
            $this->provider()->profiles(1, false)
        );
        $this->active = ['version' => 3, 'params' => ['weeks' => 8]];
        $this->assertSame([], $this->provider()->profiles(1, false), 'a version learned before profiles');
    }

    /**
     * Provider over an adapter that filters the stored rows by the where() conditions it receives
     *
     * @return BaselineProvider
     */
    private function provider(): BaselineProvider
    {
        $adapter = $this->createStub(AdapterInterface::class);
        $adapter->method('select')->willReturnCallback(function () {
            $select = $this->createStub(Select::class);
            $this->conditions[spl_object_id($select)] = [];
            foreach (['from', 'limit'] as $method) {
                $select->method($method)->willReturn($select);
            }
            $select->method('where')->willReturnCallback(function ($condition, $value) use ($select) {
                $this->conditions[spl_object_id($select)][] = [$condition, $value];
                return $select;
            });
            return $select;
        });
        $filter = function ($select): array {
            $out = [];
            foreach ($this->rows as $row) {
                foreach ($this->conditions[spl_object_id($select)] as [$condition, $value]) {
                    $column = trim(explode(' ', $condition)[0]);
                    $ok = str_contains($condition, ' IN ')
                        ? in_array($row[$column], (array)$value, false)
                        : (string)$row[$column] === (string)$value;
                    if (!$ok) {
                        continue 2;
                    }
                }
                $out[] = $row;
            }
            return $out;
        };
        $adapter->method('fetchOne')->willReturnCallback(function ($select) use ($filter) {
            $rows = $filter($select);
            return $rows === [] ? false : (string)$rows[0]['samples'];
        });
        $adapter->method('fetchRow')->willReturnCallback(function ($select) use ($filter) {
            $rows = $filter($select);
            return $rows === [] ? false : $rows[0];
        });
        $adapter->method('query')->willReturnCallback(function ($select) use ($filter) {
            $rows = $filter($select);
            $statement = $this->createStub(\Zend_Db_Statement_Interface::class);
            $statement->method('fetch')->willReturnCallback(function () use (&$rows) {
                return array_shift($rows) ?? false;
            });
            return $statement;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnArgument(0);
        $models = $this->createStub(ModelStoreInterface::class);
        $models->method('active')->willReturnCallback(fn () => $this->active);
        return new BaselineProvider($resource, $models);
    }
}
