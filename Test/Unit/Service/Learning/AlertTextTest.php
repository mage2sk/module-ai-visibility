<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Panth\AiVisibility\Service\BotNames;
use Panth\AiVisibility\Service\Learning\AlertText;
use PHPUnit\Framework\TestCase;

class AlertTextTest extends TestCase
{
    public function testErrorShareIsReadInItsStoredUnit(): void
    {
        $text = new AlertText($this->createStub(BotNames::class));
        $alert = ['series' => 'e5xx:bots', 'alert_type' => 'errors', 'observed' => 15.1316, 'expected' => 0.5,
            'window_hours' => 3, 'details' => ['unit' => 'percent', 'errors' => 23, 'hits' => 152]];
        $this->assertSame(
            'AI crawler requests answered with 5xx errors: 15.1% of AI crawler requests in the last 3 hours, '
            . 'normally 0.5%.',
            $text->describe($alert)
        );
        $alert['details'] = ['unit' => 'fraction'];
        $alert['observed'] = 0.151316;
        $alert['expected'] = 0.005;
        $this->assertStringContainsString('15.1% of AI crawler requests', $text->describe($alert));
        $this->assertStringEndsWith('normally 0.5%.', $text->describe($alert));
    }

    public function testPercentHelpers(): void
    {
        $this->assertSame(0.5, AlertText::percentOf(['details' => ['unit' => 'percent']], '0.5'));
        $this->assertSame(0.5, AlertText::percentOf([], 0.5), 'no unit: percent, as AlertRules stores it');
        $this->assertSame(50.0, AlertText::percentOf(['details' => ['unit' => 'fraction']], 0.5));
        $this->assertNull(AlertText::percentOf([], null));
        $this->assertNull(AlertText::percentOf([], 'x'));
        $this->assertSame('-', AlertText::percentText(null));
        $this->assertSame('1,250.0%', AlertText::percentText(1250.0));
    }
}
