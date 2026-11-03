<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\IpVerify;

use Magento\Framework\HTTP\ClientFactory;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\IpListUpdaterInterface;
use Panth\AiVisibility\Model\Config;
use Psr\Log\LoggerInterface;

/**
 * Refreshes the published IP lists of AI bots.
 *
 * The only outbound request of the module, and only when ip_verification/enabled = 1: with the feature
 * off no HTTP client is even created. Each configured list is fetched over HTTPS only, with a 10 s
 * timeout and a 2 MB cap per request, and parsed by ListParser. Redirects are followed here, not by curl
 * (the HTTP client reports the status of the FIRST response of a chain curl followed, so a moved list
 * would always fail): at most MAX_REDIRECTS hops, each to an https:// URL, each a new request with the
 * same timeout and size cap.
 * A bot's ranges are replaced in one transaction only when every list of that bot was fetched and parsed
 * and all of them together stay within ListParser's coverage cap; otherwise its stored ranges stay as
 * they are. A bot whose source line is invalid (for example http:// instead of https://) is reported as a
 * failed list and keeps its stored ranges too: a typo never wipes a bot's good ranges. Ranges of bots
 * that are no longer configured at all are removed, then the compiled cache is rebuilt so the tracking
 * path never has to read the table.
 */
class ListUpdater implements IpListUpdaterInterface
{
    public const TIMEOUT_SECONDS = 10;

    public const MAX_BYTES = 2097152;

    public const MAX_REDIRECTS = 3;

    /**
     * Statuses whose Location header is followed
     */
    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    private const USER_AGENT = 'Magento-AiVisibility-IpLists/1.2';

    /**
     * @param Config $config
     * @param ClientFactory $clientFactory
     * @param ListParser $parser
     * @param RangeStore $rangeStore
     * @param DateTime $dateTime
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly ClientFactory $clientFactory,
        private readonly ListParser $parser,
        private readonly RangeStore $rangeStore,
        private readonly DateTime $dateTime,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritdoc
     */
    public function refresh(bool $dryRun = false): array
    {
        if (!$this->config->ipVerificationEnabled()) {
            return [
                'enabled' => false,
                'lists' => [],
                'message' => 'Bot IP verification is off; no request was made.',
            ];
        }
        $sources = array_slice($this->config->ipVerificationSources(), 0, Config::IP_MAX_SOURCES);
        $invalid = $this->config->ipVerificationInvalidSources();
        if ($sources === [] && $invalid === []) {
            return [
                'enabled' => true,
                'lists' => [],
                'message' => 'No valid IP list is configured (one "bot_code | https://..." line per list); '
                    . 'no request was made.',
            ];
        }

        $byBot = [];
        foreach ($sources as $source) {
            $byBot[$source['bot_code']][] = $source['url'];
        }
        // Invalid lines: reported, and their bot keeps its stored ranges (never purged, never replaced).
        $broken = [];
        foreach ($invalid as $line) {
            $code = (string)($line['bot_code'] ?? '');
            if ($code !== '') {
                $byBot[$code] ??= [];
                $broken[$code][] = $line;
            }
        }
        $lists = [];
        foreach ($invalid as $line) {
            if ((string)($line['bot_code'] ?? '') === '') {
                $lists[] = [
                    'bot_code' => '',
                    'url' => (string)($line['url'] ?? ''),
                    'ok' => false,
                    'ranges' => 0,
                    'error' => 'invalid source line: ' . (string)($line['reason'] ?? ''),
                ];
            }
        }
        $stored = 0;
        $fetchedAt = gmdate('Y-m-d H:i:s', (int)$this->dateTime->gmtTimestamp());
        foreach ($byBot as $botCode => $urls) {
            $results = [];
            $ranges = [];
            foreach ($broken[$botCode] ?? [] as $line) {
                $results[] = [
                    'url' => (string)($line['url'] ?? ''),
                    'ok' => false,
                    'ranges' => [],
                    'error' => 'invalid source line: ' . (string)($line['reason'] ?? '')
                        . '; the stored ranges of this bot are kept',
                ];
            }
            foreach ($urls as $url) {
                $result = $this->fetch($url);
                $results[] = $result;
                foreach ($result['ranges'] as $range) {
                    $ranges[] = [$range[0], $range[1], $range[2], $url];
                }
            }
            $allOk = !in_array(false, array_column($results, 'ok'), true);
            $tooWide = '';
            if ($allOk) {
                try {
                    // Several lists of one bot together must stay within the cap of a single list.
                    ListParser::assertCoverage(
                        IpMath::merge(array_map(static fn (array $r): array => [$r[0], $r[1], $r[2]], $ranges))
                    );
                } catch (\InvalidArgumentException $e) {
                    $allOk = false;
                    $tooWide = 'not stored: together the lists of this bot are too wide. ' . $e->getMessage();
                }
            }
            foreach ($results as $result) {
                $ok = $result['ok'] && $allOk;
                $error = $result['error'];
                if ($result['ok'] && !$allOk) {
                    $error = $tooWide !== '' ? $tooWide : 'not stored, because another list of this bot failed';
                }
                $lists[] = [
                    'bot_code' => (string)$botCode,
                    'url' => $result['url'],
                    'ok' => $ok,
                    'ranges' => count($result['ranges']),
                    'error' => $error,
                ];
            }
            if ($allOk && !$dryRun) {
                $this->rangeStore->replace((string)$botCode, $ranges, $fetchedAt);
                $stored++;
            }
        }
        if (!$dryRun) {
            if ($byBot !== []) {
                $this->rangeStore->purgeExcept(array_map('strval', array_keys($byBot)));
            }
            $this->rangeStore->rebuildCache();
        }

        $failed = count(array_filter($lists, static fn (array $list): bool => !$list['ok']));
        $message = sprintf('%d of %d list(s) fetched and parsed.', count($lists) - $failed, count($lists));
        if ($dryRun) {
            $message .= ' Dry run: nothing was stored.';
        } else {
            $message .= sprintf(' Ranges replaced for %d bot(s)', $stored);
            $message .= $failed > 0 ? '; failed bots keep their previous ranges.' : '.';
        }
        return ['enabled' => true, 'lists' => $lists, 'message' => $message];
    }

