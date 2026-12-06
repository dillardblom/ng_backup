<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Service;

use OCA\NgBackup\Db\Target;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;

/**
 * The folder listings of a restore point, kept in ng_backup's app data, so that browsing it in
 * the web interface does not read and decrypt the whole file list from the location again for
 * every folder that is opened. A restore point never changes, so a listing never goes stale.
 *
 * One gzip file per restore point: a header line, then one line per folder with its direct
 * children ("<folder as JSON>\t<children as JSON>"). Opening a folder reads the file up to its
 * line. Only the listings of the KEEP restore points built last are kept; the folder is left out of
 * backups (BackupService::excludes()).
 */
final class BrowseCache {
	public const FOLDER = 'browse';
	private const KEEP = 5;
	private const HEADER = "ngb-browse 1\n";
	/** Marker next to a listing's name: too big to build within the memory limit (see children()). */
	private const TOO_BIG = '.big';

	public function __construct(
		private IAppData $appData,
	) {
	}

	/**
	 * @param callable(): iterable<array{p:string, s:int, m:int, ...}> $entries the restore point's files
	 * @param callable(): iterable<array{0:string, 1:int}> $emptyDirs its empty folders
	 * @return list<array{name:string, type:string, size:int, mtime:int|null, files:int}>
	 */
	public function children(Target $target, string $snapshotId, string $dir, callable $entries, callable $emptyDirs): array {
		$name = sha1($target->getId() . '/' . $snapshotId) . '.gz';
		try {
			$folder = $this->folder();
			if ($folder->fileExists($name . self::TOO_BIG)) {
				return self::scan($dir, $entries, $emptyDirs);
			}
			$found = $folder->fileExists($name) ? $this->lookup($folder, $name, $dir) : null;
		} catch (\Throwable) {
			$folder = null; // no app data: browsing works, only without the cache
			$found = null;
		}
		if ($found !== null) {
			return $found;
		}
		try {
			return $this->build($folder, $name, $dir, $entries, $emptyDirs, self::budget());
		} catch (\OverflowException) {
			// Too many folders and files to hold within the memory limit: read the file list again for
			// every folder, as before this cache, and remember that for this restore point.
			try {
				$folder?->newFile($name . self::TOO_BIG, '');
			} catch (\Throwable) {
			}
			return self::scan($dir, $entries, $emptyDirs);
		}
	}

	/** Bytes the listings of one restore point may take while they are built: a third of what is left. */
	private static function budget(): int {
		$raw = strtolower(trim((string)ini_get('memory_limit')));
		if ($raw === '' || $raw === '-1') {
			return 512 << 20;
		}
		$limit = (int)$raw * match (substr($raw, -1)) {
			'g' => 1 << 30,
			'm' => 1 << 20,
			'k' => 1 << 10,
			default => 1,
		};
		return max(16 << 20, intdiv($limit - memory_get_usage(), 3));
	}

	/**
	 * The children of $dir, read from the whole file list without keeping more than them.
	 *
	 * @param callable(): iterable<array{p:string, s:int, m:int, ...}> $entries
	 * @param callable(): iterable<array{0:string, 1:int}> $emptyDirs
	 * @return list<array{name:string, type:string, size:int, mtime:int|null, files:int}>
	 */
	private static function scan(string $dir, callable $entries, callable $emptyDirs): array {
		$prefix = $dir === '' ? '' : $dir . '/';
		$children = [];
		foreach ($entries() as $e) {
			if ($prefix !== '' && !str_starts_with($e['p'], $prefix)) {
				continue;
			}
			$rest = substr($e['p'], strlen($prefix));
			$slash = strpos($rest, '/');
			$name = $slash === false ? $rest : substr($rest, 0, $slash);
			$c = $children[$name] ?? ['name' => $name, 'type' => $slash === false ? 'file' : 'dir', 'size' => 0, 'mtime' => null, 'files' => 0];
			$c['size'] += $e['s'];
			$c['files']++;
			if ($slash === false) {
				$c['mtime'] = $e['m'];
			}
			$children[$name] = $c;
		}
		foreach ($emptyDirs() as [$path]) {
			if ($prefix === '' || str_starts_with($path, $prefix)) {
				$name = explode('/', substr($path, strlen($prefix)), 2)[0];
				$children[$name] ??= ['name' => $name, 'type' => 'dir', 'size' => 0, 'mtime' => null, 'files' => 0];
			}
		}
		ksort($children, SORT_STRING);
		return array_values($children);
	}

