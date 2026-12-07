<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Db;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\DBAL\Types\BinaryType;
use Doctrine\DBAL\Types\BlobType;
use OCA\NgBackup\Repository\Repository;

/**
 * Logical database dump and restore through the Nextcloud database connection: no pg_dump,
 * mysqldump or extra PHP extensions.
 *
 * - All tables with the Nextcloud prefix are dumped inside one REPEATABLE READ, read-only
 *   transaction, so the dump is consistent without maintenance mode.
 * - Rows are read in primary-key order with keyset pagination (pdo_pgsql buffers whole result
 *   sets, so a single big SELECT would not stream).
 * - Each table becomes its own blob stream of JSON lines: a header line, then one JSON array per
 *   row. A table that did not change produces the same blobs and costs nothing in the next run.
 * - The structure of each table (columns, types, primary key, indexes) is recorded in the manifest,
 *   so a restore can create a table that does not exist on the new instance, for example one left
 *   behind by an app that was removed long ago. Tables that exist keep the structure the new
 *   instance's migrations gave them.
 * - Foreign keys are not checked while rows are loaded (tables are restored in name order, not in
 *   dependency order), and are checked again before the restore commits.
 *
 * Phase 0 uses the Doctrine connection behind IDBConnection (private API) for schema
 * introspection; to be replaced by information_schema queries or a public API.
 */
final class DbDumper {
	private const BATCH = 2000;
	/** Rows per INSERT on restore; keeps the number of bound parameters well below database limits. */
	private const INSERT_ROWS = 100;
	/** Tables without a primary key are read in one query; refuse that above this size. */
	private const MAX_ROWS_WITHOUT_PK = 50000;

	public function __construct(
		private Connection $db,
		private string $prefix,
	) {
	}

	/**
	 * Dump everything in one go (one transaction, fully consistent).
	 *
	 * @return array{tables: array<string, array{blobs: list<string>, rows: int, bytes: int, sha256: string}>, sequences: array, provider: string, consistent: bool}
	 */
	public function dump(Repository $repo, array &$stats): array {
		$state = $this->startDump();
		while (!$state['done']) {
			$state = $this->dumpStep($repo, $state, PHP_FLOAT_MAX, $stats);
		}
		return $this->manifest($state);
	}

	/** State for a resumable dump (see dumpStep()). */
	public function startDump(): array {
		$tables = array_values(array_filter($this->db->createSchemaManager()->listTableNames(), fn (string $t) => str_starts_with($t, $this->prefix)));
		sort($tables);
		return ['tables' => $tables, 'i' => 0, 'after' => null, 'segments' => [], 'rows' => 0, 'bytes' => 0, 'hash' => null,
			'result' => [], 'sequences' => [], 'steps' => 0, 'done' => false];
	}

	/**
	 * Dump tables until $deadline, inside one REPEATABLE READ transaction for this step. A table
	 * that does not fit is resumed in the next step at the last primary key written. If the whole
	 * dump fits in one step it is fully consistent; otherwise each step is consistent on its own
	 * ('consistent' => false in the manifest).
	 */
	public function dumpStep(Repository $repo, array $state, float $deadline, array &$stats): array {
		$state['steps']++;
		$sm = $this->db->createSchemaManager();
		// A pack that fills up during the dump is uploaded right away; its index cache row must
		// wait until the read-only transaction is over.
		$repo->holdIndexCache();
		try {
			$this->db->setTransactionIsolation(TransactionIsolationLevel::REPEATABLE_READ);
			$this->db->beginTransaction();
			try {
				if ($this->db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform) {
					$this->db->executeStatement('SET TRANSACTION READ ONLY');
				}
				while ($state['i'] < count($state['tables'])) {
					$table = $state['tables'][$state['i']];
					$schema = $sm->introspectTable($table);
					$writer = $repo->blobWriter($stats);
					$hash = $state['hash'] !== null ? unserialize(base64_decode($state['hash']), ['allowed_classes' => [\HashContext::class]]) : hash_init('sha256');
					if ($state['after'] === null && $state['segments'] === []) {
						$writer->write($this->header($schema) . "\n");
					}
					$complete = true;
					foreach ($this->rowLines($schema, $state['after']) as [$key, $line]) {
						$writer->write($line . "\n");
						hash_update($hash, $line . "\n");
						$state['rows']++;
						$state['after'] = $key;
						if (microtime(true) >= $deadline) {
							$complete = false;
							break;
						}
					}
					$state['segments'][] = $writer->finish();
					$state['bytes'] += $writer->bytes();
					if (!$complete) {
						$state['hash'] = base64_encode(serialize($hash));
						break;
					}
					$state['result'][$table] = ['blobs' => array_merge(...$state['segments']), 'rows' => $state['rows'],
						'bytes' => $state['bytes'], 'sha256' => hash_final($hash), 'schema' => self::structure($schema)];
					$state = array_merge($state, ['i' => $state['i'] + 1, 'after' => null, 'segments' => [], 'rows' => 0, 'bytes' => 0, 'hash' => null]);
					if (microtime(true) >= $deadline && $state['i'] < count($state['tables'])) {
						break;
					}
				}
				if ($state['i'] >= count($state['tables'])) {
					$state['sequences'] = $this->sequenceStates($state['tables']);
					$state['done'] = true;
				}
			} finally {
				$this->db->rollBack();
			}
		} finally {
			$repo->releaseIndexCache();
		}
		$repo->flushPacks();
		return $state;
	}

