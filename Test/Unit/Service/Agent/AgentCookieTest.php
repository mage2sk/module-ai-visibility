<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Agent;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Stdlib\Cookie\CookieMetadata;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\Cookie\PublicCookieMetadata;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Agent\AgentCookie;
use Panth\AiVisibility\Service\AttributionCookie;
use Panth\AiVisibility\Service\ConsentChecker;
use Panth\AiVisibility\Service\Learning\ProbableCookie;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AgentCookieTest extends TestCase
{
    private const NOW = 1793000000;

    /**
     * @var array<string, string>
     */
    private array $jar = [];

    /**
     * @var array<int, PublicCookieMetadata>
     */
    private array $writes = [];

    /**
     * @var array<int, string>
     */
    private array $warnings = [];

    /**
     * Deleted cookies: [name, path]
     *
     * @var array<int, array{0: string, 1: string|null}>
     */
    private array $deletes = [];

    /**
     * @param int $now
     * @param bool $consent
     * @param string $cryptKey
     * @param bool $secure
     * @param bool $failWrite
     * @return array{0: AgentCookie, 1: AttributionCookie, 2: ProbableCookie}
     */
    private function cookies(
        int $now = self::NOW,
        bool $consent = true,
        string $cryptKey = 'testkey0001',
        bool $secure = true,
        bool $failWrite = false
    ): array {
        $manager = $this->createStub(CookieManagerInterface::class);
        $manager->method('getCookie')->willReturnCallback(fn (string $name) => $this->jar[$name] ?? null);
        $manager->method('setPublicCookie')->willReturnCallback(
            function (string $name, string $value, PublicCookieMetadata $metadata) use ($failWrite) {
                if ($failWrite) {
                    throw new \RuntimeException('headers already sent');
                }
                $this->jar[$name] = $value;
                $this->writes[] = $metadata;
            }
        );
        $manager->method('deleteCookie')->willReturnCallback(
            function (string $name, ?CookieMetadata $metadata = null) use ($failWrite) {
                if ($failWrite) {
                    throw new \RuntimeException('headers already sent');
                }
                unset($this->jar[$name]);
                $this->deletes[] = [$name, $metadata !== null ? $metadata->getPath() : null];
            }
        );
        $factory = $this->createStub(CookieMetadataFactory::class);
        $factory->method('createPublicCookieMetadata')->willReturnCallback(fn () => new PublicCookieMetadata());
        $factory->method('createCookieMetadata')->willReturnCallback(fn () => new CookieMetadata());
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturnCallback(fn ($path) => $path === 'crypt/key' ? $cryptKey : null);
        $config = $this->createStub(Config::class);
        $config->method('attributionWindowDays')->willReturn(30);
        $consentChecker = $this->createStub(ConsentChecker::class);
        $consentChecker->method('canSetCookie')->willReturn($consent);
        $request = $this->createStub(RequestInterface::class);
        $request->method('isSecure')->willReturn($secure);
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn($now);
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message) {
            $this->warnings[] = $message;
        });
        $signer = new AttributionCookie(
            $manager,
            $factory,
            $deployment,
            $config,
            $consentChecker,
            $request,
            $dateTime,
            $logger
        );
        return [
            new AgentCookie($signer, $manager, $factory, $consentChecker, $request, $dateTime, $logger),
            $signer,
            new ProbableCookie($signer, $manager, $factory, $consentChecker, $request, $dateTime, $config, $logger),
        ];
    }

    public function testRoundTripIsSignedWithTheAttributionKey(): void
    {
        [$cookie, $signer] = $this->cookies();
        $this->assertTrue($cookie->canWrite());
        $this->assertNull($cookie->read());
        $cookie->touch();

        $value = $this->jar[AgentCookie::COOKIE_NAME];
        $this->assertSame(['k' => 'ag', 'ft' => self::NOW, 't' => self::NOW], $signer->verifySigned($value));
        $this->assertSame(['first_at' => self::NOW, 'last_at' => self::NOW], $cookie->read());
        $metadata = $this->writes[0];
        $this->assertTrue($metadata->getHttpOnly());
        $this->assertTrue($metadata->getSecure());
        $this->assertSame('Lax', $metadata->getSameSite());
        $this->assertSame('/', $metadata->getPath());
        $this->assertSame(30 * 86400, $metadata->getDuration());
    }

    public function testNotSecureOnPlainHttp(): void
    {
        [$cookie] = $this->cookies(self::NOW, true, 'testkey0001', false);
        $cookie->touch();
        $this->assertFalse($this->writes[0]->getSecure());
    }

    public function testTouchKeepsTheFirstCallAndMovesTheLastCall(): void
    {
        [$cookie] = $this->cookies();
        $cookie->touch();
        [$later] = $this->cookies(self::NOW + 3600);
        $later->touch();
        $this->assertSame(['first_at' => self::NOW, 'last_at' => self::NOW + 3600], $later->read());
    }

    public function testExpiredTagIsIgnoredAndANewOneStarts(): void
    {
        [$cookie] = $this->cookies();
        $cookie->touch();
        $limit = self::NOW + 30 * 86400;
        [$atLimit] = $this->cookies($limit);
        $this->assertSame(
            ['first_at' => self::NOW, 'last_at' => self::NOW],
            $atLimit->read(),
            'still valid 30 days after the last call'
        );
        [$expired] = $this->cookies($limit + 1);
        $this->assertNull($expired->read());
        $expired->touch();
        $this->assertSame(['first_at' => $limit + 1, 'last_at' => $limit + 1], $expired->read());
    }

    public function testNoCookieWithoutConsentOrKey(): void
    {
        [$cookie] = $this->cookies(self::NOW, false);
        $this->assertFalse($cookie->canWrite());
        $cookie->touch();
        $this->assertSame([], $this->jar);

        [$noKey] = $this->cookies(self::NOW, true, '');
        $noKey->touch();
        $this->assertSame([], $this->jar);
        $this->assertNull($noKey->read());
    }

    public function testWriteFailureIsLoggedNotThrown(): void
    {
        [$cookie] = $this->cookies(self::NOW, true, 'testkey0001', true, true);
        $cookie->touch();
        $this->assertSame([], $this->jar);
        $this->assertCount(1, $this->warnings);
    }

    public function testTamperedOrForeignValuesAreRejected(): void
    {
        [$cookie, $signer, $probable] = $this->cookies();
        $cookie->touch();
        $value = $this->jar[AgentCookie::COOKIE_NAME];
        [$payload, $signature] = explode('.', $value);

        $forgedJson = (string)json_encode(['k' => 'ag', 'ft' => 1, 't' => self::NOW]);
        $forged = rtrim(strtr(base64_encode($forgedJson), '+/', '-_'), '=');
        $flipped = substr($signature, 0, -1) . (substr($signature, -1) === 'A' ? 'B' : 'A');
        $bad = [$forged . '.' . $signature, $payload . '.' . $flipped, $payload . '.', $payload, '', 'x.y.z',
            str_repeat('a', 5000)];
        foreach ($bad as $tampered) {
            $this->jar[AgentCookie::COOKIE_NAME] = $tampered;
            $this->assertNull($cookie->read(), 'rejected: ' . substr($tampered, 0, 40));
        }

        // Probable and attribution values carry the same signature but are not agent tags ...
        $this->jar[AgentCookie::COOKIE_NAME] = $signer->sign(['k' => 'pa', 'p' => 0.9, 't' => self::NOW, 'lp' => '/']);
        $this->assertNull($cookie->read());
        $this->jar[AgentCookie::COOKIE_NAME] = $signer->sign(
            ['f' => 'chatgpt', 'ft' => self::NOW, 'l' => 'chatgpt', 'lt' => self::NOW, 'lp' => '/']
        );
        $this->assertNull($cookie->read());
        // ... and an agent value is never accepted as either of them.
        $this->assertNull($signer->verify($value));
        $this->jar[ProbableCookie::COOKIE_NAME] = $value;
        $this->assertNull($probable->read());

        // Signed with another installation's key: rejected.
        [$other] = $this->cookies(self::NOW, true, 'otherkey0002');
        $this->jar[AgentCookie::COOKIE_NAME] = $value;
        $this->assertNull($other->read());
    }

    public function testInvalidPayloadFieldsAreRejected(): void
    {
        $valid = ['k' => 'ag', 'ft' => 5, 't' => 9];
        $this->assertSame(['first_at' => 5, 'last_at' => 9], AgentCookie::validPayload($valid));
        $this->assertSame(['first_at' => 5, 'last_at' => 5], AgentCookie::validPayload(['t' => 5] + $valid));
        $overrides = [['k' => 'pa'], ['k' => null], ['ft' => 0], ['ft' => -1], ['ft' => '5'], ['ft' => 5.0],
            ['t' => 4], ['t' => '9'], ['t' => null]];
        foreach ($overrides as $override) {
            $this->assertNull(AgentCookie::validPayload($override + $valid), (string)json_encode($override));
        }
        $this->assertNull(AgentCookie::validPayload(['ft' => 5, 't' => 9]));
        $this->assertNull(AgentCookie::validPayload(null));
    }

    public function testIsStaleOnlyAfterAnHourWithoutACall(): void
    {
        [$cookie] = $this->cookies(self::NOW + 3600);
        $this->assertFalse($cookie->isStale(['first_at' => self::NOW, 'last_at' => self::NOW]));
        [$cookie] = $this->cookies(self::NOW + 3601);
        $this->assertTrue($cookie->isStale(['first_at' => self::NOW, 'last_at' => self::NOW]));
        $this->assertSame(3600, AgentCookie::REFRESH_SECONDS);
    }

    public function testClearDeletesTheCookieWithoutConsentOnPathRoot(): void
    {
        [$cookie] = $this->cookies();
        $cookie->touch();
        $this->assertArrayHasKey(AgentCookie::COOKIE_NAME, $this->jar);

        [$noConsent] = $this->cookies(self::NOW, false);
        $noConsent->clear();
        $this->assertSame([[AgentCookie::COOKIE_NAME, '/']], $this->deletes, 'deleting never needs consent');
        $this->assertNull($cookie->read());
    }

    public function testClearDeletesEvenAnInvalidValue(): void
    {
        $this->jar[AgentCookie::COOKIE_NAME] = 'tampered';
        [$cookie] = $this->cookies();
        $cookie->clear();
        $this->assertCount(1, $this->deletes);
    }

    public function testClearWithoutACookieSendsNoHeader(): void
    {
        [$cookie] = $this->cookies();
        $cookie->clear();
        $this->assertSame([], $this->deletes);
    }

    public function testClearNeverThrows(): void
    {
        $this->jar[AgentCookie::COOKIE_NAME] = 'x';
        [$cookie] = $this->cookies(self::NOW, true, 'testkey0001', true, true);
        $cookie->clear();
        $this->assertStringContainsString('could not be deleted', implode("\n", $this->warnings));
    }
}
