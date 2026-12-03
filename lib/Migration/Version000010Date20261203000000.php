<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Uploads at once per location (null: the default, Target::DEFAULT_UPLOADS). */
final class Version000010Date20261203000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('ngb_targets');
		if (!$t->hasColumn('uploads')) {
			$t->addColumn('uploads', Types::SMALLINT, ['notnull' => false, 'unsigned' => true]);
			return $schema;
		}
		return null;
	}
}
