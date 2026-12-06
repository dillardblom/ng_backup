<?php

declare(strict_types=1);

namespace OCA\NgBackup\Tests\Unit\Service;

use OCA\NgBackup\Db\Target;
use OCA\NgBackup\Service\BrowseCache;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use PHPUnit\Framework\TestCase;

class BrowseCacheTest extends TestCase {
	/** @var array<string, array{0:string, 1:int}> name => content, mtime */
	private array $files = [];
	private int $clock = 1000;
	private int $reads = 0;

	private function cache(): BrowseCache {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('fileExists')->willReturnCallback(fn (string $n) => isset($this->files[$n]));
		$folder->method('getFile')->willReturnCallback(fn (string $n) => $this->file($n));
		$folder->method('newFile')->willReturnCallback(function (string $n, $content) {
			$this->files[$n] = [(string)$content, $this->clock++];
			return $this->file($n);
		});
		$folder->method('getDirectoryListing')->willReturnCallback(fn () => array_map(fn ($n) => $this->file((string)$n), array_keys($this->files)));
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturn($folder);
		return new BrowseCache($appData);
	}

	private function file(string $name): ISimpleFile {
		if (!isset($this->files[$name])) {
			throw new NotFoundException($name);
		}
		$f = $this->createMock(ISimpleFile::class);
		$f->method('getName')->willReturn($name);
		$f->method('getMTime')->willReturnCallback(fn () => $this->files[$name][1]);
		$f->method('read')->willReturnCallback(function () use ($name) {
			$fh = fopen('php://memory', 'w+b');
			fwrite($fh, $this->files[$name][0]);
			rewind($fh);
			return $fh;
		});
		$f->method('putContent')->willReturnCallback(function ($content) use ($name) {
			$this->files[$name] = [(string)$content, $this->clock++];
		});
		$f->method('delete')->willReturnCallback(function () use ($name) {
			unset($this->files[$name]);
		});
		return $f;
	}

	private function target(int $id): Target {
		$t = new Target();
		$t->setId($id);
		return $t;
	}

	private function entries(): callable {
		return function (): iterable {
			$this->reads++;
			yield ['p' => 'data/alice/files/a.txt', 's' => 10, 'm' => 111];
			yield ['p' => 'data/alice/files/Docs/b.txt', 's' => 20, 'm' => 222];
			yield ['p' => 'data/alice/files/Docs/c 😀.txt', 's' => 5, 'm' => 333];
			yield ['p' => 'config/config.php', 's' => 1, 'm' => 1];
		};
	}

	private static function emptyDirs(): callable {
		return static fn (): iterable => [['data/alice/files/Empty/Nested', 5]];
	}

	public function testListsChildrenWithTotalsAndReadsTheLocationOnce(): void {
		$cache = $this->cache();
		$files = $cache->children($this->target(1), 'snap', 'data/alice/files', $this->entries(), self::emptyDirs());
		$this->assertSame([
			['name' => 'Docs', 'type' => 'dir', 'size' => 25, 'mtime' => null, 'files' => 2],
			['name' => 'Empty', 'type' => 'dir', 'size' => 0, 'mtime' => null, 'files' => 0],
			['name' => 'a.txt', 'type' => 'file', 'size' => 10, 'mtime' => 111, 'files' => 1],
		], $files);
		$this->assertSame([['name' => 'config', 'type' => 'dir', 'size' => 1, 'mtime' => null, 'files' => 1],
			['name' => 'data', 'type' => 'dir', 'size' => 35, 'mtime' => null, 'files' => 3]],
			$cache->children($this->target(1), 'snap', '', $this->entries(), self::emptyDirs()));
		$this->assertSame([['name' => 'b.txt', 'type' => 'file', 'size' => 20, 'mtime' => 222, 'files' => 1], ['name' => 'c 😀.txt', 'type' => 'file', 'size' => 5, 'mtime' => 333, 'files' => 1]],
			$cache->children($this->target(1), 'snap', 'data/alice/files/Docs', $this->entries(), self::emptyDirs()));
		$this->assertSame([['name' => 'Nested', 'type' => 'dir', 'size' => 0, 'mtime' => null, 'files' => 0]],
			$cache->children($this->target(1), 'snap', 'data/alice/files/Empty', $this->entries(), self::emptyDirs()));
		$this->assertSame([], $cache->children($this->target(1), 'snap', 'data/nobody', $this->entries(), self::emptyDirs()));
		$this->assertSame(1, $this->reads, 'the location is read once per restore point');
	}

	public function testDamagedCacheIsBuiltAgain(): void {
		$cache = $this->cache();
		$cache->children($this->target(1), 'snap', 'data', $this->entries(), self::emptyDirs());
		foreach ($this->files as $n => $f) {
			$this->files[$n][0] = substr($f[0], 0, 20);
		}
		$this->assertCount(1, $cache->children($this->target(1), 'snap', 'data', $this->entries(), self::emptyDirs()));
		$this->assertSame(2, $this->reads);
	}

	/** Too many folders for the memory limit: listed from the file list each time, as before the cache. */
	public function testTooBigForTheMemoryLimitIsListedWithoutTheCache(): void {
		$cache = $this->cache();
		$many = function (): iterable {
			$this->reads++;
			for ($i = 0; $i < 200000; $i++) {
				yield ['p' => "data/alice/files/d$i/f.txt", 's' => 1, 'm' => $i];
			}
			yield ['p' => 'data/bob/files/x.txt', 's' => 7, 'm' => 9];
		};
		$old = ini_set('memory_limit', (string)(memory_get_usage() + (40 << 20)));
		try {
			$this->assertSame([['name' => 'alice', 'type' => 'dir', 'size' => 200000, 'mtime' => null, 'files' => 200000],
				['name' => 'bob', 'type' => 'dir', 'size' => 7, 'mtime' => null, 'files' => 1]],
				$cache->children($this->target(1), 'big', 'data', $many, self::emptyDirs()));
			$this->assertSame([['name' => 'x.txt', 'type' => 'file', 'size' => 7, 'mtime' => 9, 'files' => 1]],
				$cache->children($this->target(1), 'big', 'data/bob/files', $many, self::emptyDirs()));
		} finally {
			ini_set('memory_limit', (string)$old);
		}
		$this->assertSame([sha1('1/big') . '.gz.big'], array_keys($this->files), 'only the marker, no listing');
		$this->assertSame(3, $this->reads, 'one attempt to build, then each folder from the file list');
	}

	/** No app data (no room, no access): browsing works without the cache. */
	public function testWithoutAppDataListsWithoutTheCache(): void {
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willThrowException(new \RuntimeException('no app data'));
		$this->assertCount(3, (new BrowseCache($appData))->children($this->target(1), 'snap', 'data/alice/files', $this->entries(), self::emptyDirs()));
	}

	public function testKeepsTheLastFiveRestorePoints(): void {
		$cache = $this->cache();
		for ($i = 1; $i <= 7; $i++) {
			$cache->children($this->target(1), "snap$i", 'data', $this->entries(), self::emptyDirs());
		}
		$this->assertCount(5, $this->files);
		$this->assertArrayHasKey(sha1('1/snap7') . '.gz', $this->files);
		$this->assertArrayNotHasKey(sha1('1/snap1') . '.gz', $this->files);
		$this->assertArrayNotHasKey(sha1('1/snap2') . '.gz', $this->files);
	}
}
