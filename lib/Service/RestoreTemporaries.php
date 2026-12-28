<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Service;

use OCA\NgBackup\Repository\ITemporaryGuard;
use OCP\Lock\LockedException;

/**
 * The token of one restore run, as a lease: a restore into the same folder, of either kind, leaves
 * the temporaries with that token in their name alone when it cleans up. One lease per run, not
 * per file: a full restore of millions of files asks nothing more of the database for this. A lease
 * expires on its own when the process that holds it stops, so what a stopped run left behind is
 * cleaned up after TTL.
 *
 * A restore into a directory (KIND_DIRECTORY) also locks each temporary (Repository), and among
 * themselves restores into a directory go by that lock: it goes the moment a process stops, and a
 * restore that is run again right after a stop cleans up what the stopped one left. Only on a file
 * system without locks do they look at each other's lease.
 */
final class RestoreTemporaries implements ITemporaryGuard {
	/** A restore into a directory on this server's disk (occ, a full restore). */
	public const KIND_DIRECTORY = 'd';
	/** A restore through Nextcloud's Files API (the web interface, occ backup:restore into a user's files). */
	public const KIND_NEXTCLOUD = 'f';
	/** Seconds the lease lives without a refresh. */
	private const TTL = 900;
	private const PREFIX = 'restore-run/';

	private ?string $token = null;
	private ?string $leaseId = null;
	private int $refreshed = 0;

	public function __construct(
		private LeaseService $leases,
		private string $kind,
	) {
	}

	public function token(): string {
		if ($this->token === null) {
			// The leases of runs that were stopped are not taken again: their tokens are random.
			$this->leases->dropExpired(self::PREFIX);
			$token = '';
			for ($attempt = 0; ; $attempt++) {
				$token = bin2hex(random_bytes(4));
				try {
					$this->leaseId = $this->leases->acquire(self::lease($this->kind, $token), LeaseService::EXCLUSIVE, self::TTL);
					break;
				} catch (LockedException $e) {
					if ($attempt >= 2) {
						throw $e;
					}
				}
			}
			$this->token = $token;
			$this->refreshed = time();
		}
		return $this->token;
	}

	/** Touches the database at most once a minute. */
	public function refresh(): void {
		if ($this->leaseId === null || time() - $this->refreshed < 60) {
			return;
		}
		$this->leases->refresh($this->leaseId, self::TTL);
		$this->refreshed = time();
	}

	public function isHeld(string $name, bool $withoutFileLocks = false): bool {
		if (preg_match('/\.ngb-restore-([0-9a-f]{8})[0-9a-f]{4}$/', $name, $m) !== 1) {
			return false; // from a restore before 1.3.1, with no token: none of those runs is still going
		}
		if ($m[1] === $this->token) {
			return true;
		}
		$kinds = $this->kind === self::KIND_DIRECTORY && !$withoutFileLocks
			? [self::KIND_NEXTCLOUD]
			: [self::KIND_NEXTCLOUD, self::KIND_DIRECTORY];
		foreach ($kinds as $kind) {
			try {
				$this->leases->release($this->leases->acquire(self::lease($kind, $m[1]), LeaseService::EXCLUSIVE, 60));
			} catch (LockedException) {
				return true;
			}
		}
		return false;
	}

	/** At the end of the run. */
	public function close(): void {
		if ($this->leaseId !== null) {
			try {
				$this->leases->release($this->leaseId);
			} catch (\Throwable) {
				// it expires on its own
			}
		}
		$this->token = null;
		$this->leaseId = null;
	}

	/** Nextcloud's lock on a lease ("ng_backup/lease/<name>") must fit in 64 characters. */
	private static function lease(string $kind, string $token): string {
		return self::PREFIX . $kind . '/' . $token;
	}
}
