<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Command;

use OCA\BulkTransfer\Db\Job;
use OCA\BulkTransfer\Exception\AccessDeniedException;
use OCA\BulkTransfer\Exception\ValidationException;
use OCA\BulkTransfer\Service\JobService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Reindex extends Command {
	public function __construct(
		private JobService $jobService,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('bulktransfer:reindex')
			->setDescription('Queue a re-index of a folder as a given user: make Nextcloud notice files added or removed outside it (FTP, directly on the server)')
			->addArgument('user', InputArgument::REQUIRED, 'User who sees the folder')
			->addArgument('path', InputArgument::REQUIRED, 'Folder (or file) relative to the user\'s files, e.g. "/Photos/2025"');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$job = $this->jobService->create((string)$input->getArgument('user'), (string)$input->getArgument('path'), '', Job::MODE_SCAN, checkAccess: false);
		} catch (ValidationException|AccessDeniedException $e) {
			$output->writeln('<error>' . OutputFormatter::escape($e->getMessage()) . '</error>');
			return 1;
		}
		$output->writeln(OutputFormatter::escape(sprintf('Queued re-index #%d of %s', (int)$job->getId(), $job->getSourcePath())));
		return 0;
	}
}
