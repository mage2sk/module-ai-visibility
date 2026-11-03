<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Simulator;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Panth\AiVisibility\Service\Simulator\TruthStore;
use PHPUnit\Framework\TestCase;

class TruthStoreTest extends TestCase
{
    /**
     * @var array<string, string> relative path => content
     */
    private array $files = [];

    /**
     * @var string[]
     */
    private array $deleted = [];

    private function store(): TruthStore
    {
        $directory = $this->createStub(WriteInterface::class);
        $directory->method('writeFile')->willReturnCallback(function (string $path, string $content): int {
            $this->files[$path] = $content;
            return strlen($content);
        });
        $directory->method('getAbsolutePath')->willReturnCallback(
            static fn(?string $path = null): string => '/srv/var/' . $path
        );
        $directory->method('isExist')->willReturnCallback(function (?string $path = null): bool {
            foreach (array_keys($this->files) as $file) {
                if (str_starts_with($file, (string) $path . '/')) {
                    return true;
                }
            }
            return false;
        });
        $directory->method('delete')->willReturnCallback(function (?string $path = null): bool {
            $this->deleted[] = (string) $path;
            $this->files = [];
            return true;
        });
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->expects($this->atLeastOnce())->method('getDirectoryWrite')
            ->with(DirectoryList::VAR_DIR)
            ->willReturn($directory);
        return new TruthStore($filesystem);
    }

    public function testSaveWritesOneJsonFilePerStoreUnderVar(): void
    {
        $store = $this->store();
        $path = $store->save(2, ['seed' => 5, 'hidden' => ['days' => ['2026-03-01' => ['hidden' => 7]]]]);
        $this->assertSame('/srv/var/panth_aiv_sim/truth_store_2.json', $path);
        $this->assertSame(['panth_aiv_sim/truth_store_2.json'], array_keys($this->files));
        $this->assertSame(
            ['format' => 1, 'seed' => 5, 'hidden' => ['days' => ['2026-03-01' => ['hidden' => 7]]]],
            json_decode($this->files['panth_aiv_sim/truth_store_2.json'], true)
        );
        $store->save(2, ['seed' => 6]);
        $this->assertCount(1, $this->files);
        $this->assertSame(6, json_decode($this->files['panth_aiv_sim/truth_store_2.json'], true)['seed']);
    }

    public function testClearRemovesTheDirectoryOnlyWhenItExists(): void
    {
        $store = $this->store();
        $this->assertFalse($store->clear());
        $this->assertSame([], $this->deleted);
        $store->save(1, []);
        $this->assertTrue($store->clear());
        $this->assertSame(['panth_aiv_sim'], $this->deleted);
    }

    public function testRelativePath(): void
    {
        $this->assertSame('panth_aiv_sim/truth_store_17.json', TruthStore::relativePath(17));
    }
}
