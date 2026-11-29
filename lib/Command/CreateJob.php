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
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class CreateJob extends Command {
	public function __construct(
		private JobService $jobService,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('bulktransfer:create')
			->setDescription('Queue a background copy or move as a given user')
			->addArgument('user', InputArgument::REQUIRED, 'User whose files are transferred (their permissions apply)')
			->addArgument('source', InputArgument::REQUIRED, 'File or folder to transfer, e.g. "/Photos/2025"')
			->addArgument('target', InputArgument::REQUIRED, 'Folder to put it in, e.g. "/Archive"')
			->addOption('move', 'm', InputOption::VALUE_NONE, 'Move instead of copy (originals are deleted after each file is copied and checked)')
			->addOption('speed', 's', InputOption::VALUE_REQUIRED, 'Speed limit in MB/s (0 = unlimited; default: admin setting)')
			->addOption('policy', 'p', InputOption::VALUE_REQUIRED, 'When a file already exists: update (skip identical, replace different), keep_both, skip', Job::POLICY_UPDATE)
			->addOption('verify', null, InputOption::VALUE_NONE, 'Re-read each copy and compare checksums (default for moves)')
			->addOption('no-verify', null, InputOption::VALUE_NONE, 'Do not re-read copies to compare checksums')
			->addOption('no-rescan', null, InputOption::VALUE_NONE, 'Do not index existing files at the destination before starting');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$speed = $input->getOption('speed');
		$rate = null;
		if ($speed !== null) {
			if (!is_numeric($speed) || (float)$speed < 0) {
				$output->writeln('<error>--speed must be a number of MB/s (0 = unlimited)</error>');
				return 1;
			}
			$rate = (int)round((float)$speed * 1_000_000.0);
		}
		$verify = null;
		if ($input->getOption('verify')) {
			$verify = true;
		} elseif ($input->getOption('no-verify')) {
			$verify = false;
		}
		try {
			$job = $this->jobService->create(
				(string)$input->getArgument('user'),
				(string)$input->getArgument('source'),
				(string)$input->getArgument('target'),
				$input->getOption('move') ? Job::MODE_MOVE : Job::MODE_COPY,
				$rate,
				(string)$input->getOption('policy'),
				$verify,
				!$input->getOption('no-rescan'),
				false,
			);
		} catch (ValidationException|AccessDeniedException $e) {
			$output->writeln('<error>' . OutputFormatter::escape($e->getMessage()) . '</error>');
			return 1;
		}
		$output->writeln(OutputFormatter::escape(sprintf('Queued transfer #%d: %s %s → %s', (int)$job->getId(), $job->getMode(), $job->getSourcePath(), $job->getTargetPath())));
		return 0;
	}
}
