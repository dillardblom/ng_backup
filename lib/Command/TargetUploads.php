<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Dillard Blom
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\NgBackup\Command;

use OCA\NgBackup\Repository\PackWriter;
use OCA\NgBackup\Service\TargetService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class TargetUploads extends Command {
	public function __construct(
		private TargetService $targets,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('backup:target:uploads')
			->setDescription('Set how many uploads a backup to a location has in flight at once (1 to ' . PackWriter::MAX_UPLOADS . ', default 2)')
			->addArgument('target', InputArgument::REQUIRED, 'Location name or id')
			->addArgument('uploads', InputArgument::OPTIONAL, '1 to ' . PackWriter::MAX_UPLOADS . '; omit to show the current setting')
			->setHelp("More uploads at once make a backup faster over a long line or a slow connection.\n"
				. "Each upload in flight holds a pack of 32 MB in memory. For now only S3 locations\n"
				. "upload several packs at once; on other locations the setting is kept but has no effect.");
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$t = $this->targets->get($input->getArgument('target'));
		$uploads = $input->getArgument('uploads');
		if ($uploads !== null) {
			if (!preg_match('/^\d+$/', (string)$uploads) || (int)$uploads < 1 || (int)$uploads > PackWriter::MAX_UPLOADS) {
				$output->writeln('<error>Use a number from 1 to ' . PackWriter::MAX_UPLOADS . '.</error>');
				return 1;
			}
			$t = $this->targets->setUploads($t, (int)$uploads);
		}
		$output->writeln(sprintf('%s: %d upload%s at once%s', $t->getName(), $t->uploadsAtOnce(), $t->uploadsAtOnce() === 1 ? '' : 's',
			$this->targets->canUploadAhead($t) ? '' : ' (no effect on this type of location yet: one at a time)'));
		return 0;
	}
}
