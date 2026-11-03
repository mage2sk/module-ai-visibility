<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Agent;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Panth\AiVisibility\Service\Agent\AgentWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AgentWriterTest extends TestCase
{
    /**
     * @var array<int, array{0: string, 1: array}>
     */
    private array $queries = [];

    /**
     * @var array<int, string>
     */
    private array $warnings = [];

    private function writer(?\Throwable $failure = null): AgentWriter
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('quoteIdentifier')->willReturnCallback(static fn ($name): string => '`' . $name . '`');
        $connection->method('query')->willReturnCallback(function (string $sql, array $bind) use ($failure) {
            if ($failure !== null) {
                throw $failure;
            }
            $this->queries[] = [$sql, $bind];
            return $this->createStub(\Zend_Db_Statement_Interface::class);
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name): string => 'pfx_' . $name);
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message) {
            $this->warnings[] = $message;
        });
        return new AgentWriter($resource, $logger);
    }

    /**
     * @return array<string, array{0: bool, 1: bool, 2: int, 3: int}>
     */
    public static function outcomes(): array
    {
        return [
            'ok, new session' => [true, true, 0, 1],
            'ok, same session' => [true, false, 0, 0],
            'error, new session' => [false, true, 1, 1],
            'error, same session' => [false, false, 1, 0],
        ];
    }

    /**
     * @dataProvider outcomes
     * @param bool $ok
     * @param bool $newSession
     * @param int $errors
     * @param int $sessions
     */
    #[DataProvider('outcomes')]
    public function testOneUpsertWithBoundValues(bool $ok, bool $newSession, int $errors, int $sessions): void
    {
        $before = gmdate('Y-m-d');
        $this->writer()->record(1, 'get_cart', $ok, $newSession);
        $after = gmdate('Y-m-d');

        $this->assertCount(1, $this->queries);
        [$sql, $bind] = $this->queries[0];
        $this->assertSame(
            'INSERT INTO `pfx_panth_aiv_agent_daily` (day, store_id, tool, calls, errors, sessions, is_simulated)'
            . ' VALUES (?, ?, ?, 1, ?, ?, 0) ON DUPLICATE KEY UPDATE calls = calls + 1,'
            . ' errors = errors + VALUES(errors), sessions = sessions + VALUES(sessions)',
            $sql
        );
        $this->assertContains($bind[0], [$before, $after], 'UTC day');
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $bind[0]);
        $this->assertSame([1, 'get_cart', $errors, $sessions], array_slice($bind, 1));
        $this->assertCount(substr_count($sql, '?'), $bind, 'one bound value per placeholder');
    }

    public function testUnknownToolIsNeverWritten(): void
    {
        $writer = $this->writer();
        foreach (['', 'GET_CART', 'get_cart; DROP TABLE x', str_repeat('a', 40), 'checkout'] as $tool) {
            $writer->record(1, $tool, true, true);
        }
        $this->assertSame([], $this->queries);
    }

    public function testFailureIsLoggedNeverThrown(): void
    {
        $this->writer(new \RuntimeException('table missing'))->record(1, 'search_products', true, true);
        $this->assertCount(1, $this->warnings);
        $this->assertStringContainsString('table missing', $this->warnings[0]);
    }
}