	public function manifest(array $state): array {
		return ['tables' => $state['result'], 'sequences' => $state['sequences'],
			'provider' => get_class($this->db->getDatabasePlatform()), 'consistent' => $state['steps'] === 1];
	}

	/**
	 * Replace the contents of every table in the dump. Tables that exist but are not in the dump
	 * are left alone (e.g. a newer app); the caller decides whether that is acceptable.
	 *
	 * @param array{tables: array<string, array{blobs: list<string>, rows: int, sha256: string, schema?: array}>, sequences?: array} $manifest
	 */
	public function restore(Repository $repo, array $manifest, ?array &$report = null, ?callable $heartbeat = null, bool $skipMissing = false): int {
		$report = ['skipped' => [], 'restored' => [], 'created' => [], 'missing' => []];
		$source = self::dumpPrefix($manifest);
		if ($source !== null && $source !== $this->prefix) {
			// Every table would look missing and be created under the old prefix, unused.
			throw new \RuntimeException("The backup's tables use the prefix '$source', this installation '{$this->prefix}'. Install Nextcloud again with 'dbtableprefix' => '$source' in config/config.php before occ maintenance:install, and restore again.");
		}
		$missing = $this->missingTables($manifest);
		$unknown = array_values(array_filter($missing, fn (string $t) => !isset($manifest['tables'][$t]['schema'])));
		if ($unknown !== [] && !$skipMissing) {
			throw new \RuntimeException(self::describeMissing($unknown, $this->prefix));
		}
		// Tables the backup knows the structure of are created first (DDL is not transactional
		// everywhere); tables it does not know are left out, as asked.
		try {
			foreach ($missing as $table) {
				if (isset($manifest['tables'][$table]['schema'])) {
					$report['created'][] = $table; // first: creating it can stop halfway (its indexes)
					$this->db->createSchemaManager()->createTable(self::tableFromStructure($table, $manifest['tables'][$table]['schema'], $this->tableOptions()));
				} else {
					$report['missing'][] = $table;
				}
			}
		} catch (\Throwable $e) {
			$this->dropCreatedTables($report);
			throw $e;
		}
		$total = 0;
		$foreignKeys = [];
		try {
			$this->db->beginTransaction();
		} catch (\Throwable $e) {
			$this->dropCreatedTables($report);
			throw $e;
		}
		try {
			$foreignKeys = $this->suspendForeignKeys(); // first: on SQLite it also takes the write lock
			foreach ($manifest['tables'] as $table => $info) {
				if (in_array($table, $report['missing'], true)) {
					continue;
				}
				// Unchanged since the backup: leave it alone (much faster than delete + insert).
				$live = $this->checksum($table);
				if ($live['rows'] === $info['rows'] && hash_equals($info['sha256'], $live['sha256'])) {
					$report['skipped'][] = $table;
					continue;
				}
				$this->db->executeStatement('DELETE FROM ' . $this->db->quoteIdentifier($table));
				$columns = [];
				$binary = [];
				$batch = [];
				foreach (self::rows($repo, $info) as [$columns, $binary, $row]) {
					$batch[] = $row;
					if (count($batch) >= self::INSERT_ROWS) {
						$total += $this->insertBatch($table, $columns, $batch, $binary);
						$batch = [];
						if ($heartbeat !== null) {
							$heartbeat();
						}
					}
				}
				if ($batch !== []) {
					$total += $this->insertBatch($table, $columns, $batch, $binary);
				}
				$report['restored'][] = $table;
			}
			// unchanged tables too: a restore that stopped earlier may have left their counters at 1
			$this->restoreSequences($manifest['sequences'] ?? [], $report['missing'], array_merge($report['restored'], $report['skipped']));
			$this->resumeForeignKeys($foreignKeys);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			// PostgreSQL rolls the dropped foreign keys back with the transaction; MySQL's session
			// switch must be turned on again by hand.
			if (in_array('SET FOREIGN_KEY_CHECKS = 1', $foreignKeys, true)) {
				$this->db->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
			}
			$this->dropCreatedTables($report);
			throw $e;
		}
		// Committed. Foreign keys of the tables created above, now their rows are in. Not inside the
		// transaction: MySQL commits on DDL. A failure is reported, not fatal: the data is restored
		// either way, and the created tables stay.
		foreach ($report['created'] as $table) {
			$structure = $manifest['tables'][$table]['schema'] ?? [];
			foreach ($structure['foreignKeys'] ?? [] as $fk) {
				try {
					$this->db->createSchemaManager()->createForeignKey(
						new \Doctrine\DBAL\Schema\ForeignKeyConstraint($fk['columns'], $fk['table'], $fk['foreign'], $fk['name'], $fk['options'] ?? []),
						$table);
				} catch (\Throwable $e) {
					$report['foreignKeyErrors'][] = $table . '.' . $fk['name'] . ': ' . $e->getMessage();
				}
			}
		}
		return $total;
	}

