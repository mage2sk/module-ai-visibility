<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\IpVerify;

use Panth\AiVisibility\Service\IpVerify\IpMath;
use Panth\AiVisibility\Service\IpVerify\ListParser;
use PHPUnit\Framework\TestCase;

/**
 * The _files/*.json fixtures are copies of the lists published by the bot operators (public data).
 */
class ListParserTest extends TestCase
{
    public function testGoogleStyleJsonWithBothFamilies(): void
    {
        $body = json_encode(['creationTime' => '2026-10-27T18:04:58', 'prefixes' => [
            ['ipv4Prefix' => '20.171.207.0/24'],
            ['ipv6Prefix' => '2600:1f28:365:8000::/56'],
            ['ipv4Prefix' => '52.230.152.0/24'],
        ]]);
        $result = (new ListParser())->parse((string)$body);

        $this->assertSame(0, $result['invalid']);
        $this->assertSame([
            '4 20.171.207.0 20.171.207.255',
            '4 52.230.152.0 52.230.152.255',
            '6 2600:1f28:365:8000:: 2600:1f28:365:80ff:ffff:ffff:ffff:ffff',
        ], self::readable($result['ranges']));
    }

    public function testCcbotFixtureMergesAdjacentBlocks(): void
    {
        // 5 published blocks: 18.97.14.80/29 (.80-.87) and 18.97.14.88/30 (.88-.91) are adjacent -> 4 ranges
        $result = (new ListParser())->parse(self::fixture('ccbot.json'));
        $this->assertSame(0, $result['invalid']);
        $this->assertSame([
            '4 3.41.188.32 3.41.188.39',
            '4 18.97.9.168 18.97.9.175',
            '4 18.97.14.80 18.97.14.91',
            '6 2600:1f28:365:8000:: 2600:1f28:365:80ff:ffff:ffff:ffff:ffff',
        ], self::readable($result['ranges']));
    }

