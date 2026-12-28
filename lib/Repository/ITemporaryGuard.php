<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Repository;

/**
 * Tells restores apart that do not see each other's file locks: a restore into a directory (occ,
 * a full restore) and a restore through Nextcloud (the web interface) can write into the same
 * folder at the same time. Each run holds a token while it runs and puts it in the names of its
 * temporaries ("<name prefix>.ngb-restore-<8 hex token><4 hex>"); the cleanup of any restore
 * leaves the temporaries of a run that is still going alone.
 */
interface ITemporaryGuard {
	/** 8 hex digits, the same for the whole run; held from the first call until the run ends. */
	public function token(): string;

	/** Called often while the run works; keeps the token alive. */
	public function refresh(): void;

	/**
	 * Whether the run that made the temporary $name is still going and is one whose file locks a
	 * restore into a directory does not see: a restore through Nextcloud, or with $withoutFileLocks
	 * (the file system has none) any restore.
	 */
	public function isHeld(string $name, bool $withoutFileLocks = false): bool;
}
