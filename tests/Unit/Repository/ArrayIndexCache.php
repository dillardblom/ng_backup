<?php

declare(strict_types=1);

namespace OCA\NgBackup\Tests\Unit\Repository;

use OCA\NgBackup\Repository\IIndexCache;

/** The index cache in an array instead of the database. */
final class ArrayIndexCache implements IIndexCache {
	/** @var array<string, array<string, array>> repository => pack => entries */
	public array $data = [];
	public bool $readOnly = false;
	public int $replaced = 0;

	public function packIds(string $r): array {
		return array_map('strval', array_keys($this->data[$r] ?? []));
	}

	public function get(string $r, array $packIds): array {
		return array_intersect_key($this->data[$r] ?? [], array_flip($packIds));
	}

	public function put(string $r, string $p, array $e): void {
		if ($this->readOnly) {
			throw new \RuntimeException('cannot execute INSERT in a read-only transaction');
		}
		$this->data[$r][$p] = $e;
	}

	public function putMany(string $r, array $packs): void {
		foreach ($packs as $p => $e) {
			$this->put($r, (string)$p, $e);
		}
	}

	public function replaceAll(string $r, iterable $packs): void {
		$this->replaced++;
		$this->data[$r] = [];
		foreach ($packs as $p => $e) {
			$this->put($r, $p, $e);
		}
	}

	public function remove(string $r, array $ps): void {
		foreach ($ps as $p) {
			unset($this->data[$r][$p]);
		}
	}
}
