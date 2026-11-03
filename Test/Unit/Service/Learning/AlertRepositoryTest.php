<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Service\Learning\AlertRepository;
use PHPUnit\Framework\TestCase;

class AlertRepositoryTest extends TestCase
{
    /**
     * @var array|null Row returned by get()
     */
    private ?array $row = null;

    /**
     * @var string|null Stored sensitivity
     */
    private ?string $sensitivity = null;

    /**
     * @var callable|null Replaces $row for fetchRow()
     */
    private $rowCallback = null;

    /**
     * @var int forUpdate() calls
     */
    private int $forUpdate = 0;

    /**
     * @var array<int, array>
     */
    private array $writes = [];

    /**
     * @var array<int, array{0: string, 1: mixed}> where() calls of the select
     */
    private array $wheres = [];

    /**
     * @var array<string, string> fetchPairs() result
     */
    private array $pairs = [];

    protected function setUp(): void
    {
        $this->row = null;
        $this->sensitivity = null;
        $this->writes = [];
        $this->rowCallback = null;
        $this->forUpdate = 0;
    }

    /**
     * @dataProvider tuning
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('tuning')]
    public function testTuneSensitivity(float $current, int $feedback, ?int $previous, float $expected): void
    {
        $this->assertSame($expected, AlertRepository::tuneSensitivity($current, $feedback, $previous));
    }

    public static function tuning(): array
    {
        return [
            'not useful x 0.7' => [1.0, -1, null, 0.7],
            'not useful twice floors at 0.5' => [0.7, -1, null, 0.5],
            'stays at the floor' => [0.5, -1, null, 0.5],
            'useful x 1.25' => [1.0, 1, null, 1.25],
            'useful caps at 2.0' => [1.6, 1, null, 2.0],
            'cap' => [1.9, 1, null, 2.0],
            'changed answer: 0.7 / 0.7 x 1.25' => [0.7, 1, -1, 1.25],
            'changed answer: 1.25 / 1.25 x 0.7' => [1.25, -1, 1, 0.7],
            'changed answer at the cap without the earlier value: 2.0 / 1.25 x 0.7' => [2.0, -1, 1, 1.12],
            'rounded to the column' => [0.9, -1, null, 0.63],
        ];
    }

    public function testChangedAnswerStartsFromTheValueBeforeTheEarlierAnswer(): void
    {
        // 1.9 -> Useful (cut off at 2.0) -> changed to Not useful: 1.9 x 0.7 = 1.33, not 2.0 / 1.25 x 0.7 = 1.12
        $this->assertSame(1.33, AlertRepository::tuneSensitivity(2.0, -1, 1, 1.9));
        // 0.6 -> Not useful (cut off at 0.5) -> changed to Useful: 0.6 x 1.25 = 0.75
        $this->assertSame(0.75, AlertRepository::tuneSensitivity(0.5, 1, -1, 0.6));
    }

    public function testChangingAnAnswerThatHitTheCapUsesTheStoredValue(): void
    {
        $this->row = $this->alert('1');
        $this->row['details'] = '{"checked_at":"2026-11-02 09:00:00","sensitivity_before":1.9,'
            . '"sensitivity_after":2.0}';
        $this->sensitivity = '2.000';

        $this->repository()->setFeedback(5, -1);

        $this->assertSame(1.33, $this->writes[2][2]['sensitivity']);
        $details = json_decode($this->writes[1][2]['details'], true);
        $this->assertEquals(1.9, $details['sensitivity_before']);
        $this->assertEquals(1.33, $details['sensitivity_after']);
    }

    public function testChangedAnswerAfterOtherFeedbackDividesTheEarlierFactorOut(): void
    {
        $this->row = $this->alert('1');
        $this->row['details'] = '{"sensitivity_before":1.0,"sensitivity_after":1.25}';
        $this->sensitivity = '1.563';

        $this->repository()->setFeedback(5, -1);

        // another alert of the key was marked useful meanwhile (1.25 -> 1.563): 1.563 / 1.25 x 0.7
        $this->assertSame(0.875, $this->writes[2][2]['sensitivity']);
    }

    public function testFeedbackReadsTheAlertAgainUnderALock(): void
    {
        // The first read sees no answer; the locked read inside the transaction sees the answer a parallel
        // request just stored, so nothing is applied a second time.
        $reads = [$this->alert(null), $this->alert('1')];
        $this->rowCallback = function () use (&$reads) {
            return array_shift($reads) ?? false;
        };
        $this->sensitivity = '1.250';

        $this->repository()->setFeedback(5, 1);

        $this->assertSame(['begin', 'commit'], array_column($this->writes, 0));
        $this->assertSame(1, $this->forUpdate);
    }

    public function testInvalidFeedbackIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        $this->repository()->setFeedback(5, 0);
    }

    public function testFeedbackOnAMissingAlertIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        $this->repository()->setFeedback(5, 1);
    }

    public function testNotUsefulStoresFeedbackAndLowersTheSensitivity(): void
    {
        $this->row = $this->alert(null);
        $this->sensitivity = '0.800';

        $this->repository()->setFeedback(5, -1);

        $this->assertSame(['begin', 'update', 'insertOnDuplicate', 'commit'], array_column($this->writes, 0));
        $this->assertSame(-1, $this->writes[1][2]['feedback']);
        $this->assertSame('2026-11-02 10:00:00', $this->writes[1][2]['feedback_at']);
        $this->assertSame(
            ['checked_at' => '2026-11-02 09:00:00', 'sensitivity_before' => 0.8, 'sensitivity_after' => 0.56],
            json_decode($this->writes[1][2]['details'], true)
        );
        $this->assertSame(['alert_id = ?' => 5], $this->writes[1][3]);
        $tuning = $this->writes[2][2];
        $this->assertSame('panth_aiv_series_tuning', $this->writes[2][1]);
        $this->assertSame(0.56, $tuning['sensitivity']);
        $this->assertSame('bot:gptbot', $tuning['series']);
        $this->assertSame('stopped', $tuning['alert_type']);
        $this->assertSame(0, $tuning['is_simulated']);
        $this->assertSame(['sensitivity', 'updated_at'], $this->writes[2][3]);
    }

    public function testRepeatingTheSameAnswerChangesNothing(): void
    {
        $this->row = $this->alert('1');
        $this->repository()->setFeedback(5, 1);
        $this->assertSame([], $this->writes);
    }

    public function testAcknowledge(): void
    {
        $this->row = $this->alert(null);
        $this->repository()->acknowledge(5);
        $this->assertSame(['status' => 'acknowledged'], $this->writes[0][2]);
        $this->assertSame(['alert_id = ?' => 5, 'status = ?' => 'open', 'is_simulated = ?' => 0], $this->writes[0][3]);

        $this->row = null;
        $this->expectException(LocalizedException::class);
        $this->repository()->acknowledge(6);
    }

    /**
     * Regression (deep test F5-6): counts can follow a store filter; real alerts only, every status present.
     */
    public function testCountsPerStoreView(): void
    {
        $this->pairs = ['open' => '2', 'resolved' => '7', 'bogus' => '4'];
        $counts = $this->repository()->counts(3);
        $this->assertSame(['open' => 2, 'acknowledged' => 0, 'resolved' => 7], $counts);
        $this->assertSame([['is_simulated = ?', 0], ['store_id = ?', 3]], $this->wheres);

        $this->wheres = [];
        $this->repository()->counts();
        $this->assertSame([['is_simulated = ?', 0]], $this->wheres, 'all store views');
    }

