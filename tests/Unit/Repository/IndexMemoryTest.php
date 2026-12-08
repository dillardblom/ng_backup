<?php

declare(strict_types=1);

namespace OCA\NgBackup\Tests\Unit\Repository;

use OCA\NgBackup\Backend\LocalBackend;
use OCA\NgBackup\Crypto\KeyRing;
use OCA\NgBackup\Crypto\StreamCipher;
use OCA\NgBackup\Repository\BlobIndex;
use OCA\NgBackup\Repository\IIndexCache;
use OCA\NgBackup\Repository\Repository;
use OCA\NgBackup\Tests\Unit\TempDirTrait;
use PHPUnit\Framework\TestCase;

/** Background jobs have 512 MB, for Nextcloud and everything else in the same cron run too (#38). */
class IndexMemoryTest extends TestCase {
	use TempDirTrait {
		tearDown as private removeTempDirs;
	}

	private const PACKS = 3000;
	private const PER_PACK = 100;

	protected function tearDown(): void {
		$this->removeTempDirs();
		gc_mem_caches(); // other tests set a memory limit from what is in use
	}

	public function testAnIndexOf300000BlobsOpensInLittleMemory(): void {
		if (!function_exists('memory_reset_peak_usage')) {
			$this->markTestSkipped('needs PHP 8.2');
		}
		$root = $this->tempDir();
		mkdir("$root/index");
		for ($p = 0; $p < self::PACKS; $p++) {
			touch("$root/index/" . md5("p$p"));
		}
		// rows as the database hands them out: made on request, not kept
		$cache = new class(self::PACKS, self::PER_PACK) implements IIndexCache {
			public function __construct(private int $packs, private int $perPack) {
			}
			public function packIds(string $r): array {
				return array_map(static fn (int $p): string => md5("p$p"), range(0, $this->packs - 1));
			}
			public function get(string $r, array $packIds): array {
				$rows = [];
				foreach ($packIds as $id) {
					for ($i = 0; $i < $this->perPack; $i++) {
						$rows[$id][] = ['id' => hash('sha256', "$id/$i"), 'offset' => $i * 300000, 'length' => 300000, 'raw' => 400000, 'flags' => 1];
					}
				}
				return $rows;
			}
			public function put(string $r, string $p, array $e): void {
			}
			public function putMany(string $r, array $packs): void {
			}
			public function replaceAll(string $r, iterable $packs): void {
			}
			public function remove(string $r, array $packIds): void {
			}
		};
		$index = new BlobIndex(new LocalBackend($root), new StreamCipher(KeyRing::generate()));
		$index->setCache($cache, 'r');
		gc_collect_cycles();
		$before = memory_get_usage();
		memory_reset_peak_usage();
		$index->load();
		$peak = memory_get_peak_usage() - $before;

		$this->assertSame(self::PACKS * self::PER_PACK, $index->count());
		$this->assertSame(0, $index->downloaded);
		$this->assertSame([md5('p7'), 5 * 300000, 300000, 400000, 1], $index->get(hash('sha256', md5('p7') . '/5')));
		$this->assertSame(self::PACKS * self::PER_PACK * 300000, $index->storedBytes());
		$this->assertLessThan(130 << 20, $peak, 'the index must stay compact, and be read in parts');
	}

	/** In whatever way the packs come in (cache, download), a blob in two packs is in the one listed last. */
	public function testABlobInTwoPacksIsInThePackListedLast(): void {
		$backend = new LocalBackend($this->tempDir());
		$cipher = new StreamCipher(KeyRing::generate());
		$blob = static fn (int $offset): array => ['id' => 'shared', 'offset' => $offset, 'length' => 10, 'raw' => 8, 'flags' => 0];
		$writer = new BlobIndex($backend, $cipher);
		$writer->addPack('pack2', [$blob(2)]);
		$writer->addPack('pack1', [$blob(1)]);
		$this->assertSame('pack1', $writer->get('shared')[0], 'written last');

		foreach ([[], ['pack1'], ['pack2'], ['pack1', 'pack2']] as $cached) {
			$cache = new ArrayIndexCache();
			foreach ($cached as $packId) {
				$cache->put('r', $packId, [$blob((int)substr($packId, 4))]);
			}
			$index = new BlobIndex($backend, $cipher);
			$index->setCache($cache, 'r');
			$index->load();
			$this->assertSame(2 - count($cached), $index->downloaded);
			$this->assertSame(['pack2', 2, 10, 8, 0], $index->get('shared'), 'cached: ' . implode(', ', $cached));
			$this->assertCount(2, $cache->data['r']);
		}
	}

	/** A restore that looks for a blob another server's cleanup moved: the cache is not what it needs. */
	public function testRefreshFindsAllNewPacksWhenTheCacheCannotBeWritten(): void {
		$backend = new LocalBackend($this->tempDir());
		$cipher = new StreamCipher(KeyRing::generate());
		$cache = new ArrayIndexCache();
		$index = new BlobIndex($backend, $cipher);
		$index->setCache($cache, 'r');
		$index->load();
		$other = new BlobIndex($backend, $cipher);
		for ($i = 0; $i < 300; $i++) {
			$other->addPack(sprintf('pack%03d', $i), [['id' => "blob$i", 'offset' => 0, 'length' => 1, 'raw' => 1, 'flags' => 0]]);
		}
		$cache->readOnly = true;
		try {
			$index->refresh();
			$this->fail('the cache error is not reported');
		} catch (\RuntimeException) {
		}
		$this->assertSame(300, $index->count());
		$this->assertSame('pack299', $index->get('blob299')[0]);
	}

	/** The last step of a backup: the catalog as another process left it, without a second index. */
	public function testReloadCatalogSeesWhatAnotherProcessWrote(): void {
		$backend = new LocalBackend($this->tempDir());
		$keys = KeyRing::generate();
		Repository::initWithKey($backend, $keys, $keys->wrap('pw'));
		$repo = Repository::openWithKey($backend, $keys);
		Repository::openWithKey($backend, $keys)->recordUserExport('users/alice/1');

		$repo->reloadCatalog()->recordUserExport('users/bob/2');

		$after = Repository::openWithKey($backend, $keys);
		$this->assertTrue($after->isRecordedUserExport('users/alice/1'));
		$this->assertTrue($after->isRecordedUserExport('users/bob/2'));
	}

	/** Each step in a cron run opens the repository: the one before must be gone by then. */
	public function testAClosedRepositoryLeavesMemoryAtOnce(): void {
		$backend = new LocalBackend($this->tempDir());
		$keys = KeyRing::generate();
		Repository::initWithKey($backend, $keys, $keys->wrap('pw'));
		$src = $this->tempDir();
		file_put_contents("$src/a", random_bytes(100000));
		gc_disable(); // reference counting alone must do it
		try {
			$repo = Repository::openWithKey($backend, $keys);
			$repo->backupDirectory($src);
			$repo->reloadCatalog();
			$index = \WeakReference::create((new \ReflectionProperty($repo, 'index'))->getValue($repo));
			unset($repo);
			$this->assertNull($index->get());
		} finally {
			gc_enable();
		}
	}
}
