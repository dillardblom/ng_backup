<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Command;

use OCA\NgBackup\Service\DatabaseAlreadyRestoredException;
use OCA\NgBackup\Service\OtherDatabaseSessionsException;
use OCA\NgBackup\Service\RestoreDbService;
use OCA\NgBackup\Service\TargetService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

final class RestoreDb extends Command {
	public function __construct(
		private TargetService $targets,
		private RestoreDbService $restoreDb,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('backup:restore:db')
			->setDescription('Only the database of a restore point: list its tables, write tables to files, or put rows of some tables back')
			->addArgument('target', InputArgument::REQUIRED, 'Location name or id')
			->addArgument('snapshot', InputArgument::REQUIRED, 'Snapshot id (see backup:list)')
			->addOption('tables', 't', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Tables, with or without the prefix (appconfig or oc_appconfig); several separated by commas')
			->addOption('where', 'w', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only rows where a column has this value: column=value; given more than once, all must match')
			->addOption('to-directory', 'd', InputOption::VALUE_REQUIRED, 'Write one CSV file per table to this directory, and leave the database alone')
			->addOption('force', 'f', InputOption::VALUE_NONE, 'Restore without asking')
			->setHelp(<<<'HELP'
Without --tables and --to-directory: lists the tables in the restore point, with their rows.

--to-directory=DIR writes the tables (all, or those of --tables) as CSV files, <table>.csv, with
a header line. NULL is an empty field; binary columns are base64. The database is not changed.

Without --to-directory, the rows of the tables in --tables are put back on this installation:
the rows that match --where are deleted, and the rows of the backup that match it are inserted.
Without --where, each table becomes as it was in the backup. All in one transaction: if anything
fails (a row that collides with one that is here now, a foreign key), nothing changes.
Nextcloud is in maintenance mode meanwhile, and the restore first waits until no other session
on the database is busy. NG Backup's own tables and app settings are never restored. The
backup may come from an older Nextcloud version, as long as this installation has the columns
of the backup's tables. Counters (ids) never go back.

Read docs/HOWTO.md, section "Only the database", before you put rows back: first make a backup
of how things are now, and look with --to-directory before you change anything.

Examples:
  occ backup:restore:db offsite 537bf7e9c1a4
  occ backup:restore:db offsite 537bf7e9c1a4 -t appconfig -w configkey=enabled -d /var/tmp/apps
  occ backup:restore:db offsite 537bf7e9c1a4 -t appconfig -w configkey=enabled
  occ backup:restore:db offsite 537bf7e9c1a4 -t preferences -w userid=alice
HELP);
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$target = $this->targets->get((string)$input->getArgument('target'));
			$snapshot = (string)$input->getArgument('snapshot');
			$tables = [];
			foreach ((array)$input->getOption('tables') as $list) {
				foreach (explode(',', (string)$list) as $name) {
					if (trim($name) !== '') {
						$tables[] = trim($name);
					}
				}
			}
			$where = [];
			foreach ((array)$input->getOption('where') as $condition) {
				$parts = explode('=', (string)$condition, 2);
				if (count($parts) !== 2 || trim($parts[0]) === '') {
					$output->writeln('<error>--where takes column=value, such as configkey=enabled</error>');
					return 1;
				}
				if (array_key_exists(trim($parts[0]), $where)) {
					$output->writeln('<error>--where names ' . trim($parts[0]) . ' twice: a row has one value per column. For two values, run the command twice.</error>');
					return 1;
				}
				$where[trim($parts[0])] = $parts[1];
			}
			$dir = $input->getOption('to-directory');

			if ($dir !== null) {
				$written = $this->restoreDb->export($target, $snapshot, $tables, $where, (string)$dir);
				foreach ($written as $table => $rows) {
					$output->writeln(sprintf('%s.csv  <info>%d</info> rows', $table, $rows));
				}
				$output->writeln(sprintf('%d tables written to %s. The database was not changed.', count($written), $dir));
				return 0;
			}
			if ($tables === []) {
				if ($where !== []) {
					$output->writeln('<error>--where needs --tables</error>');
					return 1;
				}
				foreach ($this->restoreDb->tables($target, $snapshot) as $table => $rows) {
					$output->writeln(sprintf('%-50s %10d rows', $table, $rows));
				}
				return 0;
			}

			if (!$input->getOption('force')) {
				if (!$input->isInteractive()) {
					$output->writeln('<error>This changes the database of this installation: add --force to run it without asking.</error>');
					return 1;
				}
				$what = $where === [] ? 'all rows of' : 'the rows where ' . implode(' and ', array_map(fn ($c, $v) => "$c = '$v'", array_keys($where), $where)) . ' in';
				$q = new ConfirmationQuestion(sprintf('This replaces %s %s on this installation with those of the backup. Continue? [y/N] ', $what, implode(', ', $tables)), false);
				if (!(new QuestionHelper())->ask($input, $output, $q)) {
					$output->writeln('Cancelled.');
					return 1;
				}
			}
			$output->writeln('Nextcloud is in maintenance mode while the tables are restored.');
			$report = $this->restoreDb->restore($target, $snapshot, $tables, $where, static fn (string $message) => $output->writeln($message));
		} catch (\Throwable $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			if (!$e instanceof OtherDatabaseSessionsException && !$e instanceof DatabaseAlreadyRestoredException
				&& !str_contains($e->getMessage(), 'Nothing was changed')) {
				// one transaction, rolled back
				$output->writeln('The database was not changed.');
			}
			return 1;
		}
		foreach ($report as $table => $counts) {
			$output->writeln(sprintf('%s: <info>%d</info> rows removed, <info>%d</info> rows from the backup put back', $table, $counts['deleted'], $counts['inserted']));
		}
		$output->writeln('Done; maintenance mode is off again (unless it was on before).');
		return 0;
	}
}