	/**
	 * The rows of one table in a dump, decoded: binary columns and text that was not valid UTF-8
	 * as their raw bytes, numbers as strings, NULL as null.
	 *
	 * @param array{blobs: list<string>, ...} $info the table's entry in the manifest
	 * @return \Generator<int, array{0: list<string>, 1: array<string, int>, 2: list<mixed>}> columns, binary columns (as keys), row
	 */
	public static function rows(Repository $repo, array $info): \Generator {
		$columns = null;
		$binary = [];
		foreach ($repo->readLines($info['blobs']) as $line) {
			if ($line === '') {
				continue;
			}
			$data = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
			if ($columns === null) {
				/** @var list<string> $columns */
				$columns = $data['columns'];
				$binary = array_flip($data['binary']);
				continue;
			}
			$row = [];
			foreach ($columns as $i => $col) {
				$value = $data[$i];
				if (is_array($value) && isset($value['$b'])) {
					$value = base64_decode($value['$b'], true); // text that was not valid UTF-8
				}
				$row[] = ($value !== null && isset($binary[$col])) ? base64_decode($value, true) : $value;
			}
			yield [$columns, $binary, $row];
		}
	}

	/**
	 * The columns of one table in a dump (its header line), without reading its rows.
	 *
	 * @param array{blobs: list<string>, ...} $info
	 * @return list<string>
	 */
	public static function columns(Repository $repo, array $info): array {
		foreach ($repo->readLines($info['blobs']) as $line) {
			if ($line !== '') {
				return json_decode($line, true, 512, JSON_THROW_ON_ERROR)['columns'];
			}
		}
		return [];
	}

	/**
	 * Put back the rows of some tables on a running installation (occ backup:restore:db), in one
	 * transaction: the rows that match $where are deleted and the dump's rows that match it are
	 * inserted; other rows stay. Without $where, the whole table becomes as in the dump.
	 *
	 * - $keep: per table, rows that are never touched, as [column, value] (NG Backup's own app
	 *   settings: they describe the location this restore reads from).
	 * - Foreign keys are suspended and checked again before the commit, as in restore().
	 * - Counters (PostgreSQL) never go back: they go after the data at most, so ids handed out
	 *   since the backup are not handed out twice.
	 *
	 * @param array<string, array{blobs: list<string>, ...}> $tables manifest entries of the tables to restore; they must exist here
	 * @param array<string, string> $where column => value, all must match
	 * @param array<string, array{0: string, 1: string}> $keep
	 * @return array<string, array{deleted: int, inserted: int}>
	 */
	public function restoreRows(Repository $repo, array $tables, array $where = [], array $keep = [], ?callable $heartbeat = null): array {
		$report = [];
		$this->db->beginTransaction();
		$foreignKeys = [];
		try {
			$foreignKeys = $this->suspendForeignKeys();
			foreach ($tables as $table => $info) {
				$deleted = $where === []
					? $this->deleteAllBut($table, $keep[$table] ?? null)
					: $this->deleteMatching($table, $where, $keep[$table] ?? null, $heartbeat);
				$inserted = 0;
				$read = 0;
				$batch = [];
				$columns = [];
				$binary = [];
				foreach (self::rows($repo, $info) as [$columns, $binary, $row]) {
					if (++$read % 1000 === 0 && $heartbeat !== null) {
						$heartbeat(); // also while no row matches
					}
					if (!self::matches($columns, $row, $where, $keep[$table] ?? null)) {
						continue;
					}
					$batch[] = $row;
					if (count($batch) >= self::INSERT_ROWS) {
						$inserted += $this->insertBatch($table, $columns, $batch, $binary);
						$batch = [];
					}
				}
				if ($batch !== []) {
					$inserted += $this->insertBatch($table, $columns, $batch, $binary);
				}
				$report[$table] = ['deleted' => $deleted, 'inserted' => $inserted];
			}
			$this->restoreSequences([], [], array_keys($tables));
			$this->resumeForeignKeys($foreignKeys);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			if (in_array('SET FOREIGN_KEY_CHECKS = 1', $foreignKeys, true)) {
				$this->db->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
			}
			throw $e;
		}
		return $report;
	}

	/** @param array{0: string, 1: string}|null $keep */
	private function deleteAllBut(string $table, ?array $keep): int {
		$q = fn (string $i): string => $this->db->quoteIdentifier($i);
		if ($keep === null) {
			return $this->db->executeStatement('DELETE FROM ' . $q($table));
		}
		return $this->db->executeStatement('DELETE FROM ' . $q($table) . ' WHERE ' . $q($keep[0]) . ' IS NULL OR ' . $q($keep[0]) . ' <> ?', [$keep[1]]);
	}