	private function folder(): ISimpleFolder {
		try {
			return $this->appData->getFolder(self::FOLDER);
		} catch (NotFoundException) {
			return $this->appData->newFolder(self::FOLDER);
		}
	}

	/** @return list<array{name:string, type:string, size:int, mtime:int|null, files:int}>|null null: the file cannot be used */
	private function lookup(ISimpleFolder $folder, string $name, string $dir): ?array {
		try {
			$file = $folder->getFile($name);
			$fh = $file->read();
			if (!is_resource($fh)) {
				return null;
			}
			try {
				stream_filter_append($fh, 'zlib.inflate', STREAM_FILTER_READ, ['window' => 31]);
				if (fgets($fh) !== self::HEADER) {
					return null;
				}
				$key = json_encode($dir, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\t";
				while (($line = fgets($fh)) !== false) {
					if (str_starts_with($line, $key)) {
						return self::decode(substr($line, strlen($key)));
					}
				}
				return []; // not a folder in this restore point
			} finally {
				fclose($fh);
			}
		} catch (\Throwable) {
			return null; // damaged or half written: built again
		}
	}

	/** @return list<array{name:string, type:string, size:int, mtime:int|null, files:int}> */
	private static function decode(string $json): array {
		$out = [];
		/** @var list<array{0:string, 1:string, 2:int, 3:int|null, 4:int}> $rows */
		$rows = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
		foreach ($rows as [$n, $type, $size, $mtime, $files]) {
			$out[] = ['name' => $n, 'type' => $type, 'size' => $size, 'mtime' => $mtime, 'files' => $files];
		}
		return $out;
	}

	/**
	 * @param callable(): iterable<array{p:string, s:int, m:int, ...}> $entries
	 * @param callable(): iterable<array{0:string, 1:int}> $emptyDirs
	 * @return list<array{name:string, type:string, size:int, mtime:int|null, files:int}>
	 */
	private function build(?ISimpleFolder $folder, string $name, string $dir, callable $entries, callable $emptyDirs, int $budget): array {
		/** @var array<array-key, array<array-key, array{0:string, 1:string, 2:int, 3:int|null, 4:int}>> $tree folder names that are numbers become int keys */
		$tree = [];
		$start = memory_get_usage();
		$n = 0;
		foreach ($entries() as $e) {
			if (++$n % 4096 === 0 && memory_get_usage() - $start > $budget) {
				unset($tree);
				throw new \OverflowException('Too many files to list within the memory limit');
			}
			$parts = explode('/', $e['p']);
			$last = count($parts) - 1;
			$parent = '';
			foreach ($parts as $i => $part) {
				$isFile = $i === $last;
				$tree[$parent][$part] ??= [$part, $isFile ? 'file' : 'dir', 0, null, 0];
				$tree[$parent][$part][2] += $e['s'];
				$tree[$parent][$part][4]++;
				if ($isFile) {
					$tree[$parent][$part][3] = $e['m'];
				}
				$parent = $parent === '' ? $part : $parent . '/' . $part;
			}
		}
		foreach ($emptyDirs() as [$path]) {
			$parent = '';
			foreach (explode('/', $path) as $part) {
				$tree[$parent][$part] ??= [$part, 'dir', 0, null, 0];
				$parent = $parent === '' ? $part : $parent . '/' . $part;
				$tree[$parent] ??= [];
			}
		}
		$out = self::HEADER;
		$result = [];
		foreach ($tree as $parent => $children) {
			ksort($children, SORT_STRING);
			$rows = array_values($children);
			$out .= json_encode((string)$parent, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\t"
				. json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
			if ((string)$parent === $dir) {
				$result = self::decode((string)json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE));
			}
		}
		unset($tree);
		if ($folder === null) {
			return $result;
		}
		try {
			$gz = (string)gzencode($out, 6);
			if ($folder->fileExists($name)) {
				$folder->getFile($name)->putContent($gz); // a damaged one
			} else {
				$folder->newFile($name, $gz);
			}
			$this->trim($folder, $name);
		} catch (\Throwable) {
			// No room or no write access: browsing works, only without the cache.
		}
		return $result;
	}

	/** Keep the KEEP most recently written listings. */
	private function trim(ISimpleFolder $folder, string $keep): void {
		$files = $folder->getDirectoryListing();
		if (count($files) <= self::KEEP) {
			return;
		}
		usort($files, static fn ($a, $b) => $b->getMTime() <=> $a->getMTime());
		foreach (array_slice($files, self::KEEP) as $f) {
			if ($f->getName() !== $keep) {
				$f->delete();
			}
		}
	}
}
