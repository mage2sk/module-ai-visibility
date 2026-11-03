<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\AttributionCookie;
use Panth\AiVisibility\Service\ConsentChecker;
use Psr\Log\LoggerInterface;

/**
 * Signed first-party "probable AI" cookie (name panth_aiv_p).
 *
 * Set by the visit collector when a direct landing gets a hidden-AI probability at or above the threshold;
 * read by the order observer, which uses it only when there is no confirmed AI attribution. Signed exactly
 * like the attribution cookie (AttributionCookie::sign(), same key); the payload {k: 'pa', p, t, lp} has no
 * field in common with an attribution payload, so neither cookie value is accepted as the other. Holds only a
 * probability, a time and the landing path. HttpOnly, SameSite=Lax, Secure on https, path '/', lifetime =
 * attribution window; never written without cookie consent when consent is respected.
 */
class ProbableCookie
{
    public const COOKIE_NAME = 'panth_aiv_p';
    public const KIND = 'pa';

    private const MAX_PATH = 512;

    /**
     * @param AttributionCookie $signer
     * @param CookieManagerInterface $cookieManager
     * @param CookieMetadataFactory $cookieMetadataFactory
     * @param ConsentChecker $consentChecker
     * @param RequestInterface $request
     * @param DateTime $dateTime
     * @param Config $config
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly AttributionCookie $signer,
        private readonly CookieManagerInterface $cookieManager,
        private readonly CookieMetadataFactory $cookieMetadataFactory,
        private readonly ConsentChecker $consentChecker,
        private readonly RequestInterface $request,
        private readonly DateTime $dateTime,
        private readonly Config $config,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Whether the cookie may be written for the current visitor (consent)
     *
     * @return bool
     */
    public function canWrite(): bool
    {
        return $this->consentChecker->canSetCookie();
    }

    /**
     * Write the cookie (no-op without consent or without a signing key)
     *
     * @param float $probability 0-1
     * @param string $landingPath
     * @return void
     */
    public function touch(float $probability, string $landingPath): void
    {
        try {
            if (!$this->canWrite()) {
                return;
            }
            $value = $this->signer->sign([
                'k' => self::KIND,
                'p' => round(max(0.0, min(1.0, $probability)), 4),
                't' => $this->now(),
                'lp' => self::cleanPath($landingPath),
            ]);
            if ($value === '') {
                return;
            }
            $metadata = $this->cookieMetadataFactory->createPublicCookieMetadata()
                ->setDuration($this->windowSeconds())
                ->setPath('/')
                ->setHttpOnly(true)
                ->setSecure($this->request->isSecure())
                ->setSameSite('Lax');
            $this->cookieManager->setPublicCookie(self::COOKIE_NAME, $value, $metadata);
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] probable AI cookie could not be set: ' . $e->getMessage());
        }
    }

    /**
     * Valid, untampered, unexpired probable tag of the request, or null
     *
     * @return array{probability: float, at: int, landing_path: string}|null
     */
    public function read(): ?array
    {
        try {
            $value = $this->cookieManager->getCookie(self::COOKIE_NAME);
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        $tag = self::validPayload($this->signer->verifySigned($value));
        if ($tag === null || $tag['at'] + $this->windowSeconds() < $this->now()) {
            return null;
        }
        return $tag;
    }

    /**
     * Typed tag from a verified payload, or null when it is not a probable payload
     *
     * @param array|null $data
     * @return array{probability: float, at: int, landing_path: string}|null
     */
    public static function validPayload(?array $data): ?array
    {
        if ($data === null || ($data['k'] ?? null) !== self::KIND) {
            return null;
        }
        $probability = $data['p'] ?? null;
        $at = $data['t'] ?? null;
        $path = $data['lp'] ?? null;
        if (!(is_float($probability) || is_int($probability)) || $probability < 0 || $probability > 1
            || !is_int($at) || $at <= 0 || !is_string($path) || strlen($path) > self::MAX_PATH
        ) {
            return null;
        }
        return ['probability' => (float)$probability, 'at' => $at, 'landing_path' => $path !== '' ? $path : '/'];
    }

    /**
     * Landing path without query or fragment, cut to 512 characters
     *
     * @param string $path
     * @return string
     */
    private static function cleanPath(string $path): string
    {
        $path = (string)preg_replace('/[?#].*$/s', '', $path);
        if ($path === '' || $path[0] !== '/') {
            return '/';
        }
        return substr($path, 0, self::MAX_PATH);
    }

    /**
     * Cookie lifetime: the attribution window
     *
     * @return int
     */
    private function windowSeconds(): int
    {
        return $this->config->attributionWindowDays() * 86400;
    }

    /**
     * Current unix time (UTC)
     *
     * @return int
     */
    private function now(): int
    {
        return (int)$this->dateTime->gmtTimestamp();
    }
}
