<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Repository;

use OCA\NgBackup\Backend\IBackend;
use OCA\NgBackup\Backend\IUploadsAhead;
use OCA\NgBackup\Crypto\StreamCipher;

/**
 * Collects encrypted blobs into a pack in memory and uploads it when full.
 *
 * Pack layout: blob* | encrypted header | uint32 big-endian header length
 * The header lists (id, offset, length, rawLength, flags) of every blob, so a pack can be
 * re-indexed from the pack alone. Each blob is encrypted separately with its id as associated
 * data, so single blobs can be fetched with a range read and cannot be swapped.
 *
 * One pack is held at a time (php://temp keeps it in memory up to the limit), unless the
 * location can upload ahead (IUploadsAhead, S3) and setUploads() allows more than one: then a
 * full pack's upload is started and the next pack is filled, until that many are in flight; the
 * writer then waits for the oldest, while all of them move. A pack only counts as stored (its
 * index written, see BlobIndex::addPack()) once its upload has finished; flush() waits for all.
 */
final class PackWriter {
	/** Most uploads in flight that setUploads() allows: each holds a pack in memory. */
	public const MAX_UPLOADS = 4;

	/** @var resource */
	private $buffer;
	private int $size = 0;
	/** @var list<array{id:string, offset:int, length:int, raw:int, flags:int}> */
	private array $entries = [];
	private int $uploads = 1;
	/** @var list<array{handle:int, packId:string, entries:list<array{id:string, offset:int, length:int, raw:int, flags:int}>, bytes:int}> oldest first */
	private array $inFlight = [];

	public function __construct(
		private IBackend $backend,
		private StreamCipher $cipher,
		private BlobIndex $index,
		private int $targetSize = 32 * 1048576,
		private ?int $maxBytes = null,
	) {
		$this->reset();
	}

	/** Uploads at once, 1 to MAX_UPLOADS; more than one only where the location can (IUploadsAhead). */
	public function setUploads(int $uploads): void {
		$this->uploads = max(1, min(self::MAX_UPLOADS, $uploads));
		while ($this->inFlight !== [] && count($this->inFlight) >= $this->uploads) {
			$this->finishOldest();
		}
	}

	/** Add a blob that is not yet in the repository. Returns the number of bytes added to the pack. */
	public function add(string $id, string $encrypted, int $rawLength, int $flags): int {
		fwrite($this->buffer, $encrypted);
		$this->entries[] = ['id' => $id, 'offset' => $this->size, 'length' => strlen($encrypted), 'raw' => $rawLength, 'flags' => $flags];
		$this->size += strlen($encrypted);
		// Make the blob known immediately, so a later duplicate in the same run is not stored twice.
		$this->index->addPending($id);
		if ($this->size >= $this->targetSize) {
			$this->seal();
		}
		return strlen($encrypted);
	}

	/** Add an already encrypted blob as-is (repacking: no decryption needed, the blob is bound to its id, not to a pack). */
	public function addRaw(string $id, string $encrypted, int $rawLength, int $flags): void {
		fwrite($this->buffer, $encrypted);
		$this->entries[] = ['id' => $id, 'offset' => $this->size, 'length' => strlen($encrypted), 'raw' => $rawLength, 'flags' => $flags];
		$this->size += strlen($encrypted);
		if ($this->size >= $this->targetSize) {
			$this->seal();
		}
	}

	/** Upload the current pack (if any), wait for every upload in flight, and record them in the index. */
	public function flush(): void {
		$this->seal();
		while ($this->inFlight !== []) {
			$this->finishOldest();
		}
	}

	/** Upload the current pack (if any): started only, where uploads in flight are allowed. */
	private function seal(): void {
		if ($this->entries === []) {
			return;
		}
		$inFlightBytes = array_sum(array_column($this->inFlight, 'bytes'));
		if ($this->maxBytes !== null && $this->index->storedBytes() + $inFlightBytes + $this->size > $this->maxBytes) {
			$this->index->dropPending(array_column($this->entries, 'id'));
			$this->reset();
			$this->drain();
			throw new QuotaExceededException(sprintf('Storage limit of this location reached (%.1f GiB): backup stopped',
				$this->maxBytes / 1073741824));
		}
		$packId = bin2hex(random_bytes(16));
		$header = $this->cipher->encryptString(json_encode($this->entries, JSON_THROW_ON_ERROR), 'pack-header:' . $packId);
		fwrite($this->buffer, $header . pack('N', strlen($header)));
		rewind($this->buffer);
		$path = 'packs/' . substr($packId, 0, 2) . '/' . $packId;
		$entries = $this->entries;
		$bytes = $this->size;
		$buffer = $this->buffer;
		unset($this->buffer); // the upload closes it
		$this->reset();
		$ahead = $this->uploads > 1 && $this->backend instanceof IUploadsAhead && $this->backend->canUploadAhead();
		try {
			if (!$ahead) {
				$this->backend->put($path, $buffer); // closes the buffer
				$this->index->addPack($packId, $entries);
				return;
			}
			/** @var IBackend&IUploadsAhead $backend */
			$backend = $this->backend;
			$handle = $backend->startPut($path, $buffer);
		} catch (\Throwable $e) {
			// The blobs of this pack are not durable: forget them, so a retry stores them again.
			$this->index->dropPending(array_column($entries, 'id'));
			$this->drain();
			throw $e;
		}
		$this->inFlight[] = ['handle' => $handle, 'packId' => $packId, 'entries' => $entries, 'bytes' => $bytes];
		while (count($this->inFlight) >= $this->uploads) {
			$this->finishOldest();
		}
	}

	/** Wait for the oldest upload in flight and record it; when it failed, the others are waited for too. */
	private function finishOldest(): void {
		$upload = array_shift($this->inFlight);
		if ($upload === null) {
			return;
		}
		try {
			/** @var IBackend&IUploadsAhead $backend */
			$backend = $this->backend;
			$backend->waitPut($upload['handle']);
			$this->index->addPack($upload['packId'], $upload['entries']);
		} catch (\Throwable $e) {
			$this->index->dropPending(array_column($upload['entries'], 'id'));
			$this->drain();
			throw $e;
		}
	}

	/**
	 * After a failure: wait for the other uploads in flight, keep those that made it (their
	 * blobs are stored and need not be uploaded again) and forget the rest.
	 */
	public function drain(): void {
		while (($upload = array_shift($this->inFlight)) !== null) {
			try {
				/** @var IBackend&IUploadsAhead $backend */
				$backend = $this->backend;
				$backend->waitPut($upload['handle']);
				$this->index->addPack($upload['packId'], $upload['entries']);
			} catch (\Throwable) {
				$this->index->dropPending(array_column($upload['entries'], 'id'));
			}
		}
	}

	public function pendingBytes(): int {
		return $this->size;
	}

	private function reset(): void {
		if (isset($this->buffer)) {
			fclose($this->buffer);
		}
		$this->buffer = fopen('php://temp/maxmemory:' . ($this->targetSize + 8 * 1048576), 'w+b');
		$this->size = 0;
		$this->entries = [];
	}
}
