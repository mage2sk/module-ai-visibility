<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Magento\Backend\Model\UrlFactory as BackendUrlFactory;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Learning\AlertMailer;
use Panth\AiVisibility\Service\Learning\AlertRepository;
use Panth\AiVisibility\Service\Learning\AlertText;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AlertMailerTest extends TestCase
{
    private const NOW = '2026-11-02 15:05:00';

    private bool $enabled = true;

    /**
     * @var string[]
     */
    private array $recipients = ['owner@example.com'];

    /**
     * @var array<string, int|null> last email per "series|type"
     */
    private array $lastEmailed = [];

    /**
     * @var array<int, string> markEmailed calls
     */
    private array $marked = [];

    /**
     * @var array Template vars of the sent email
     */
    private array $vars = [];

    private int $sent = 0;

    protected function setUp(): void
    {
        $this->enabled = true;
        $this->recipients = ['owner@example.com'];
        $this->lastEmailed = [];
        $this->marked = [];
        $this->vars = [];
        $this->sent = 0;
    }

    public function testThrottleWindow(): void
    {
        $now = 1_000_000;
        $this->assertFalse(AlertMailer::isThrottled(null, $now, 24));
        $this->assertTrue(AlertMailer::isThrottled($now - 3600, $now, 24));
        $this->assertTrue(AlertMailer::isThrottled($now - 24 * 3600 + 1, $now, 24));
        $this->assertFalse(AlertMailer::isThrottled($now - 24 * 3600, $now, 24));
        $this->assertFalse(AlertMailer::isThrottled($now - 3600, $now, 0), 'at least one hour');
    }

    public function testNothingIsSentWhenSwitchedOff(): void
    {
        $this->enabled = false;
        $this->assertSame(0, $this->mailer()->notify([$this->alert(1, 'bot:gptbot')]));
        $this->assertSame(0, $this->sent);
    }

    public function testNothingIsSentWithoutRecipients(): void
    {
        $this->recipients = [];
        $this->assertSame(0, $this->mailer()->notify([$this->alert(1, 'bot:gptbot')]));
        $this->assertSame(0, $this->sent);
    }

    public function testDueAlertsGoOutInOneEmailAndThrottledOnesAreLeftOut(): void
    {
        $this->lastEmailed = ['bot:ccbot|stopped' => (int)strtotime('2026-11-02 03:00:00 UTC')];
        $alerts = [
            $this->alert(1, 'bot:gptbot'),
            $this->alert(2, 'bot:ccbot'),
            $this->alert(3, 'bot:other') + ['is_simulated' => 1],
        ];

        $this->assertSame(1, $this->mailer()->notify($alerts));

        $this->assertSame(1, $this->sent);
        $this->assertSame([1 => '2026-11-02 15:05:00'], $this->marked);
        $this->assertSame('AI Visibility: 1 new alert(s) for Main <Store>', $this->vars['subject'], 'plain-text header');
        $this->assertStringContainsString('<li>Main &lt;Store&gt;: bot:gptbot stopped</li>', $this->vars['alert_html']);
        $this->assertStringContainsString('href="https://admin.example/alerts"', $this->vars['alert_html']);
        $this->assertStringNotContainsString('<Store>', $this->vars['alert_html'], 'escaped');
    }

    public function testThrottleExpiresAfterTheConfiguredHours(): void
    {
        $this->lastEmailed = ['bot:gptbot|stopped' => (int)strtotime('2026-11-01 15:00:00 UTC')];
        $this->assertSame(1, $this->mailer()->notify([$this->alert(1, 'bot:gptbot')]));
    }

    /**
     * Opened alert row
     *
     * @param int $id
     * @param string $series
     * @return array
     */
    private function alert(int $id, string $series): array
    {
        return ['alert_id' => $id, 'store_id' => 1, 'series' => $series, 'alert_type' => 'stopped'];
    }

    /**
     * Mailer over stubs
     *
     * @return AlertMailer
     */
    private function mailer(): AlertMailer
    {
        $config = $this->createStub(Config::class);
        $config->method('alertsEmailImmediately')->willReturnCallback(fn (): bool => $this->enabled);
        $config->method('emailRecipients')->willReturnCallback(fn (): array => $this->recipients);
        $config->method('alertsEmailThrottleHours')->willReturn(24);
        $config->method('emailSender')->willReturn('general');
        $repository = $this->createStub(AlertRepository::class);
        $repository->method('lastEmailedAt')->willReturnCallback(
            fn (int $s, string $series, string $type): ?int => $this->lastEmailed[$series . '|' . $type] ?? null
        );
        $repository->method('markEmailed')->willReturnCallback(function (int $id, string $at): void {
            $this->marked[$id] = $at;
        });
        $text = $this->createStub(AlertText::class);
        $text->method('describe')->willReturnCallback(fn (array $a): string => $a['series'] . ' stopped');
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('sendMessage')->willReturnCallback(function (): void {
            $this->sent++;
        });
        $builder = $this->createStub(TransportBuilder::class);
        foreach (['setTemplateIdentifier', 'setTemplateOptions', 'setFromByScope', 'addTo'] as $method) {
            $builder->method($method)->willReturnSelf();
        }
        $builder->method('setTemplateVars')->willReturnCallback(function (array $vars) use ($builder) {
            $this->vars = $vars;
            return $builder;
        });
        $builder->method('getTransport')->willReturn($transport);
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getName')->willReturn('Main <Store>');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getDefaultStoreView')->willReturn($store);
        $storeManager->method('getStore')->willReturn($store);
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturn('https://admin.example/alerts');
        $urlFactory = $this->createStub(BackendUrlFactory::class);
        $urlFactory->method('create')->willReturn($url);
        $escaper = $this->createStub(Escaper::class);
        $escaper->method('escapeHtml')->willReturnCallback(fn ($v): string => htmlspecialchars((string)$v));
        $escaper->method('escapeUrl')->willReturnCallback(fn ($v): string => htmlspecialchars((string)$v));
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn((int)strtotime(self::NOW . ' UTC'));

        return new AlertMailer(
            $config,
            $repository,
            $text,
            $builder,
            $storeManager,
            $this->createStub(Emulation::class),
            $urlFactory,
            $escaper,
            $dateTime,
            $this->createStub(LoggerInterface::class)
        );
    }
}