	/**
	 * Delete the rows that match $where exactly, by the same rule as matches() (the rows put back
	 * after it). SQL's = is looser on MySQL (case, trailing spaces, accents) and SQLite (01 = 1),
	 * so the rows it finds are checked here once more, and deleted by their primary key. Read in
	 * batches in primary-key order: a selection can be millions of rows.
	 *
	 * @param array<string, string> $where
	 * @param array{0: string, 1: string}|null $keep
	 */
	private function deleteMatching(string $table, array $where, ?array $keep, ?callable $heartbeat = null): int {
		$q = fn (string $i): string => $this->db->quoteIdentifier($i);
		$pk = $this->db->createSchemaManager()->introspectTable($table)->getPrimaryKey()?->getColumns() ?? [];
		if ($pk === []) {
			throw new \RuntimeException("$table has no primary key: --where cannot be used on it");
		}
		$columns = array_values(array_unique(array_merge($pk, array_keys($where), $keep === null ? [] : [$keep[0]])));
		$conditions = [];
		$params = [];
		foreach ($where as $col => $value) {
			$conditions[] = $q($col) . ' = ?';
			$params[] = $value;
		}
		$keys = implode(', ', array_map($q, $pk));
		$select = 'SELECT ' . implode(', ', array_map($q, $columns)) . ' FROM ' . $q($table) . ' WHERE ' . implode(' AND ', $conditions);
		$after = ' AND (' . $keys . ') > (' . implode(', ', array_fill(0, count($pk), '?')) . ')';
		$order = ' ORDER BY ' . $keys . ' LIMIT ' . self::BATCH;
		$delete = 'DELETE FROM ' . $q($table) . ' WHERE ' . implode(' AND ', array_map(fn (string $c): string => $q($c) . ' = ?', $pk));
		$at = array_flip($columns);
		$deleted = 0;
		$last = [];
		do {
			$rows = $this->db->fetchAllNumeric($select . ($last === [] ? '' : $after) . $order, array_merge($params, $last));
			foreach ($rows as $row) {
				$row = array_values(array_map(fn (mixed $v): mixed => is_resource($v) ? stream_get_contents($v) : $v, $row));
				$last = array_map(fn (string $c): mixed => $row[$at[$c]], $pk);
				if (self::matches($columns, $row, $where, $keep)) {
					$deleted += (int)$this->db->executeStatement($delete, $last);
				}
			}
			if ($heartbeat !== null) {
				$heartbeat();
			}
		} while (count($rows) === self::BATCH);
		return $deleted;
	}

	/**
	 * Whether a row of the dump is one to restore: every column in $where has that value (as
	 * text), and it is not a row to keep.
	 *
	 * @param list<string> $columns
	 * @param list<mixed> $row
	 * @param array<string, string> $where
	 * @param array{0: string, 1: string}|null $keep
	 */
	public static function matches(array $columns, array $row, array $where, ?array $keep = null): bool {
		$at = array_flip($columns);
		$value = static function (string $col) use ($at, $row): mixed {
			$i = $at[$col] ?? null;
			return $i === null ? null : ($row[$i] ?? null);
		};
		foreach ($where as $col => $wanted) {
			$have = $value($col);
			if ($have === null || (string)self::scalar($have) !== $wanted) {
				return false;
			}
		}
		return $keep === null || $value($keep[0]) !== $keep[1];
	}

	/**
	 * A value from the driver as the dump has it: drivers differ in returning numbers and booleans
	 * as such or as text. A float in its shortest exact form (var_export, serialize_precision),
	 * not the lossy 14 digits of a (string) cast.
	 */
	private static function scalar(mixed $value): mixed {
		return match (true) {
			is_float($value) => var_export($value, true),
			is_bool($value) => $value ? '1' : '0',
			is_int($value) => (string)$value,
			default => $value,
		};
	}

	/** @return list<string> the columns of a table here */
	public function liveColumns(string $table): array {
		$names = [];
		foreach ($this->db->createSchemaManager()->introspectTable($table)->getColumns() as $column) {
			$names[] = $column->getName();
		}
		return $names;
	}

	/**
	 * The restore did not go through: a rollback does not undo CREATE TABLE everywhere. Left behind,
	 * the empty tables of an app would stop that app's installation later ("table already exists").
	 *
	 * @param array{created: list<string>, ...} $report
	 */
	private function dropCreatedTables(array &$report): void {
		foreach ($report['created'] as $table) {
			try {
				$this->db->createSchemaManager()->dropTable($table);
			} catch (\Throwable) {
				// the error that brought us here is the one to report; a run again uses the table
			}
		}
		$report['created'] = [];
	}

	/**
	 * The table prefix of the instance the dump was made on (from its appconfig table), or null
	 * when the dump has none.
	 *
	 */
	public static function dumpPrefix(array $manifest): ?string {
		/** @var list<string> $tables table names */
		$tables = array_keys($manifest['tables'] ?? []);
		foreach ($tables as $name) {
			if (str_ends_with($name, 'appconfig') && !str_ends_with($name, '_ex_appconfig')) {
				return substr($name, 0, -strlen('appconfig'));
			}
		}
		return null;
	}

