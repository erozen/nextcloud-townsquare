<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Command;

use OCA\TownSquare\Service\OrphanService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class CleanupOrphans extends Command {
	public function __construct(
		private OrphanService $orphans,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('townsquare:cleanup-orphans')
			->setDescription('Find (and with --force remove) Town Square content of accounts that no longer exist')
			->addOption('force', null, InputOption::VALUE_NONE, 'Delete the content instead of only listing it');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$known = $this->orphans->knownAccounts();
		$orphans = $this->orphans->findOrphans($known);

		if ($orphans === []) {
			$output->writeln('Nothing to clean up. All content belongs to existing accounts.');
			return Command::SUCCESS;
		}

		$output->writeln(sprintf('%d of %d accounts in Town Square no longer exist:', count($orphans), count($known)));
		foreach ($orphans as $uid) {
			$output->writeln('  - ' . $uid);
		}

		// If every single account looks gone, the user backend is far more likely to be
		// unreachable than every person to have been deleted. Never delete in that case.
		if (count($orphans) === count($known)) {
			$output->writeln('<error>Every account looks missing. The user backend (for example LDAP) may be offline. Nothing was deleted.</error>');
			return Command::FAILURE;
		}

		if (!$input->getOption('force')) {
			$output->writeln('Run again with --force to delete their posts, photos, videos, comments, likes and follows.');
			return Command::SUCCESS;
		}

		foreach ($orphans as $uid) {
			$this->orphans->purge($uid);
			$output->writeln('Removed content of ' . $uid);
		}
		return Command::SUCCESS;
	}
}
