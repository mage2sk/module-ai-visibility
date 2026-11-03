<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\DeepTest;

use Panth\AiVisibility\Model\Recommendation\RequestParams;
use Panth\AiVisibility\Service\Export\CsvWriter;
use Panth\AiVisibility\Service\Learning\AlertRepository;
use Panth\AiVisibility\Service\Learning\ModelStore;
use Panth\AiVisibility\Ui\Component\Listing\Column\ProbableAi;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;
use PHPUnit\Framework\TestCase;

/**
 * Deep test F5 (1.2): admin UI logic, model Reset/Rollback, CSV, email phrases.
 * Tests named "...Defect..." fail on purpose while the defect exists.
 */
class V12F5Test extends TestCase
{
    private const MODULE = __DIR__ . '/../../..';

    /**
     * Rows: version, status, activated_at
     */
    private static function rows(array $spec): array
    {
        $out = [];
        foreach ($spec as $i => [$version, $status, $activated]) {
            $out[] = ['model_id' => $i + 1, 'version' => $version, 'status' => $status, 'activated_at' => $activated];
        }
        return $out;
    }

    public function testRollbackGoesToOlderActiveVersion(): void
    {
        $rows = self::rows([
            [1, 'retired', '2026-10-01 04:50:00'],
            [2, 'retired', null],
            [3, 'active', '2026-10-03 04:50:00'],
        ]);
        $this->assertSame(1, ModelStore::rollbackTarget($rows)['version']);
    }

    /**
     * Merchant rolled back v3 -> v2 (v3 was bad), then pressed Reset, then "Roll back" ("The previous active
     * version is used again"). The previous active version is v2 (activated last), but v3 is re-activated.
     */
    public function testDefectRollbackAfterResetReactivatesVersionTheMerchantRolledAwayFrom(): void
    {
        $rows = self::rows([
            [1, 'retired', '2026-10-01 04:50:00'],
            [2, 'retired', '2026-10-05 10:00:00'],
            [3, 'retired', '2026-10-03 04:50:00'],
        ]);
        $this->assertSame(2, ModelStore::rollbackTarget($rows)['version']);
    }

    public function testKeepAtMostTenVersions(): void
    {
        $spec = [];
        for ($v = 1; $v <= 14; $v++) {
            $spec[] = [$v, $v === 14 ? 'active' : 'retired', '2026-10-01 00:00:00'];
        }
        $this->assertCount(4, ModelStore::idsToPrune(self::rows($spec)));
    }

    /**
     * @dataProvider formulaProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('formulaProvider')]
    public function testCsvCellsCannotStartAFormula(string $input): void
    {
        $cell = (new CsvWriter())->cell($input);
        $this->assertNotContains($cell[0] ?? '', ['=', '+', '-', '@', "\t", "\r"]);
    }

    public static function formulaProvider(): array
    {
        return [['=cmd|calc'], ['+1'], ['-2'], ['@SUM(1)'], ["\t=1"], ["\r=1"], ['=HYPERLINK("http://x.invalid")']];
    }

    public function testFeedbackSwitchTakesEarlierFactorOut(): void
    {
        $s = AlertRepository::tuneSensitivity(1.0, 1);
        $this->assertSame(1.25, $s);
        $this->assertSame(0.7, AlertRepository::tuneSensitivity($s, -1, 1));
    }

    public function testProbableLabel(): void
    {
        $this->assertSame('Probable AI (88%)', ProbableAi::label('0.8765'));
        $this->assertSame('', ProbableAi::label('1.5'));
        $this->assertSame('', ProbableAi::label(['x']));
    }

    public function testShareAndNumberFormatting(): void
    {
        $this->assertSame('35.0%', LearnPresenter::share(0.35));
        $this->assertSame('-', LearnPresenter::number(NAN));
        $this->assertSame('13', LearnPresenter::number(12.5));
        $this->assertSame('5.5', LearnPresenter::number(5.5));
    }

    public function testScalarParamsRejectArrays(): void
    {
        $request = $this->createStub(\Magento\Framework\App\RequestInterface::class);
        $request->method('getParam')->willReturn(['1']);
        $this->assertNull(RequestParams::positiveInt($request, 'alert_id'));
    }

    /**
     * Every {{trans}} phrase of the email templates is in i18n/en_US.csv.
     */
    public function testDefectEmailTransPhrasesAreTranslatable(): void
    {
        $csv = (string)file_get_contents(self::MODULE . '/i18n/en_US.csv');
        $missing = [];
        foreach (glob(self::MODULE . '/view/frontend/email/*.html') as $file) {
            preg_match_all('/\{\{trans "([^"]+)"/', (string)file_get_contents($file), $m);
            foreach ($m[1] as $phrase) {
                if (strpos($csv, '"' . $phrase . '",') === false) {
                    $missing[] = basename($file) . ': ' . $phrase;
                }
            }
        }
        $this->assertSame([], $missing);
    }

    /**
     * The readiness "Download CSV" link must carry a form_key when admin URL secret keys are off,
     * because Readiness/Export then requires one (the dashboard ExportLinks block adds it).
     */
    public function testDefectReadinessExportUrlCarriesFormKeyWithoutSecretKeys(): void
    {
        $block = (string)file_get_contents(self::MODULE . '/Block/Adminhtml/Readiness.php');
        $controller = (string)file_get_contents(self::MODULE . '/Controller/Adminhtml/Readiness/Export.php');
        $this->assertStringContainsString('_formKeyValidator->validate', $controller);
        $this->assertTrue(str_contains($block, 'form_key'), 'getExportUrl() never adds form_key');
    }
}
