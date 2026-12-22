<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Service;

/**
 * A stream filter that calls a function each time a part is read, and changes nothing: to keep a
 * lease alive while a single call (Nextcloud's putContent()) reads a large stream.
 */
final class RefreshOnRead extends \php_user_filter {
	private const NAME = 'ngb_backup.refresh_on_read';

	/** @param resource $stream */
	public static function attach($stream, callable $onRead): void {
		if (!in_array(self::NAME, stream_get_filters(), true)) {
			stream_filter_register(self::NAME, self::class);
		}
		stream_filter_append($stream, self::NAME, STREAM_FILTER_READ, $onRead);
	}

	/**
	 * @param resource $in
	 * @param resource $out
	 * @param int $consumed
	 */
	public function filter($in, $out, &$consumed, bool $closing): int {
		while ($bucket = stream_bucket_make_writeable($in)) {
			$consumed += $bucket->datalen;
			stream_bucket_append($out, $bucket);
		}
		if (is_callable($this->params)) {
			($this->params)();
		}
		return PSFS_PASS_ON;
	}
}