	/**
	 * Tables in the dump that do not exist on this instance.
	 *
	 * @return list<string>
	 */
	public function missingTables(array $manifest): array {
		$existing = array_flip($this->db->createSchemaManager()->listTableNames());
		return array_values(array_filter(array_keys($manifest['tables']), fn (string $t) => !isset($existing[$t])));
	}

	/** One message for all missing tables of an older backup, grouped by the app they probably belong to. */
	public static function describeMissing(array $tables, string $prefix): string {
		$groups = [];
		foreach ($tables as $t) {
			$name = substr($t, strlen($prefix));
			$groups[explode('_', $name, 2)[0]][] = $t;
		}
		$lines = [];
		foreach ($groups as $app => $list) {
			$lines[] = '- ' . $app . ': ' . implode(', ', $list);
		}
		return "These tables from the backup do not exist here, and this backup does not record their structure (made before 1.0.0-rc.2):\n"
			. implode("\n", $lines)
			. "\nInstall the apps they belong to (often apps that were removed or switched off long ago) and run the restore again, or leave these tables out with --skip-missing-tables.";
	}

	/**
	 * Portable description of a table: enough to create it again, also on another database type.
	 *
	 * @return array{columns: list<array<string, mixed>>, pk: list<string>, indexes: list<array{name: string, columns: list<string>, unique: bool}>}
	 */
	private static function structure(\Doctrine\DBAL\Schema\Table $table): array {
		$columns = [];
		foreach ($table->getColumns() as $c) {
			$columns[] = ['name' => $c->getName(), 'type' => \Doctrine\DBAL\Types\Type::lookupName($c->getType()),
				'length' => $c->getLength(), 'precision' => $c->getPrecision(), 'scale' => $c->getScale(),
				'unsigned' => $c->getUnsigned(), 'fixed' => $c->getFixed(), 'notnull' => $c->getNotnull(),
				'default' => $c->getDefault(), 'autoincrement' => $c->getAutoincrement()];
		}
		$indexes = [];
		foreach ($table->getIndexes() as $i) {
			if (!$i->isPrimary()) {
				// options holds the prefix lengths MySQL needs for indexes on long text columns
				$indexes[] = ['name' => $i->getName(), 'columns' => array_values($i->getColumns()), 'unique' => $i->isUnique(),
					'flags' => array_values($i->getFlags()), 'options' => $i->getOptions()];
			}
		}
		$foreignKeys = [];
		foreach ($table->getForeignKeys() as $fk) {
			$foreignKeys[] = ['name' => $fk->getName(), 'columns' => array_values($fk->getLocalColumns()),
				'table' => $fk->getForeignTableName(), 'foreign' => array_values($fk->getForeignColumns()), 'options' => $fk->getOptions()];
		}
		return ['columns' => $columns, 'pk' => array_values($table->getPrimaryKey()?->getColumns() ?? []), 'indexes' => $indexes,
			'foreignKeys' => $foreignKeys];
	}

	/**
	 * Table options for a table the restore creates: those of this installation's own tables.
	 * On MySQL/MariaDB that is the character set and collation, as Nextcloud's tables have them
	 * (utf8mb4, so emoji and other 4-byte characters fit); DBAL alone would use 3-byte utf8.
	 *
	 * @return array<string, mixed>
	 * @psalm-suppress UndefinedClass the DBAL classes come with Nextcloud, not with this app
	 */
	private function tableOptions(): array {
		$options = $this->db->createSchemaManager()->createSchemaConfig()->getDefaultTableOptions();
		if ($this->db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform) {
			$collation = $this->db->fetchOne('SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
				[$this->prefix . 'appconfig']);
			if (is_string($collation) && $collation !== '') {
				$options['collation'] = $collation;
				$options['charset'] = explode('_', $collation, 2)[0];
				unset($options['collate']);
			}
		}
		return $options;
	}

	/** @param array<string, mixed> $options table options (see tableOptions()) */
	private static function tableFromStructure(string $name, array $structure, array $options = []): \Doctrine\DBAL\Schema\Table {
		$table = new \Doctrine\DBAL\Schema\Table($name, [], [], [], [], $options);
		foreach ($structure['columns'] as $c) {
			$table->addColumn($c['name'], $c['type'], array_filter([
				'length' => $c['length'], 'precision' => $c['precision'], 'scale' => $c['scale'],
				'unsigned' => $c['unsigned'], 'fixed' => $c['fixed'], 'notnull' => $c['notnull'],
				'default' => $c['default'], 'autoincrement' => $c['autoincrement'],
			], fn ($v) => $v !== null));
		}
		if ($structure['pk'] !== []) {
			$table->setPrimaryKey($structure['pk']);
		}
		foreach ($structure['indexes'] as $i) {
			$i['unique']
				? $table->addUniqueIndex($i['columns'], $i['name'], $i['options'] ?? [])
				: $table->addIndex($i['columns'], $i['name'], $i['flags'] ?? [], $i['options'] ?? []);
		}
		return $table;
	}

