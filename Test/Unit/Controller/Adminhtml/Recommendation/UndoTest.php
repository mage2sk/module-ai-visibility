<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Controller\Adminhtml\Recommendation;

use Magento\Framework\Exception\LocalizedException;
use Panth\AiVisibility\Api\AutoActionRunnerInterface;
use Panth\AiVisibility\Controller\Adminhtml\Recommendation\Undo;
use Panth\AiVisibility\Model\Learn\ActionOrigin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UndoTest extends TestCase
{
    use RecommendationContextTrait;
    use RepositoryFixtureTrait;

    /** @var array<int, string> action id => origin */
    private array $origins = [];

    /** @var int[] */
    private array $autoUndone = [];

    private function controller(): Undo
    {
        $origin = $this->createStub(ActionOrigin::class);
        $origin->method('origin')->willReturnCallback(fn (int $id): ?string => $this->origins[$id] ?? 'manual');
        $runner = $this->createStub(AutoActionRunnerInterface::class);
        $runner->method('undo')->willReturnCallback(function (int $id): array {
            if ($id === 410) {
                throw new LocalizedException(__('This automatic fix was already undone.'));
            }
            $this->autoUndone[] = $id;
            return ['undone' => 7, 'kept' => 2, 'message' => 'ok'];
        });
        return new Undo($this->context(), $this->actionLog(), $this->logger(), $runner, $origin);
    }

    private function post(array $params): void
    {
        $this->params = $params;
        $this->controller()->execute();
    }

    public function testAclAndPostOnly(): void
    {
        $controller = $this->controller();
        $this->assertAclResource($controller);
        $this->assertPostOnly($controller);
    }

    public function testUndoesAction(): void
    {
        $this->post(['action_id' => '12', 'store' => '3']);

        $this->assertSame([12], $this->undone);
        $this->assertSame([], $this->autoUndone);
        $this->assertStringContainsString('marked as undone', $this->messagesOfType('success')[0]);
        $this->assertSame(['store' => 3], $this->redirectParams);
    }

    public function testAutoActionGoesThroughTheRunner(): void
    {
        $this->origins[12] = 'auto';
        $this->post(['action_id' => '12', 'store' => '3']);

        $this->assertSame([12], $this->autoUndone);
        $this->assertSame([], $this->undone, 'ActionLog::undo() must not be used for auto-actions');
        $this->assertStringContainsString('7 item(s) removed, 2 already sent and kept', $this->messagesOfType('success')[0]);
        $this->assertSame(['store' => 3], $this->redirectParams);
    }

    public function testRunnerRefusalIsShown(): void
    {
        $this->origins[410] = 'auto';
        $this->post(['action_id' => '410']);
        $this->assertSingleError('already undone');
        $this->assertSame([], $this->undone);
    }

    public function testInvalidFormKeyWritesNothing(): void
    {
        $this->formKeyValid = false;
        $this->origins[12] = 'auto';
        $this->post(['action_id' => '12']);
        $this->assertSingleError('session has expired');
        $this->assertNothingWritten();
        $this->assertSame([], $this->autoUndone);
    }

    /**
     * @dataProvider invalidIdProvider
     */
    #[DataProvider('invalidIdProvider')]
    public function testInvalidIdIsRejected($id): void
    {
        $this->post(['action_id' => $id]);
        $this->assertSingleError('No applied action was selected');
        $this->assertNothingWritten();
        $this->assertSame([], $this->autoUndone);
    }

    public function testRecIdIsNotAcceptedInsteadOfActionId(): void
    {
        $this->post(['rec_id' => '12']);
        $this->assertSingleError('No applied action was selected');
    }

    public function testUnknownActionShowsTheServiceMessage(): void
    {
        $this->post(['action_id' => '404']);
        $this->assertSingleError('This action no longer exists.');
        $this->assertSame([], $this->warnings);
    }

    public function testUnexpectedErrorIsLogged(): void
    {
        $this->writeFailure = new \RuntimeException('boom');
        $this->post(['action_id' => '12']);
        $this->assertSingleError('could not be undone');
        $this->assertCount(1, $this->warnings);
    }
}
