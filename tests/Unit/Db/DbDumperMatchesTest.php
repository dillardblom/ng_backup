<?php

declare(strict_types=1);

namespace OCA\NgBackup\Tests\Unit\Db;

use OCA\NgBackup\Db\DbDumper;
use PHPUnit\Framework\TestCase;

/** Which rows of a dump occ backup:restore:db --where puts back. */
class DbDumperMatchesTest extends TestCase {
	private const COLUMNS = ['appid', 'configkey', 'configvalue', 'type'];

	public function testWithoutWhereEveryRow(): void {
		$this->assertTrue(DbDumper::matches(self::COLUMNS, ['files', 'enabled', 'yes', '2'], []));
	}

	public function testAllConditionsMustMatchAsText(): void {
		$where = ['configkey' => 'enabled', 'type' => '2'];
		$this->assertTrue(DbDumper::matches(self::COLUMNS, ['files', 'enabled', 'yes', '2'], $where));
		$this->assertTrue(DbDumper::matches(self::COLUMNS, ['files', 'enabled', 'yes', 2], $where), 'a number from the driver');
		$this->assertFalse(DbDumper::matches(self::COLUMNS, ['files', 'enabled', 'yes', '3'], $where));
		$this->assertFalse(DbDumper::matches(self::COLUMNS, ['files', 'installed_version', '1', '2'], $where));
	}

	/** The live row must match exactly when the dump's row does: drivers return floats and booleans as such. */
	public function testValuesFromTheDriverMatchAsInTheDump(): void {
		foreach ([[1.0, '1.0'], [0.1, '0.1'], [false, '0'], [true, '1'], [7, '7']] as [$live, $dump]) {
			$this->assertTrue(DbDumper::matches(['v'], [$live], ['v' => $dump]));
			$this->assertTrue(DbDumper::matches(['v'], [$dump], ['v' => $dump]));
		}
		$this->assertFalse(DbDumper::matches(['v'], [1.0], ['v' => '1']));
		$this->assertFalse(DbDumper::matches(['v'], [false], ['v' => '']));
	}

	public function testNullNeverMatchesAndAnUnknownColumnMatchesNothing(): void {
		$this->assertFalse(DbDumper::matches(self::COLUMNS, ['files', 'enabled', null, '2'], ['configvalue' => '']));
		$this->assertFalse(DbDumper::matches(self::COLUMNS, ['files', 'enabled', 'yes', '2'], ['nope' => 'yes']));
	}

	public function testRowsToKeepAreNeverPutBack(): void {
		$keep = ['appid', 'ng_backup'];
		$this->assertFalse(DbDumper::matches(self::COLUMNS, ['ng_backup', 'enabled', 'yes', '2'], [], $keep));
		$this->assertTrue(DbDumper::matches(self::COLUMNS, ['files', 'enabled', 'yes', '2'], [], $keep));
		$this->assertFalse(DbDumper::matches(self::COLUMNS, ['ng_backup', 'enabled', 'yes', '2'], ['configkey' => 'enabled'], $keep));
	}
}