    /**
     * @dataProvider fixtures
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('fixtures')]
    public function testEveryPublishedListParsesAndCoversEachOfItsBlocks(string $file): void
    {
        $body = self::fixture($file);
        $result = (new ListParser())->parse($body);
        $this->assertSame(0, $result['invalid'], $file . ' has no invalid entry');

        $published = json_decode($body, true)['prefixes'];
        $this->assertNotEmpty($result['ranges']);
        $this->assertLessThanOrEqual(count($published), count($result['ranges']));
        foreach ($published as $item) {
            $range = IpMath::cidrRange((string)($item['ipv4Prefix'] ?? $item['ipv6Prefix']));
            $this->assertTrue(self::covered($result['ranges'], $range[1]), $file . ' covers ' . json_encode($item));
            $this->assertTrue(self::covered($result['ranges'], $range[2]), $file . ' covers ' . json_encode($item));
        }
        // Ranges are sorted and disjoint (with a gap) within each family.
        $previous = null;
        foreach ($result['ranges'] as $range) {
            $this->assertLessThanOrEqual(0, strcmp($range[1], $range[2]));
            if ($previous !== null && $previous[0] === $range[0]) {
                $this->assertGreaterThan(0, strcmp($range[1], (string)IpMath::next($previous[2])));
            }
            $previous = $range;
        }
    }

    public static function fixtures(): array
    {
        $result = [];
        $names = ['applebot', 'ccbot', 'chatgpt-user', 'gptbot', 'perplexity-user', 'perplexitybot', 'searchbot'];
        foreach ($names as $name) {
            $result[$name] = [$name . '.json'];
        }
        return $result;
    }

    public function testPlainTextWithCommentsBlankLinesAndBareAddresses(): void
    {
        $body = "\xEF\xBB\xBF# Published crawler ranges\r\n"
            . "20.171.207.0/24   # main block\r\n"
            . "\r\n"
            . "   52.230.152.9\n"            // bare address = /32
            . "10.0.0.5/24\n"                // host bits cleared
            . "2600:1f28:365:8000::/56\n"
            . "not-an-address\n"
            . "1.2.3.0/33\n"
            . "#20.0.0.0/8 commented out\n";
        $result = (new ListParser())->parse($body);

        $this->assertSame(2, $result['invalid']);
        $this->assertSame([
            '4 10.0.0.0 10.0.0.255',
            '4 20.171.207.0 20.171.207.255',
            '4 52.230.152.9 52.230.152.9',
            '6 2600:1f28:365:8000:: 2600:1f28:365:80ff:ffff:ffff:ffff:ffff',
        ], self::readable($result['ranges']));
    }

    public function testOverlappingAndDuplicateBlocksAreMerged(): void
    {
        $body = "20.171.207.0/24\n20.171.207.128/25\n20.171.207.0/24\n20.171.208.0/24\n20.171.210.0/24\n";
        $result = (new ListParser())->parse($body);
        $this->assertSame(
            ['4 20.171.207.0 20.171.208.255', '4 20.171.210.0 20.171.210.255'],
            self::readable($result['ranges'])
        );
    }

    public function testBlocksWiderThanTheMinimumAreSkipped(): void
    {
        $body = "0.0.0.0/0\n17.0.0.0/7\n17.0.0.0/8\n::/0\n2600::/15\n2600::/16\n";
        $result = (new ListParser())->parse($body);
        // Skipped: /0, /7 (IPv4) and /0, /15 (IPv6)
        $this->assertSame(4, $result['invalid']);
        $this->assertSame(
            ['4 17.0.0.0 17.255.255.255', '6 2600:: 2600:ffff:ffff:ffff:ffff:ffff:ffff:ffff'],
            self::readable($result['ranges'])
        );
    }

    public function testOneSlashEightIsTheMostAListMayCover(): void
    {
        // one /8 exactly = 16,777,216 addresses: accepted
        $one = (new ListParser())->parse("17.0.0.0/8\n");
        $this->assertSame([4 => 16777216.0, 6 => 0.0], ListParser::coverage($one['ranges']));

        // a /8 plus one more address: rejected, the caller keeps its old ranges
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The list covers 16,777,217 IPv4 addresses');
        (new ListParser())->parse("17.0.0.0/8\n52.0.0.1\n");
    }

    public function testEveryValidSlashEightTogetherIsRejected(): void
    {
        $body = implode("\n", array_map(static fn (int $i): string => $i . '.0.0.0/8', range(1, 223)));
        $this->expectException(\InvalidArgumentException::class);
        (new ListParser())->parse($body);
    }

    public function testIpv6CoverageIsCappedAtOneSlashSixteen(): void
    {
        $this->assertSame(2 ** 112, ListParser::coverage((new ListParser())->parse("2600::/16\n")['ranges'])[6]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('IPv6');
        (new ListParser())->parse("2600::/16\n2a00::/16\n");
    }

    public function testCoverageOfSmallIpv6BlocksIsNotLostToRounding(): void
    {
        // two /64s far up the address space: 2 x 2^64 addresses
        $ranges = (new ListParser())->parse("2600:1f28:365:80b0::/64\nfd00::/64\n")['ranges'];
        $this->assertEqualsWithDelta(2 * 2 ** 64, ListParser::coverage($ranges)[6], 2 ** 20);
    }

    public function testJsonEntriesOfTheWrongShapeAreCountedInvalid(): void
    {
        $body = json_encode(['prefixes' => [
            ['ipv4Prefix' => '20.171.207.0/24'],
            ['ipv4Prefix' => 42],
            ['ipv6Prefix' => ['x']],
            ['service' => 'other'],
            'flat string',
            ['ipv4Prefix' => '20.171.207.0/40'],
        ]]);
        $result = (new ListParser())->parse((string)$body);
        $this->assertSame(5, $result['invalid']);
        $this->assertSame(['4 20.171.207.0 20.171.207.255'], self::readable($result['ranges']));
    }

    /**
     * @dataProvider unusableBodies
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unusableBodies')]
    public function testUnusableBodiesAreRejected(string $body, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        (new ListParser())->parse($body);
    }

    public static function unusableBodies(): array
    {
        return [
            'empty' => ['', 'empty'],
            'whitespace' => ["  \n\t ", 'empty'],
            'html error page' => ["<!DOCTYPE html>\n<html><body>Unavailable</body></html>", 'no valid IP range'],
            'broken json' => ['{"prefixes": [{"ipv4Prefix": "20.171.207.0/24"}', 'not valid JSON'],
            'json without prefixes' => ['{"ranges": ["20.171.207.0/24"]}', 'no "prefixes" array'],
            'json prefixes not a list' => ['{"prefixes": "20.171.207.0/24"}', 'no "prefixes" array'],
            'json array' => ['["20.171.207.0/24"]', 'no "prefixes" array'],
            'json empty prefixes' => ['{"prefixes": []}', 'no valid IP range (0 invalid entries)'],
            'only invalid entries' => ["0.0.0.0/0\nnope\n", 'no valid IP range (2 invalid entries)'],
            'only comments' => ["# nothing here\n# yet\n", 'no valid IP range'],
        ];
    }

    public function testTooManyEntriesAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('more than 50000 entries');
        (new ListParser())->parse(str_repeat("20.171.207.5\n", ListParser::MAX_ENTRIES + 1));
    }

    /**
     * Fixture body
     *
     * @param string $file
     * @return string
     */
    private static function fixture(string $file): string
    {
        return (string)file_get_contents(__DIR__ . '/_files/' . $file);
    }

    /**
     * Whether a packed address is inside one of the ranges
     *
     * @param array $ranges
     * @param string $packed
     * @return bool
     */
    private static function covered(array $ranges, string $packed): bool
    {
        foreach ($ranges as $range) {
            if (strlen($range[1]) === strlen($packed) && strcmp($range[1], $packed) <= 0
                && strcmp($packed, $range[2]) <= 0
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Ranges as "family from to" strings
     *
     * @param array $ranges
     * @return string[]
     */
    private static function readable(array $ranges): array
    {
        return array_map(
            static fn (array $r): string => $r[0] . ' ' . inet_ntop($r[1]) . ' ' . inet_ntop($r[2]),
            $ranges
        );
    }
}
