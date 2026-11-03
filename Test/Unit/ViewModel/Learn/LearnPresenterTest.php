<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\ViewModel\Learn;

use Panth\AiVisibility\Api\SourceClassifierInterface;
use Panth\AiVisibility\Service\Report\BotDirectory;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;
use PHPUnit\Framework\TestCase;

class LearnPresenterTest extends TestCase
{
    private function presenter(): LearnPresenter
    {
        $bots = $this->createStub(BotDirectory::class);
        $bots->method('describe')->willReturnCallback(static function (string $code): array {
            if ($code === 'broken') {
                throw new \RuntimeException('x');
            }
            return ['name' => $code === 'gptbot' ? 'GPTBot' : $code, 'company' => 'Co', 'category' => 'training'];
        });
        $sources = $this->createStub(SourceClassifierInterface::class);
        $sources->method('nameFor')->willReturnCallback(static fn (string $c): string => $c === 'chatgpt' ? 'ChatGPT' : '');
        return new LearnPresenter($bots, $sources);
    }

    /**
     * @dataProvider statusCases
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('statusCases')]
    public function testModelStatus(string $code, ?array $current, bool $enabled, string $state, string $text): void
    {
        $presenter = $this->presenter();
        $this->assertSame($state, $presenter->modelState($current, $enabled));
        $this->assertSame($text, $presenter->modelStatusText($code, $current, $enabled));
    }

    public static function statusCases(): array
    {
        return [
            'off wins' => ['hidden', ['status' => 'active'], false, 'off',
                'Switched off in the configuration. Built-in defaults are used.'],
            'never trained' => ['hidden', null, true, 'untrained',
                'Not trained yet. Built-in defaults are used until the nightly learning run.'],
            'active' => ['readiness', ['status' => 'active', 'data_points' => 12345], true, 'active',
                'Active: learned from 12,345 data points on this store.'],
            'baselines days' => ['baselines', ['status' => 'learning', 'needed' => 12], true, 'learning',
                'Learning - needs 12 more days of data'],
            'baselines one day' => ['baselines', ['status' => 'learning', 'needed' => 1], true, 'learning',
                'Learning - needs 1 more day of data'],
            'hidden visits' => ['hidden', ['status' => 'learning', 'needed' => 1500], true, 'learning',
                'Learning - needs 1,500 more matched AI visits'],
            'effectiveness fixes' => ['effectiveness', ['status' => 'learning', 'needed' => 2], true, 'learning',
                'Learning - needs 2 more verified fixes'],
            'readiness points' => ['readiness', ['status' => 'learning', 'needed' => 1], true, 'learning',
                'Learning - needs 1 more data point'],
            'learning without count' => ['readiness', ['status' => 'learning', 'needed' => 0], true, 'learning',
                'Learning. Built-in defaults are used for now.'],
            'stored message' => ['readiness', ['status' => 'learning', 'needed' => 5,
                'metrics' => ['message' => "Learning - needs 170 more products\twith AI fetches"]], true, 'learning',
                'Learning - needs 170 more products with AI fetches'],
            'non-string message ignored' => ['hidden', ['status' => 'learning', 'needed' => 3,
                'metrics' => ['message' => ['x']]], true, 'learning', 'Learning - needs 3 more matched AI visits'],
        ];
    }

    public function testLongStoredMessageIsShortened(): void
    {
        $text = $this->presenter()->modelStatusText(
            'hidden',
            ['status' => 'learning', 'metrics' => ['message' => str_repeat('a', 400)]],
            true
        );
        $this->assertSame(160, mb_strlen($text));
        $this->assertStringEndsWith('…', $text);
    }

    /**
     * @dataProvider seriesCases
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('seriesCases')]
    public function testSeriesLabels(string $series, string $label): void
    {
        $this->assertSame($label, $this->presenter()->seriesLabel($series));
    }

    public static function seriesCases(): array
    {
        return [
            'bot' => ['bot:gptbot', 'GPTBot'],
            'unknown bot' => ['bot:newbot', 'newbot'],
            'bot lookup fails' => ['bot:broken', 'broken'],
            'source' => ['src:chatgpt', 'AI visits from ChatGPT'],
            'unknown source' => ['src:<b>', 'AI visits from <b>'],
            'category' => ['cat:live', 'Live-answer bots'],
            'unknown category' => ['cat:zzz', 'zzz'],
            'all bots' => ['bots:all', 'All AI bots'],
            '4xx' => ['e4xx:bots', 'AI bot client errors (4xx)'],
            '5xx' => ['e5xx:bots', 'AI bot server errors (5xx)'],
            'ms' => ['ms:bots', 'AI bot response time'],
            'visits' => ['visits:all', 'AI visits'],
            'raw' => ['weird', 'weird'],
        ];
    }

    /**
     * @dataProvider sentenceCases
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sentenceCases')]
    public function testAlertSentences(array $alert, string $sentence): void
    {
        $this->assertSame($sentence, $this->presenter()->alertSentence($alert));
    }

    public static function sentenceCases(): array
    {
        return [
            'stopped with range' => [
                ['alert_type' => 'stopped', 'window_hours' => 2, 'observed' => '0', 'expected' => '6.25',
                    'expected_low' => '2.5', 'expected_high' => '11'],
                'No requests in the last 2 hour(s); normally about 6.3 (usual range 2.5 to 11).',
            ],
            'spike without range' => [
                ['alert_type' => 'spike', 'window_hours' => 3, 'observed' => '1840', 'expected' => '212.4'],
                '1,840 requests in the last 3 hour(s); normally about 212.',
            ],
            'errors as fractions' => [
                ['alert_type' => 'errors', 'window_hours' => 3, 'observed' => '0.125', 'expected' => '0.004',
                    'details' => ['unit' => 'fraction']],
                'Error share 12.5% in the last 3 hours; normally about 0.4%.',
            ],
            'errors in percent (as AlertRules stores them)' => [
                ['alert_type' => 'errors', 'window_hours' => 3, 'observed' => '22', 'expected' => '1',
                    'details' => ['unit' => 'percent']],
                'Error share 22.0% in the last 3 hours; normally about 1.0%.',
            ],
            'errors below one percent are not read as fractions' => [
                ['alert_type' => 'errors', 'window_hours' => 3, 'observed' => '15.1316', 'expected' => '0.5',
                    'details' => ['unit' => 'percent', 'errors' => 23, 'hits' => 152]],
                'Error share 15.1% in the last 3 hours; normally about 0.5%.',
            ],
            'errors without a unit are percent' => [
                ['alert_type' => 'errors', 'window_hours' => 3, 'observed' => '0.9', 'expected' => '0.2'],
                'Error share 0.9% in the last 3 hours; normally about 0.2%.',
            ],
            'slow' => [
                ['alert_type' => 'slow', 'window_hours' => 3, 'observed' => '2310.6', 'expected' => '640'],
                'Average response 2,311 ms in the last 3 hours; normally about 640 ms.',
            ],
            'visits drop' => [
                ['alert_type' => 'visits_drop', 'window_hours' => 24, 'observed' => '3', 'expected' => '48',
                    'expected_low' => '30', 'expected_high' => '66'],
                '3 AI visits in the last 24 hours; normally about 48 (usual range 30 to 66).',
            ],
            'missing numbers' => [
                ['alert_type' => 'spike', 'window_hours' => 0, 'observed' => null, 'expected' => 'x'],
                '- requests in the last 1 hour(s); normally about -.',
            ],
        ];
    }

    public function testNumbersAndShares(): void
    {
        $this->assertSame('0', LearnPresenter::number(0.0));
        $this->assertSame('4.5', LearnPresenter::number(4.5));
        $this->assertSame('5', LearnPresenter::number(4.98));
        $this->assertSame('12', LearnPresenter::number(12.4));
        $this->assertSame('-', LearnPresenter::number(NAN));
        $this->assertSame('-', LearnPresenter::number(null));
        $this->assertSame('100.0%', LearnPresenter::share(1.0));
        $this->assertSame('-', LearnPresenter::share(INF));
    }

    public function testFeatureAndAlertLabels(): void
    {
        $presenter = $this->presenter();
        $this->assertSame(
            ['Description length', 'Listed in llms.txt', 'mystery'],
            $presenter->featureLabels(['desc_words', ' in_llms ', '', null, ['x'], 'mystery', 'desc_words'])
        );
        $this->assertSame('GPTBot: Fewer AI visits', $presenter->alertTitle(['series' => 'bot:gptbot', 'alert_type' => 'visits_drop']));
        $this->assertSame('Acknowledged', $presenter->alertStatusLabel('acknowledged'));
        $this->assertSame('Marked useful', $presenter->feedbackLabel('1'));
        $this->assertSame('Marked not useful', $presenter->feedbackLabel(-1));
        $this->assertSame('', $presenter->feedbackLabel(null));
        $this->assertSame('', $presenter->feedbackLabel('7'));
        $this->assertSame('Fix effectiveness', $presenter->modelLabel('effectiveness'));
        $this->assertSame('zzz', $presenter->modelLabel('zzz'));
    }
    public function testMerchantHoldIsExplainedOnTheLearningCard(): void
    {
        $presenter = $this->presenter();
        $this->assertSame(
            'Active: learned from 1,200 data points on this store. Rolled back: this version stays in use until '
            . '2026-11-09 10:00 UTC; then the nightly learning run replaces it.',
            $presenter->modelStatusText('baselines', ['status' => 'active', 'data_points' => 1200], true, '2026-11-09 10:00 UTC')
        );
        $this->assertSame(
            'Reset: built-in defaults are used until 2026-11-10 08:00 UTC; then the nightly learning run trains it again.',
            $presenter->modelStatusText('effectiveness', null, true, '2026-11-10 08:00 UTC')
        );
        $this->assertSame(
            'Not trained yet. Built-in defaults are used until the nightly learning run.',
            $presenter->modelStatusText('effectiveness', null, true)
        );
    }
}
