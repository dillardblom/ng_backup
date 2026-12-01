<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Db;

use Doctrine\DBAL\Connection;

/**
 * Other sessions on the Nextcloud database that are busy right now, so that a full restore can
 * wait for them before it empties tables: a row written in between collides with a restored one
 * (seen in CI: the installer of a fresh instance was still copying the admin's skeleton files,
 * and writing their rows, after occ status already said "installed").
 *
 * Busy: running a statement, in an open transaction (PostgreSQL), or idle for less than
 * QUIET_SECONDS, so that a process between two statements counts too. Sessions idle for longer
 * (a persistent connection, notify_push) do not count.
 *
 * Only what the database shows to Nextcloud's own database user: PostgreSQL hides the state of
 * other users' sessions, MySQL/MariaDB lists only the user's own (without the PROCESS privilege),
 * and does not show an open transaction of a session that is idle. SQLite is not checked: a
 * restore there waits for the write lock (see DbDumper::suspendForeignKeys()).
 */
final class OtherSessions {
	public const QUIET_SECONDS = 5;

	public function __construct(
		private Connection $db,
	) {
	}

	/** @return list<string>|null the busy sessions, described; null when this database is not checked */
	public function busy(): ?array {
		$platform = $this->db->getDatabasePlatform();
		$quiet = self::QUIET_SECONDS;
		if ($platform instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform) {
			$rows = $this->db->fetchAllAssociative(
				"SELECT pid AS id, usename AS dbuser, application_name AS app, client_addr::text AS host, state, query
				FROM pg_stat_activity
				WHERE datname = current_database() AND pid <> pg_backend_pid() AND backend_type = 'client backend'
					AND state IS NOT NULL AND (state <> 'idle' OR state_change > clock_timestamp() - interval '$quiet seconds')
				ORDER BY pid");
		} elseif ($platform instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform) {
			$rows = $this->db->fetchAllAssociative(
				"SELECT ID AS id, USER AS dbuser, '' AS app, HOST AS host, COMMAND AS state, INFO AS query
				FROM information_schema.PROCESSLIST
				WHERE DB = DATABASE() AND ID <> CONNECTION_ID() AND (COMMAND <> 'Sleep' OR TIME < $quiet)
				ORDER BY ID");
		} else {
			return null;
		}
		return array_map(static function (array $r): string {
			$who = array_filter([(string)$r['dbuser'], (string)$r['app'] !== '' ? 'application ' . $r['app'] : '', (string)$r['host']]);
			$query = trim((string)preg_replace('/\s+/', ' ', (string)($r['query'] ?? '')));
			return sprintf('session %s (%s): %s%s', $r['id'], implode(', ', $who), $r['state'],
				$query !== '' ? ', ' . mb_strimwidth($query, 0, 60, '…') : '');
		}, $rows);
	}
}