    public function testRowsAreTyped(): void
    {
        $this->row = $this->alert('-1');
        $row = $this->repository()->get(5);
        $this->assertSame(5, $row['alert_id']);
        $this->assertSame(212.5, $row['expected']);
        $this->assertSame(-1, $row['feedback']);
        $this->assertSame(['checked_at' => '2026-11-02 09:00:00'], $row['details']);
        $this->assertSame(1.0, $this->repository()->sensitivity(1, 'bot:x', 'stopped', false), 'untuned');
    }

    /**
     * Alert row as the database returns it
     *
     * @param string|null $feedback
     * @return array
     */
    private function alert(?string $feedback): array
    {
        return [
            'alert_id' => '5', 'store_id' => '1', 'series' => 'bot:gptbot', 'alert_type' => 'stopped',
            'status' => 'open', 'observed' => '0.0000', 'expected' => '212.5000', 'expected_low' => null,
            'expected_high' => null, 'p_value' => '0.0000000001', 'window_hours' => '1',
            'first_at' => '2026-11-02 09:00:00', 'last_at' => '2026-11-02 09:00:00', 'occurrences' => '1',
            'normal_streak' => '0', 'feedback' => $feedback, 'details' => '{"checked_at":"2026-11-02 09:00:00"}',
            'is_simulated' => '0',
        ];
    }

    /**
     * Repository over the recording adapter
     *
     * @return AlertRepository
     */
    private function repository(): AlertRepository
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'order', 'limit', 'group'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $select->method('where')->willReturnCallback(function ($cond, $value = null) use ($select) {
            $this->wheres[] = [$cond, $value];
            return $select;
        });
        $select->method('forUpdate')->willReturnCallback(function () use ($select) {
            $this->forUpdate++;
            return $select;
        });
        $adapter = $this->createStub(AdapterInterface::class);
        $adapter->method('select')->willReturn($select);
        $adapter->method('fetchRow')->willReturnCallback(
            fn () => $this->rowCallback !== null ? ($this->rowCallback)() : ($this->row ?? false)
        );
        $adapter->method('fetchOne')->willReturnCallback(fn () => $this->sensitivity ?? false);
        $adapter->method('fetchPairs')->willReturnCallback(fn () => $this->pairs);
        foreach (['beginTransaction' => 'begin', 'commit' => 'commit', 'rollBack' => 'rollBack'] as $method => $name) {
            $adapter->method($method)->willReturnCallback(function () use ($name, $adapter) {
                $this->writes[] = [$name];
                return $adapter;
            });
        }
        $adapter->method('update')->willReturnCallback(function ($table, $bind, $where): int {
            $this->writes[] = ['update', $table, $bind, $where];
            return 1;
        });
        $adapter->method('insertOnDuplicate')->willReturnCallback(function ($table, $data, $fields): int {
            $this->writes[] = ['insertOnDuplicate', $table, $data, $fields];
            return 1;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnArgument(0);
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtDate')->willReturn('2026-11-02 10:00:00');
        return new AlertRepository($resource, new Json(), $dateTime);
    }
}