	/**
	 * Stop checking foreign keys while rows are loaded in name order. PostgreSQL has no session
	 * switch for this without superuser rights, so its foreign keys of Nextcloud tables are dropped
	 * here and added back (and so checked) by resumeForeignKeys(), inside the same transaction.
	 *
	 * @return list<string> statements that restore the foreign keys
	 */
	private function suspendForeignKeys(): array {
		$platform = $this->db->getDatabasePlatform();
		if ($platform instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform) {
			$rows = $this->db->fetchAllAssociative(
				"SELECT conrelid::regclass::text AS tbl, conname, pg_get_constraintdef(oid) AS def
				 FROM pg_constraint WHERE contype = 'f' AND connamespace = current_schema()::regnamespace");
			$restore = [];
			foreach ($rows as $r) {
				if (!str_starts_with(trim($r['tbl'], '"'), $this->prefix)) {
					continue;
				}
				$this->db->executeStatement(sprintf('ALTER TABLE %s DROP CONSTRAINT %s', $r['tbl'], $this->db->quoteIdentifier($r['conname'])));
				$restore[] = sprintf('ALTER TABLE %s ADD CONSTRAINT %s %s', $r['tbl'], $this->db->quoteIdentifier($r['conname']), $r['def']);
			}
			return $restore;
		}
		if ($platform instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform) {
			// MySQL does not check rows again when FOREIGN_KEY_CHECKS goes back to 1, and its DDL
			// would commit the transaction halfway. So every foreign key is checked explicitly,
			// with a query that finds rows pointing at nothing (resumeForeignKeys()).
			$rows = $this->db->fetchAllAssociative(
				'SELECT TABLE_NAME AS tbl, CONSTRAINT_NAME AS name, COLUMN_NAME AS col, REFERENCED_TABLE_NAME AS rtbl, REFERENCED_COLUMN_NAME AS rcol
				 FROM information_schema.KEY_COLUMN_USAGE
				 WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL
				 ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION');
			$keys = [];
			foreach ($rows as $r) {
				if (str_starts_with((string)$r['tbl'], $this->prefix)) {
					$keys[$r['tbl'] . "\0" . $r['name']][] = $r;
				}
			}
			$q = fn (string $i): string => $this->db->quoteIdentifier($i);
			$checks = ['SET FOREIGN_KEY_CHECKS = 1'];
			foreach ($keys as $parts) {
				$join = implode(' AND ', array_map(fn (array $r): string => 'c.' . $q($r['col']) . ' = p.' . $q($r['rcol']), $parts));
				$set = implode(' AND ', array_map(fn (array $r): string => 'c.' . $q($r['col']) . ' IS NOT NULL', $parts));
				$checks[] = sprintf('SELECT COUNT(*) FROM %s c LEFT JOIN %s p ON %s WHERE %s AND p.%s IS NULL /* %s */',
					$q($parts[0]['tbl']), $q($parts[0]['rtbl']), $join, $set, $q($parts[0]['rcol']), $parts[0]['name']);
			}
			$this->db->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
			return $checks;
		}
		if ($platform instanceof \Doctrine\DBAL\Platforms\SqlitePlatform) {
			// SQLite (WAL) starts a transaction as a reader. When another process (a cron job, the
			// installer still finishing) writes between our first read and our first write, that
			// write fails at once with "database is locked": no waiting helps a reader whose view
			// is out of date. Take the write lock first, so we wait for the other writer instead
			// and it waits for us after that.
			$this->db->executeStatement('DELETE FROM ' . $this->db->quoteIdentifier($this->prefix . 'appconfig') . ' WHERE 0 = 1');
			$this->db->executeStatement('PRAGMA defer_foreign_keys = ON'); // checked at commit
		}
		return [];
	}

	/**
	 * Check the foreign keys again; a row that breaks one fails the restore here, before it commits.
	 * Statements add them back (PostgreSQL) or switch the checks on (MySQL); queries count the rows
	 * that point at nothing (MySQL) and must find none.
	 */
	private function resumeForeignKeys(array $statements): void {
		foreach ($statements as $sql) {
			try {
				if (str_starts_with($sql, 'SELECT ')) {
					$orphans = (int)$this->db->fetchOne($sql);
					if ($orphans > 0) {
						throw new \RuntimeException("$orphans rows point at nothing");
					}
				} else {
					$this->db->executeStatement($sql);
				}
			} catch (\Throwable $e) {
				throw new \RuntimeException('The restored data breaks a foreign key (' . $sql . '): ' . $e->getMessage(), 0, $e);
			}
		}
	}

	/** Same checksum as dump(): sha256 over the row lines in primary-key order. */
	public function checksum(string $table): array {
		$hash = hash_init('sha256');
		$rows = 0;
		foreach ($this->rowLines($this->db->createSchemaManager()->introspectTable($table)) as [, $line]) {
			hash_update($hash, $line . "\n");
			$rows++;
		}
		return ['rows' => $rows, 'sha256' => hash_final($hash)];
	}

	private function header(\Doctrine\DBAL\Schema\Table $table): string {
		[$columns, $binary, $pk] = $this->describe($table);
		return json_encode(['table' => $table->getName(), 'columns' => $columns, 'binary' => $binary, 'pk' => $pk], JSON_THROW_ON_ERROR);
	}

	/** @return array{0: list<string>, 1: list<string>, 2: list<string>} columns, binary columns, primary key */
	private function describe(\Doctrine\DBAL\Schema\Table $table): array {
		$columns = array_values(array_map(fn ($c) => $c->getName(), $table->getColumns()));
		$binary = [];
		foreach ($table->getColumns() as $c) {
			if ($c->getType() instanceof BlobType || $c->getType() instanceof BinaryType) {
				$binary[] = $c->getName();
			}
		}
		return [$columns, $binary, $table->getPrimaryKey()?->getColumns() ?? []];
	}

	/**
	 * Rows in primary-key order, after the key $after (resume), as [key, JSON line].
	 *
	 * @return \Generator<array{0: list<mixed>|null, 1: string}>
	 */
	private function rowLines(\Doctrine\DBAL\Schema\Table $table, ?array $after = null): \Generator {
		[$columns, $binary, $pk] = $this->describe($table);
		$binaryFlip = array_flip($binary);
		$q = fn (string $c) => $this->db->quoteIdentifier($c);
		$select = 'SELECT ' . implode(', ', array_map($q, $columns)) . ' FROM ' . $q($table->getName());
		if ($pk === []) {
			// Nextcloud requires primary keys; small odd tables are read in one query (not resumable).
			$count = (int)$this->db->fetchOne('SELECT COUNT(*) FROM ' . $q($table->getName()));
			if ($count > self::MAX_ROWS_WITHOUT_PK) {
				throw new \RuntimeException("Table {$table->getName()} has no primary key and $count rows; cannot dump it with bounded memory");
			}
			$batches = [$this->db->fetchAllNumeric($select)];
			$pkIdx = [];
		} else {
			$batches = $this->keysetBatches($select, $pk, $columns, $after);
			$pkIdx = array_map(fn ($c) => array_search($c, $columns, true), $pk);
		}
		foreach ($batches as $rows) {
			foreach ($rows as $row) {
				$key = $pkIdx === [] ? null : array_map(fn ($i) => $row[$i], $pkIdx);
				foreach ($columns as $i => $col) {
					if (is_resource($row[$i])) {
						$row[$i] = stream_get_contents($row[$i]);
					}
					if ($row[$i] !== null && isset($binaryFlip[$col])) {
						$row[$i] = base64_encode((string)$row[$i]);
					} elseif (is_string($row[$i]) && !mb_check_encoding($row[$i], 'UTF-8')) {
						// Keep invalid UTF-8 byte-exact instead of substituting characters.
						$row[$i] = ['$b' => base64_encode($row[$i])];
					} else {
						$row[$i] = self::scalar($row[$i]);
					}
				}
				yield [$key, json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
			}
		}
	}

	/** @return \Generator<list<list<mixed>>> */
	private function keysetBatches(string $select, array $pk, array $columns, ?array $after): \Generator {
		$q = fn (string $c) => $this->db->quoteIdentifier($c);
		$order = ' ORDER BY ' . implode(', ', array_map($q, $pk));
		$cols = array_map(fn ($c) => $q($c), $pk);
		$last = $after;
		while (true) {
			$sql = $select;
			$params = [];
			if ($last !== null) {
				// Row-value comparison (a, b) > (?, ?), supported by PostgreSQL, MySQL/MariaDB and SQLite.
				$sql .= ' WHERE (' . implode(', ', $cols) . ') > (' . implode(', ', array_fill(0, count($pk), '?')) . ')';
				$params = $last;
			}
			$rows = $this->db->fetchAllNumeric($sql . $order . ' LIMIT ' . self::BATCH, $params);
			if ($rows === []) {
				return;
			}
			yield $rows;
			if (count($rows) < self::BATCH) {
				return;
			}
			$end = end($rows);
			$last = array_map(fn ($c) => $end[array_search($c, $columns, true)], $pk);
		}
	}

	/** One INSERT with several rows (portable multi-row VALUES). */
	private function insertBatch(string $table, array $columns, array $rows, array $binary): int {
		$q = fn (string $c) => $this->db->quoteIdentifier($c);
		$placeholders = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
		$sql = 'INSERT INTO ' . $q($table) . ' (' . implode(', ', array_map($q, $columns)) . ') VALUES '
			. implode(', ', array_fill(0, count($rows), $placeholders));
		$params = [];
		$types = [];
		foreach ($rows as $row) {
			foreach ($columns as $i => $col) {
				$params[] = $row[$i];
				$types[] = isset($binary[$col]) ? \Doctrine\DBAL\ParameterType::LARGE_OBJECT : ($row[$i] === null ? \Doctrine\DBAL\ParameterType::NULL : \Doctrine\DBAL\ParameterType::STRING);
			}
		}
		$this->db->executeStatement($sql, $params, $types);
		return count($rows);
	}

	/**
	 * Exact state of every sequence owned by a dumped column (PostgreSQL), so a restore continues
	 * where the original left off, not at MAX(id)+1.
	 *
	 * @return array<string, array{table:string, column:string, last:int|null, called:bool}>
	 */
	private function sequenceStates(array $tables): array {
		if (!$this->db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform) {
			return []; // MySQL/SQLite derive AUTO_INCREMENT from the data
		}
		$rows = $this->db->fetchAllAssociative(
			"SELECT c.table_name, c.column_name, pg_get_serial_sequence(quote_ident(c.table_name), c.column_name) AS seq
			 FROM information_schema.columns c
			 WHERE c.table_schema = current_schema() AND pg_get_serial_sequence(quote_ident(c.table_name), c.column_name) IS NOT NULL");
		$wanted = array_flip($tables);
		$result = [];
		foreach ($rows as $r) {
			if (!isset($wanted[$r['table_name']])) {
				continue;
			}
			$state = $this->db->fetchAssociative('SELECT last_value, is_called FROM ' . self::sequenceIdentifier($r['seq']));
			$result[$r['seq']] = ['table' => $r['table_name'], 'column' => $r['column_name'],
				// A never-used sequence reports last_value = start value with is_called = false.
				'last' => $state ? (int)$state['last_value'] : null,
				'called' => (bool)($state['is_called'] ?? false)];
		}
		return $result;
	}

	/** pg_get_serial_sequence() returns a catalog name like public.oc_x_id_seq or "My"."seq"; refuse anything else. */
	private static function sequenceIdentifier(string $name): string {
		if (!preg_match('/^("[^"]+"|[a-z_][a-z0-9_$]*)\.("[^"]+"|[a-z_][a-z0-9_$]*)$/i', $name)) {
			throw new \RuntimeException('Unexpected sequence name: ' . $name);
		}
		return $name;
	}

	/**
	 * @param list<string> $leftOut tables not restored (--skip-missing-tables): they do not exist here
	 * @param list<string> $restored tables restored or unchanged: their other counters go after their data
	 */
	private function restoreSequences(array $sequences, array $leftOut = [], array $restored = []): void {
		if (!$this->db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform) {
			return;
		}
		$leftOut = array_flip($leftOut);
		$set = [];
		foreach ($sequences as $info) {
			if (isset($leftOut[$info['table']])) {
				continue;
			}
			$set[$info['table'] . '.' . $info['column']] = true;
			$seq = $this->db->fetchOne('SELECT pg_get_serial_sequence(quote_ident(?), ?)', [$info['table'], $info['column']]);
			if ($seq === false || $seq === null) {
				continue;
			}
			if ($info['last'] === null) {
				// Never used: start at 1 (or after the data, if rows were inserted with explicit ids).
				$max = (int)$this->db->fetchOne(sprintf('SELECT COALESCE(MAX(%s), 0) FROM %s',
					$this->db->quoteIdentifier($info['column']), $this->db->quoteIdentifier($info['table'])));
				$this->db->executeQuery('SELECT setval(CAST(? AS regclass), ?, false)', [$seq, $max + 1]);
			} else {
				$this->db->executeQuery('SELECT setval(CAST(? AS regclass), ?, ?)', [$seq, $info['last'], $info['called']],
					[\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::BOOLEAN]);
			}
		}
		// A backup from MySQL/MariaDB or SQLite records no counters (those derive them from the
		// data): every other counter of a restored table goes after its data, or new rows (a new
		// file, an activity) would collide with restored ones.
		$restored = array_flip($restored);
		$rows = $this->db->fetchAllAssociative(
			"SELECT c.table_name, c.column_name, pg_get_serial_sequence(quote_ident(c.table_name), c.column_name) AS seq
			 FROM information_schema.columns c
			 WHERE c.table_schema = current_schema() AND pg_get_serial_sequence(quote_ident(c.table_name), c.column_name) IS NOT NULL");
		foreach ($rows as $r) {
			if (!isset($restored[$r['table_name']]) || isset($set[$r['table_name'] . '.' . $r['column_name']])) {
				continue;
			}
			$max = (int)$this->db->fetchOne(sprintf('SELECT COALESCE(MAX(%s), 0) FROM %s',
				$this->db->quoteIdentifier($r['column_name']), $this->db->quoteIdentifier($r['table_name'])));
			// never backwards: a counter already past the data stays where it is
			$state = $this->db->fetchAssociative('SELECT last_value, is_called FROM ' . self::sequenceIdentifier($r['seq']));
			$next = $state === false ? 1 : (int)$state['last_value'] + ($state['is_called'] ? 1 : 0);
			if ($next <= $max) {
				$this->db->executeQuery('SELECT setval(CAST(? AS regclass), ?, false)', [$r['seq'], $max + 1]);
			}
		}
	}
}
