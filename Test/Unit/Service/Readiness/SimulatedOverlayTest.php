<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Readiness;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Panth\AiVisibility\Service\Readiness\SimulatedOverlay;
use PHPUnit\Framework\TestCase;

class SimulatedOverlayTest extends TestCase
{
    /**
     * @var array<string, string> relative path => content
     */
    private array $files = [];

    public function testSelectionIsDeterministicAboutFortyPercentAndSeedDependent(): void
    {
        $ids = range(1, 2000);
        $first = SimulatedOverlay::select($ids, 1);
        $this->assertSame($first, SimulatedOverlay::select(array_reverse($ids), 1), 'order of the input does not matter');
        $this->assertGreaterThan(720, count($first));
        $this->assertLessThan(880, count($first));
        $this->assertNotSame($first, SimulatedOverlay::select($ids, 2));
        $sorted = $first;
        sort($sorted);
        $this->assertSame($sorted, $first);
        $this->assertSame([], SimulatedOverlay::select([0, -3], 1));
        // Chunking does not change membership: a product is picked by (seed, id) only.
        $this->assertSame(
            array_values(array_intersect($first, range(1, 100))),
            SimulatedOverlay::select(range(1, 100), 1)
        );
    }

    public function testSaveThenReadAndClear(): void
    {
        $overlay = $this->overlay();
        $overlay->save(2, 5, [9, 3, 3, 7]);
        $this->assertSame([3 => true, 7 => true, 9 => true], $overlay->products(2));
        $data = json_decode($this->files['panth_aiv_sim/sd_overlay_store_2.json'], true);
        $this->assertSame(['format' => 1, 'store' => 2, 'seed' => 5, 'feature' => 'sd_complete', 'products' => [3, 7, 9]], $data);

        // A fresh instance reads the file.
        $this->assertSame([3 => true, 7 => true, 9 => true], $this->overlay()->products(2));
        $this->assertSame([], $this->overlay()->products(1), 'no file for store 1');

        $overlay->clear(2);
        $this->assertSame([], $overlay->products(2));
        $this->assertArrayNotHasKey('panth_aiv_sim/sd_overlay_store_2.json', $this->files);
    }

    public function testInvalidOrForeignFilesAreIgnored(): void
    {
        $this->files['panth_aiv_sim/sd_overlay_store_1.json'] = '{"store": 4, "products": [1, 2]}';
        $this->files['panth_aiv_sim/sd_overlay_store_3.json'] = 'not json';
        $this->assertSame([], $this->overlay()->products(1));
        $this->assertSame([], $this->overlay()->products(3));
    }

    private function overlay(): SimulatedOverlay
    {
        $directory = $this->createStub(WriteInterface::class);
        $directory->method('writeFile')->willReturnCallback(function (string $path, string $content): int {
            $this->files[$path] = $content;
            return strlen($content);
        });
        $directory->method('isExist')->willReturnCallback(
            fn(?string $path = null): bool => isset($this->files[(string) $path])
        );
        $directory->method('readFile')->willReturnCallback(
            fn(string $path): string => $this->files[$path] ?? ''
        );
        $directory->method('delete')->willReturnCallback(function (?string $path = null): bool {
            unset($this->files[(string) $path]);
            return true;
        });
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturnCallback(
            static fn(string $code) => $code === DirectoryList::VAR_DIR ? $directory : null
        );
        $filesystem->method('getDirectoryRead')->willReturn($directory);
        return new SimulatedOverlay($filesystem);
    }
}
