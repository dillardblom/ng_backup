<?php

declare(strict_types=1);

namespace OCA\NgBackup\Tests\Unit\Repository;

use OCA\NgBackup\Backend\BackendException;
use OCA\NgBackup\Backend\IBackend;
use OCA\NgBackup\Backend\IUploadsAhead;
use OCA\NgBackup\Backend\LocalBackend;
use OCA\NgBackup\Crypto\KeyRing;
use OCA\NgBackup\Crypto\StreamCipher;
use OCA\NgBackup\Repository\BlobIndex;
use OCA\NgBackup\Repository\PackWriter;
use OCA\NgBackup\Tests\Unit\TempDirTrait;
use PHPUnit\Framework\TestCase;

class UploadsAheadTest extends TestCase {
	use TempDirTrait;

	private function writer(AheadBackend $backend, int $uploads, ?BlobIndex &$index = null): PackWriter {
		$cipher = new StreamCipher(KeyRing::generate());
		$index = new BlobIndex($backend, $cipher);
		$packs = new PackWriter($backend, $cipher, $index, 1000);
		$packs->setUploads($uploads);
		return $packs;
	}

	/** Five full packs: never more than $uploads in flight, a pack's index only after its upload. */
	public function testAtMostThatManyInFlightAndIndexAfterUpload(): void {
		foreach ([1, 2, 3] as $uploads) {
			$backend = new AheadBackend(new LocalBackend($this->tempDir()));
			$packs = $this->writer($backend, $uploads, $index);
			for ($i = 0; $i < 5; $i++) {
				$packs->add("blob$i", str_repeat('x', 1000), 1000, 0);
				$this->assertTrue($index->has("blob$i"), 'known at once, so a duplicate is not stored twice');
			}
			$packs->flush();
			$this->assertSame($uploads === 1 ? 0 : $uploads, $backend->maxInFlight, "uploads $uploads");
			$this->assertSame($uploads === 1 ? 5 : 0, $backend->puts);
			$this->assertSame([], $backend->indexBeforePack, 'an index written before its pack was uploaded');
			$this->assertSame(5, $index->packCount());
			$this->assertSame(0, $backend->inFlight(), 'flush() waits for every upload');
		}
	}

	public function testFailedUploadForgetsItsBlobsKeepsTheOthersAndStops(): void {
		$backend = new AheadBackend(new LocalBackend($this->tempDir()));
		$backend->failNth = 2;
		$packs = $this->writer($backend, 3, $index);
		$packs->add('a', str_repeat('a', 1000), 1000, 0);
		$packs->add('b', str_repeat('b', 1000), 1000, 0);
		try {
			$packs->add('c', str_repeat('c', 1000), 1000, 0); // the third in flight: waits for the first
			$packs->flush();
			$this->fail('the failed upload was not reported');
		} catch (BackendException) {
		}
		$this->assertTrue($index->has('a'));
		$this->assertFalse($index->has('b'), 'the blobs of the failed pack must be stored again');
		$this->assertTrue($index->has('c'), 'an upload that made it is kept');
		$this->assertSame(0, $backend->inFlight());
		$this->assertSame(2, $index->packCount());
	}

	/** An error elsewhere in the backup, or a lower limit: what was started is waited for and indexed. */
	public function testDrainAndALowerLimitSettleTheUploadsInFlight(): void {
		foreach (['drain', 'lower'] as $how) {
			$backend = new AheadBackend(new LocalBackend($this->tempDir()));
			$packs = $this->writer($backend, 4, $index);
			$packs->add('a', str_repeat('a', 1000), 1000, 0);
			$packs->add('b', str_repeat('b', 1000), 1000, 0);
			$this->assertSame(2, $backend->inFlight());
			$how === 'drain' ? $packs->drain() : $packs->setUploads(1);
			$this->assertSame(0, $backend->inFlight(), $how);
			$this->assertSame(2, $index->packCount(), $how);
		}
	}

	public function testOnALocationThatCannotUploadAheadOneAtATime(): void {
		$backend = new AheadBackend(new LocalBackend($this->tempDir()));
		$backend->can = false;
		$packs = $this->writer($backend, 4);
		for ($i = 0; $i < 3; $i++) {
			$packs->add("blob$i", str_repeat('x', 1000), 1000, 0);
		}
		$packs->flush();
		$this->assertSame(3, $backend->puts);
		$this->assertSame(0, $backend->maxInFlight);
	}
}

/** Holds started uploads until waited for; records the order of pack and index writes. */
final class AheadBackend implements IBackend, IUploadsAhead {
	public bool $can = true;
	public int $puts = 0;
	public int $maxInFlight = 0;
	public ?int $failNth = null;
	/** @var list<string> */
	public array $indexBeforePack = [];
	/** @var array<int, array{0:string, 1:string}> */
	private array $started = [];
	private int $n = 0;
	/** @var array<string, true> */
	private array $packsDone = [];

	public function __construct(
		private LocalBackend $inner,
	) {
	}

	public function inFlight(): int {
		return count($this->started);
	}

	public function canUploadAhead(): bool {
		return $this->can;
	}

	public function startPut(string $path, $stream): int {
		$this->started[++$this->n] = [$path, (string)stream_get_contents($stream)];
		fclose($stream);
		$this->maxInFlight = max($this->maxInFlight, count($this->started));
		return $this->n;
	}

	public function waitPut(int $handle): void {
		[$path, $data] = $this->started[$handle];
		unset($this->started[$handle]);
		if ($handle === $this->failNth) {
			throw new BackendException('Write failed for ' . $path);
		}
		$this->write($path, $data);
	}

	private function write(string $path, string $data): void {
		$s = fopen('php://memory', 'w+b');
		fwrite($s, $data);
		rewind($s);
		$this->inner->put($path, $s);
		if (str_starts_with($path, 'packs/')) {
			$this->packsDone[basename($path)] = true;
		}
	}

	public function put(string $path, $stream): void {
		if (str_starts_with($path, 'index/') && !isset($this->packsDone[basename($path)])) {
			$this->indexBeforePack[] = $path;
		}
		if (str_starts_with($path, 'packs/')) {
			$this->puts++;
		}
		$this->write($path, (string)stream_get_contents($stream));
		fclose($stream);
	}

	public function get(string $path) {
		return $this->inner->get($path);
	}

	public function getMany(array $paths): \Generator {
		return $this->inner->getMany($paths);
	}

	public function getRange(string $path, int $offset, int $length): string {
		return $this->inner->getRange($path, $offset, $length);
	}

	public function getRanges(array $ranges): \Generator {
		return $this->inner->getRanges($ranges);
	}

	public function exists(string $path): bool {
		return $this->inner->exists($path);
	}

	public function list(string $prefix): array {
		return $this->inner->list($prefix);
	}

	public function delete(string $path): void {
		$this->inner->delete($path);
	}

	public function move(string $from, string $to): void {
		$this->inner->move($from, $to);
	}

	public function listFiles(string $dir): array {
		return $this->inner->listFiles($dir);
	}
}