    /**
     * @inheritdoc
     */
    public function status(): array
    {
        return $this->rangeStore->status();
    }

    /**
     * Fetch and parse one list; never throws
     *
     * @param string $url
     * @return array{url: string, ok: bool, ranges: array, error: string}
     */
    private function fetch(string $url): array
    {
        $result = ['url' => $url, 'ok' => false, 'ranges' => [], 'error' => ''];
        if (!Config::isHttpsUrl($url)) {
            $result['error'] = 'only https:// URLs are fetched';
            return $result;
        }
        try {
            $body = $this->download($url);
            $parsed = $this->parser->parse($body);
            $result['ok'] = true;
            $result['ranges'] = $parsed['ranges'];
            if ($parsed['invalid'] > 0) {
                $invalid = (int)$parsed['invalid'];
                $result['error'] = sprintf('%d invalid entr%s skipped', $invalid, $invalid === 1 ? 'y' : 'ies');
            }
        } catch (\Throwable $e) {
            $result['error'] = mb_substr($e->getMessage(), 0, 300);
            $this->logger->warning(sprintf(
                'Panth AI Visibility: IP list %s was not refreshed: %s',
                $url,
                $result['error']
            ));
        }
        return $result;
    }

    /**
     * Body of a successful (2xx) HTTPS response of at most MAX_BYTES (up to MAX_REDIRECTS https:// hops)
     *
     * @param string $url
     * @return string
     * @throws \RuntimeException
     */
    private function download(string $url): string
    {
        $current = $url;
        for ($hop = 0;; $hop++) {
            $client = $this->request($current);
            $status = (int)$client->getStatus();
            if (!in_array($status, self::REDIRECT_STATUSES, true)) {
                break;
            }
            $location = self::header((array)$client->getHeaders(), 'Location');
            if ($location === '') {
                throw new \RuntimeException(sprintf('HTTP status %d without a Location header', $status));
            }
            if ($hop >= self::MAX_REDIRECTS) {
                throw new \RuntimeException(sprintf('more than %d redirects', self::MAX_REDIRECTS));
            }
            $next = self::resolve($current, $location);
            if ($next === null || !Config::isHttpsUrl($next)) {
                throw new \RuntimeException(sprintf(
                    'HTTP status %d redirects to %s; only https:// URLs are followed',
                    $status,
                    mb_substr($location, 0, 200)
                ));
            }
            $current = $next;
        }
        if ($status < 200 || $status > 299) {
            throw new \RuntimeException(sprintf('HTTP status %d', $status));
        }
        $body = (string)$client->getBody();
        if (strlen($body) > self::MAX_BYTES) {
            throw new \RuntimeException(sprintf('the list is larger than %d bytes', self::MAX_BYTES));
        }
        return $body;
    }

    /**
     * One GET request with redirects off, the timeout and the size cap
     *
     * @param string $url
     * @return \Magento\Framework\HTTP\ClientInterface
     */
    private function request(string $url)
    {
        $client = $this->clientFactory->create();
        $client->setTimeout(self::TIMEOUT_SECONDS);
        $client->addHeader('User-Agent', self::USER_AGENT);
        $client->setOptions([
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            // Redirects are followed by download(), see the class comment.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_MAXFILESIZE => self::MAX_BYTES,
            CURLOPT_NOPROGRESS => false,
            // Stops a response without Content-Length as soon as it grows past the cap.
            CURLOPT_PROGRESSFUNCTION => static function ($handle, $downloadTotal, $downloaded): int {
                return $downloadTotal > self::MAX_BYTES || $downloaded > self::MAX_BYTES ? 1 : 0;
            },
        ]);
        $client->get($url);
        return $client;
    }

    /**
     * Value of a response header, name case-insensitive ('' when missing)
     *
     * @param array $headers
     * @param string $name
     * @return string
     */
    private static function header(array $headers, string $name): string
    {
        foreach ($headers as $key => $value) {
            if (is_string($key) && strcasecmp(trim($key), $name) === 0) {
                return trim(is_array($value) ? (string)end($value) : (string)$value);
            }
        }
        return '';
    }

    /**
     * Absolute URL of a Location value relative to the URL that answered (null when it cannot be resolved)
     *
     * @param string $base
     * @param string $location
     * @return string|null
     */
    public static function resolve(string $base, string $location): ?string
    {
        $location = trim($location);
        if ($location === '' || preg_match('/[\x00-\x20\x7F]/', $location)) {
            return null;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location)) {
            return $location;
        }
        $parts = parse_url($base);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        if (str_starts_with($location, '//')) {
            return $parts['scheme'] . ':' . $location;
        }
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $path = (string)($parts['path'] ?? '/');
        $directory = substr($path, 0, (int)strrpos($path, '/') + 1);
        if (str_starts_with($location, '?')) {
            return $origin . $path . $location;
        }
        return $origin . ($directory === '' ? '/' : $directory) . $location;
    }
}
