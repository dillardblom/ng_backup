<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Backend;

/**
 * A backend that can have several uploads in flight at once (a backup over a long line, where
 * one upload at a time is bound by the round trip). PHP does one thing at a time: the uploads
 * started here move while the caller waits in waitPut(), all of them together.
 */
interface IUploadsAhead {
	/** Whether startPut() works on this backend now. */
	public function canUploadAhead(): bool;

	/**
	 * Start uploading $stream (seekable, at offset 0) to $path, as put() would. The stream is
	 * closed when the upload has finished, either way.
	 *
	 * @param resource $stream
	 * @return int a handle for waitPut()
	 */
	public function startPut(string $path, $stream): int;

	/**
	 * Wait until the upload $handle has finished; the others in flight move meanwhile.
	 *
	 * @throws BackendException when it failed
	 */
	public function waitPut(int $handle): void;
}
