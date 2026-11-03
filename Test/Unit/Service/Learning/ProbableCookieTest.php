<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\Cookie\PublicCookieMetadata;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\SourceMatch;
use Panth\AiVisibility\Service\AttributionCookie;
use Panth\AiVisibility\Service\ConsentChecker;
use Panth\AiVisibility\Service\Learning\ProbableCookie;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ProbableCookieTest extends TestCase
{
    private const NOW = 1790000000;

    /**
     * @var array<string, string>
     */
    private array $jar = [];

    /**
     * @var array<string, PublicCookieMetadata>
     */
    private array $metadata = [];

    /**
     * @var array<int, string>
     */
    private array $warnings = [];

    /**
     * @return array{0: ProbableCookie, 1: AttributionCookie}
     */
    private function cookies(int $now = self::NOW, bool $consent = true, string $cryptKey = 'testkey0001'): array
    {
        $manager = $this->createStub(CookieManagerInterface::class);
        $manager->method('getCookie')->willReturnCallback(fn (string $name) => $this->jar[$name] ?? null);
        $manager->method('setPublicCookie')->willReturnCallback(
            function (string $name, string $value, PublicCookieMetadata $metadata) {
                $this->jar[$name] = $value;
                $this->metadata[$name] = $metadata;
            }
        );
        $factory = $this->createStub(CookieMetadataFactory::class);
        $factory->method('createPublicCookieMetadata')->willReturnCallback(fn () => new PublicCookieMetadata());
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturnCallback(fn ($path) => $path === 'crypt/key' ? $cryptKey : null);
        $config = $this->createStub(Config::class);
        $config->method('attributionWindowDays')->willReturn(30);
        $consentChecker = $this->createStub(ConsentChecker::class);
        $consentChecker->method('canSetCookie')->willReturn($consent);
        $request = $this->createStub(RequestInterface::class);
        $request->method('isSecure')->willReturn(true);
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn($now);
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message) {
            $this->warnings[] = $message;
        });
        $signer = new AttributionCookie($manager, $factory, $deployment, $config, $consentChecker, $request, $dateTime, $logger);
        return [
            new ProbableCookie($signer, $manager, $factory, $consentChecker, $request, $dateTime, $config, $logger),
            $signer,
        ];
    }

    public function testRoundTripIsSignedWithTheAttributionKey(): void
    {
        [$cookie, $signer] = $this->cookies();
        $cookie->touch(0.86123, '/gear/tent.html?color=red#top');

        $value = $this->jar[ProbableCookie::COOKIE_NAME];
        $this->assertSame(
            ['k' => 'pa', 'p' => 0.8612, 't' => self::NOW, 'lp' => '/gear/tent.html'],
            $signer->verifySigned($value)
        );
        $this->assertSame(
            ['probability' => 0.8612, 'at' => self::NOW, 'landing_path' => '/gear/tent.html'],
            $cookie->read()
        );
        $metadata = $this->metadata[ProbableCookie::COOKIE_NAME];
        $this->assertTrue($metadata->getHttpOnly());
        $this->assertTrue($metadata->getSecure());
        $this->assertSame('Lax', $metadata->getSameSite());
        $this->assertSame('/', $metadata->getPath());
        $this->assertSame(30 * 86400, $metadata->getDuration());
    }

    public function testTamperedOrForeignValuesAreIgnored(): void
    {
        [$cookie, $signer] = $this->cookies();
        $cookie->touch(0.9, '/a');
        $value = $this->jar[ProbableCookie::COOKIE_NAME];

        [$payload, $signature] = explode('.', $value);
        $forged = rtrim(strtr(base64_encode((string)json_encode(['k' => 'pa', 'p' => 1, 't' => self::NOW, 'lp' => '/a'])), '+/', '-_'), '=');
        foreach ([$forged . '.' . $signature, $payload . '.' . strrev($signature), $payload, '', 'x.y.z'] as $bad) {
            $this->jar[ProbableCookie::COOKIE_NAME] = $bad;
            $this->assertNull($cookie->read(), 'rejected: ' . $bad);
        }

        // An attribution cookie value is signed with the same key but is not a probable tag ...
        $this->jar[ProbableCookie::COOKIE_NAME] = $signer->sign(['f' => 'chatgpt', 'ft' => 1, 'l' => 'chatgpt', 'lt' => 1, 'lp' => '/']);
        $this->assertNull($cookie->read());
        // ... and a probable value is never accepted as an attribution.
        $this->assertNull($signer->verify($value));

        // Signed with another key (another installation): rejected.
        [$other] = $this->cookies(self::NOW, true, 'otherkey0002');
        $this->jar[ProbableCookie::COOKIE_NAME] = $value;
        $this->assertNull($other->read());
    }

    public function testInvalidPayloadFieldsAreRejected(): void
    {
        $valid = ['k' => 'pa', 'p' => 0.9, 't' => 5, 'lp' => '/a'];
        $this->assertSame(['probability' => 0.9, 'at' => 5, 'landing_path' => '/a'], ProbableCookie::validPayload($valid));
        $this->assertSame(1.0, ProbableCookie::validPayload(['p' => 1] + $valid)['probability']);
        $this->assertSame('/', ProbableCookie::validPayload(['lp' => ''] + $valid)['landing_path']);
        foreach ([['k' => 'x'], ['p' => 1.5], ['p' => -0.1], ['p' => '0.9'], ['t' => 0], ['t' => '5'], ['lp' => 7],
            ['lp' => str_repeat('a', 513)]] as $override) {
            $this->assertNull(ProbableCookie::validPayload($override + $valid), (string)json_encode($override));
        }
        $this->assertNull(ProbableCookie::validPayload(null));
    }

    public function testExpiredTagIsIgnored(): void
    {
        [$cookie] = $this->cookies();
        $cookie->touch(0.9, '/a');
        [$later] = $this->cookies(self::NOW + 30 * 86400);
        $this->assertNotNull($later->read(), 'still inside the window on its last second');
        [$tooLate] = $this->cookies(self::NOW + 30 * 86400 + 1);
        $this->assertNull($tooLate->read());
    }

    public function testNoCookieWithoutConsentOrKey(): void
    {
        [$cookie] = $this->cookies(self::NOW, false);
        $this->assertFalse($cookie->canWrite());
        $cookie->touch(0.9, '/a');
        [$noKey] = $this->cookies(self::NOW, true, '');
        $noKey->touch(0.9, '/a');
        $this->assertSame([], $this->jar);
        $this->assertNull($noKey->read());
    }

    public function testAttributionCookieIsUnchanged(): void
    {
        [, $signer] = $this->cookies();
        $signer->touch(new SourceMatch('chatgpt', 'ChatGPT'), '/p');
        $this->assertSame('chatgpt', $signer->read()?->lastSource);
    }
}
