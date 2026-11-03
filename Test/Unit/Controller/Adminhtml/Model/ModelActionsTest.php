<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Controller\Adminhtml\Model;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\DataObject;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Api\SourceClassifierInterface;
use Panth\AiVisibility\Controller\Adminhtml\Model\Reset;
use Panth\AiVisibility\Controller\Adminhtml\Model\Rollback;
use Panth\AiVisibility\Service\Learning\ModelChangeEffects;
use Panth\AiVisibility\Service\Report\BotDirectory;
use Panth\AiVisibility\Test\Unit\Controller\Adminhtml\BackendContextTrait;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ModelActionsTest extends TestCase
{
    use BackendContextTrait;

    /** @var array<int, array{0: string, 1: string, 2: int, 3: bool}> [action, code, store, simulated] */
    private array $calls = [];

    private bool $rollbackPossible = true;

    private string $currentStatus = 'active';

    /** @var array<int, array{0: string, 1: int}> */
    private array $effects = [];

    private ?\Throwable $failure = null;

    private array $warnings = [];

    private function modelStore(): ModelStoreInterface
    {
        $store = $this->createStub(ModelStoreInterface::class);
        $store->method('reset')->willReturnCallback(function (string $code, int $storeId, bool $sim = false): int {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->calls[] = ['reset', $code, $storeId, $sim];
            return 3;
        });
        $store->method('rollback')->willReturnCallback(function (string $code, int $storeId, bool $sim = false): bool {
            $this->calls[] = ['rollback', $code, $storeId, $sim];
            return $this->rollbackPossible;
        });
        $store->method('active')->willReturn(['version' => 6]);
        $store->method('current')->willReturnCallback(fn (): array => ['version' => 6, 'status' => $this->currentStatus]);
        return $store;
    }

    private function storeManager(): StoreManagerInterface
    {
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getStores')->willReturn([new DataObject(['id' => 1]), new DataObject(['id' => 2])]);
        return $manager;
    }

    private function presenter(): LearnPresenter
    {
        return new LearnPresenter($this->createStub(BotDirectory::class), $this->createStub(SourceClassifierInterface::class));
    }

    private function logger(): LoggerInterface
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function ($message): void {
            $this->warnings[] = (string)$message;
        });
        return $logger;
    }

    private function make(string $class): object
    {
        $effects = $this->createStub(ModelChangeEffects::class);
        $effects->method('apply')->willReturnCallback(function (string $code, int $storeId): string {
            $this->effects[] = [$code, $storeId];
            return $code === 'readiness' ? 'Readiness scores of 12 products were recalculated.' : '';
        });
        return new $class(
            $this->backendContext(),
            $this->modelStore(),
            $this->storeManager(),
            $this->presenter(),
            $this->logger(),
            $effects
        );
    }

    private function post(string $class, array $params): void
    {
        $this->params = $params;
        $this->make($class)->execute();
    }

    public function testAclAndPostOnly(): void
    {
        foreach ([Reset::class, Rollback::class] as $class) {
            $this->aclChecks = [];
            $controller = $this->make($class);
            $this->assertSame('Panth_AiVisibility::learning', $class::ADMIN_RESOURCE);
            $this->assertInstanceOf(HttpPostActionInterface::class, $controller);
            $this->assertNotInstanceOf(HttpGetActionInterface::class, $controller);
            $this->assertAclResource($controller, 'Panth_AiVisibility::learning');
        }
    }

    public function testResetRealModelAndReturnToTheDashboardFilter(): void
    {
        $this->post(Reset::class, ['model' => 'readiness', 'store' => '2', 'filter_store' => '0']);

        $this->assertSame([['reset', 'readiness', 2, false]], $this->calls);
        $this->assertSame(
            [
                'AI readiness was reset. Built-in defaults apply for 7 days; after that it learns again.',
                'Readiness scores of 12 products were recalculated.',
            ],
            $this->messagesOfType('success')
        );
        $this->assertSame([['readiness', 2]], $this->effects, 'scores follow the reset at once');
        $this->assertSame('panth_aivisibility/dashboard/index', $this->redirectPath);
        $this->assertSame([], $this->redirectParams);
    }

    public function testRollbackReportsTheRestoredVersion(): void
    {
        $this->post(Rollback::class, ['model' => 'hidden', 'store' => '1', 'filter_store' => '1']);

        $this->assertSame([['rollback', 'hidden', 1, false]], $this->calls);
        $this->assertSame(['Hidden AI traffic was rolled back to version 6.'], $this->messagesOfType('success'));
        $this->assertSame([['hidden', 1]], $this->effects, 'the probable-AI cache is cleaned');
        $this->assertSame(['store' => 1], $this->redirectParams);
    }

    public function testResetOfAModelThatIsStillLearningChangesNothing(): void
    {
        $this->currentStatus = 'learning';
        $this->post(Reset::class, ['model' => 'readiness', 'store' => '1']);
        $this->assertSame([], $this->calls);
        $this->assertSame([], $this->effects);
        $this->assertSame(
            ['AI readiness has no learned version yet, so built-in defaults already apply and there is nothing to reset.'],
            $this->messagesOfType('notice')
        );
    }

    public function testRollbackWithoutEarlierVersion(): void
    {
        $this->rollbackPossible = false;
        $this->post(Rollback::class, ['model' => 'baselines', 'store' => '1']);
        $this->assertSame(['Normal levels (alerts) has no earlier version to roll back to.'], $this->messagesOfType('error'));
    }

    /**
     * @dataProvider invalidParams
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidParams')]
    public function testInvalidModelOrStoreIsRejectedBeforeAnyWrite(array $params): void
    {
        foreach ([Reset::class, Rollback::class] as $class) {
            $this->post($class, $params);
        }
        $this->assertSame([], $this->calls);
        $this->assertSame(['Choose a model and a store view.', 'Choose a model and a store view.'], $this->messagesOfType('error'));
    }

    public static function invalidParams(): array
    {
        return [
            'unknown model' => [['model' => 'everything', 'store' => '1']],
            'model case' => [['model' => 'Hidden', 'store' => '1']],
            'model array' => [['model' => ['hidden'], 'store' => '1']],
            'missing store' => [['model' => 'hidden']],
            'unknown store' => [['model' => 'hidden', 'store' => '9']],
            'store text' => [['model' => 'hidden', 'store' => '1 OR 1=1']],
            'store negative' => [['model' => 'hidden', 'store' => '-1']],
            'store array' => [['model' => 'hidden', 'store' => ['1']]],
        ];
    }

    public function testInvalidFormKeyWritesNothing(): void
    {
        $this->formKeyValid = false;
        $this->post(Reset::class, ['model' => 'hidden', 'store' => '1']);
        $this->post(Rollback::class, ['model' => 'hidden', 'store' => '1']);
        $this->assertSame([], $this->calls);
        $this->assertCount(2, $this->messagesOfType('error'));
    }

    public function testHostileFilterStoreIsDropped(): void
    {
        $this->post(Reset::class, ['model' => 'hidden', 'store' => '1', 'filter_store' => 'https://evil.example.invalid']);
        $this->assertSame([], $this->redirectParams);
        $this->assertSame('panth_aivisibility/dashboard/index', $this->redirectPath);
    }

    public function testStoreErrorsAreLoggedAndShown(): void
    {
        $this->failure = new \RuntimeException('lock wait');
        $this->post(Reset::class, ['model' => 'hidden', 'store' => '1']);
        $this->assertStringContainsString('could not be reset', $this->messagesOfType('error')[0]);
        $this->assertStringContainsString('lock wait', $this->warnings[0]);
    }
}
