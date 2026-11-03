<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Controller\Adminhtml\Alert;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Panth\AiVisibility\Api\AlertRepositoryInterface;
use Panth\AiVisibility\Controller\Adminhtml\Alert\Acknowledge;
use Panth\AiVisibility\Controller\Adminhtml\Alert\Feedback;
use Panth\AiVisibility\Test\Unit\Controller\Adminhtml\BackendContextTrait;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AlertActionsTest extends TestCase
{
    use BackendContextTrait;

    /** @var array<int, array> */
    private array $alerts = [];

    private array $acknowledged = [];

    private array $feedbacks = [];

    private ?\Throwable $failure = null;

    private array $warnings = [];

    private function repository(): AlertRepositoryInterface
    {
        $repository = $this->createStub(AlertRepositoryInterface::class);
        $repository->method('get')->willReturnCallback(fn (int $id): ?array => $this->alerts[$id] ?? null);
        $repository->method('acknowledge')->willReturnCallback(function (int $id): void {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->acknowledged[] = $id;
        });
        $repository->method('setFeedback')->willReturnCallback(function (int $id, int $value): void {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->feedbacks[] = [$id, $value];
        });
        return $repository;
    }

    private function logger(): LoggerInterface
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function ($message): void {
            $this->warnings[] = (string)$message;
        });
        return $logger;
    }

    private function acknowledge(array $params): void
    {
        $this->params = $params;
        (new Acknowledge($this->backendContext(), $this->repository(), $this->logger()))->execute();
    }

    private function feedback(array $params): void
    {
        $this->params = $params;
        (new Feedback($this->backendContext(), $this->repository(), $this->logger()))->execute();
    }

    public function testAclAndPostOnly(): void
    {
        foreach ([Acknowledge::class, Feedback::class] as $class) {
            $this->aclChecks = [];
            $controller = new $class($this->backendContext(), $this->repository(), $this->logger());
            $this->assertSame('Panth_AiVisibility::alerts', $class::ADMIN_RESOURCE);
            $this->assertInstanceOf(HttpPostActionInterface::class, $controller);
            $this->assertNotInstanceOf(HttpGetActionInterface::class, $controller);
            $this->assertAclResource($controller, 'Panth_AiVisibility::alerts');
        }
    }

    public function testAcknowledgesAnOpenAlertAndKeepsTheStore(): void
    {
        $this->alerts[5] = ['alert_id' => 5, 'status' => 'open'];
        $this->acknowledge(['alert_id' => '5', 'store' => '2']);

        $this->assertSame([5], $this->acknowledged);
        $this->assertStringContainsString('acknowledged', $this->messagesOfType('success')[0]);
        $this->assertSame('*/*/index', $this->redirectPath);
        $this->assertSame(['store' => 2], $this->redirectParams);
    }

    public function testAcknowledgeRefusesClosedOrUnknownAlerts(): void
    {
        $this->alerts[6] = ['alert_id' => 6, 'status' => 'resolved'];
        $this->acknowledge(['alert_id' => '6']);
        $this->acknowledge(['alert_id' => '404']);

        $this->assertSame([], $this->acknowledged);
        $this->assertSame(['This alert is no longer open.', 'This alert no longer exists.'], $this->messagesOfType('error'));
    }

    public function testInvalidFormKeyChangesNothing(): void
    {
        $this->alerts[5] = ['alert_id' => 5, 'status' => 'open'];
        $this->formKeyValid = false;
        $this->acknowledge(['alert_id' => '5']);
        $this->feedback(['alert_id' => '5', 'value' => '1']);

        $this->assertSame([], $this->acknowledged);
        $this->assertSame([], $this->feedbacks);
        $this->assertCount(2, $this->messagesOfType('error'));
    }

    /**
     * @dataProvider invalidIds
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidIds')]
    public function testInvalidIdsAreRejected($id): void
    {
        $this->alerts[5] = ['alert_id' => 5, 'status' => 'open'];
        $this->acknowledge(['alert_id' => $id, 'store' => '<script>']);
        $this->feedback(['alert_id' => $id, 'value' => '1']);

        $this->assertSame([], $this->acknowledged);
        $this->assertSame([], $this->feedbacks);
        $this->assertSame(['No alert was selected.', 'No alert was selected.'], $this->messagesOfType('error'));
        $this->assertSame([], $this->redirectParams, 'hostile store values are dropped');
    }

    public static function invalidIds(): array
    {
        return [
            'missing' => [null],
            'zero' => ['0'],
            'negative' => ['-5'],
            'float' => ['5.0'],
            'sql' => ['5 OR 1=1'],
            'array' => [['5']],
            'bool' => [true],
            'too long' => ['12345678901'],
        ];
    }

    public function testFeedbackValues(): void
    {
        $this->alerts[5] = ['alert_id' => 5, 'status' => 'resolved'];
        $this->feedback(['alert_id' => '5', 'value' => '1']);
        $this->feedback(['alert_id' => '5', 'value' => '-1']);

        $this->assertSame([[5, 1], [5, -1]], $this->feedbacks);
        $success = $this->messagesOfType('success');
        $this->assertStringContainsString('more sensitive', $success[0]);
        $this->assertStringContainsString('less sensitive', $success[1]);
    }

    /**
     * @dataProvider invalidValues
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidValues')]
    public function testInvalidFeedbackValuesAreRejected($value): void
    {
        $this->alerts[5] = ['alert_id' => 5, 'status' => 'open'];
        $this->feedback(['alert_id' => '5', 'value' => $value]);
        $this->assertSame([], $this->feedbacks);
        $this->assertSame(['Choose "Useful" or "Not useful".'], $this->messagesOfType('error'));
    }

    public static function invalidValues(): array
    {
        return [
            'missing' => [null],
            'zero' => ['0'],
            'two' => ['2'],
            'text' => ['useful'],
            'array' => [['1']],
            'bool' => [true],
        ];
    }

    public function testRepositoryErrors(): void
    {
        $this->alerts[5] = ['alert_id' => 5, 'status' => 'open'];
        $this->failure = new LocalizedException(__('Feedback value is not valid.'));
        $this->feedback(['alert_id' => '5', 'value' => '1']);
        $this->assertSame(['Feedback value is not valid.'], $this->messagesOfType('error'));
        $this->assertSame([], $this->warnings);

        $this->messages = [];
        $this->failure = new \RuntimeException('deadlock');
        $this->acknowledge(['alert_id' => '5']);
        $this->assertStringContainsString('could not be updated', $this->messagesOfType('error')[0]);
        $this->assertCount(1, $this->warnings);
        $this->assertStringContainsString('deadlock', $this->warnings[0]);
    }
}
