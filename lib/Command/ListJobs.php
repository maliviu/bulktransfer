<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Command;

use OCA\BulkTransfer\Db\Job;
use OCA\BulkTransfer\Db\JobMapper;
use OCA\BulkTransfer\Db\LockMapper;
use OCP\Util;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ListJobs extends Command {
	public function __construct(
		private JobMapper $jobs,
		private LockMapper $locks,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('bulktransfer:list')
			->setDescription('List Bulk Transfer jobs')
			->addOption('all', 'a', InputOption::VALUE_NONE, 'Include finished jobs')
			->addOption('user', 'u', InputOption::VALUE_REQUIRED, 'Only jobs of this user')
			->addOption('output', null, InputOption::VALUE_REQUIRED, 'plain or json', 'plain');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$user = $input->getOption('user');
		$jobs = $this->jobs->findJobs(is_string($user) ? $user : null, !$input->getOption('all'));
		if ($input->getOption('output') === 'json') {
			$output->writeln((string)json_encode([
				'jobs' => array_map(static fn (Job $job): array => $job->jsonSerialize(), $jobs),
				'engine' => $this->locks->get(LockMapper::ENGINE),
				'worker' => $this->locks->get(LockMapper::WORKER),
			], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
			return 0;
		}

		$output->writeln('Worker: ' . ($this->locks->isWorkerActive() ? 'running' : 'not running (cron handles transfers)'));
		if ($jobs === []) {
			$output->writeln('No transfers.');
			return 0;
		}
		$table = new Table($output);
		$table->setHeaders(['#', 'User', 'Mode', 'Status', 'Progress', 'Files ok/skip/fail/total', 'Speed', 'Source → Target']);
		foreach ($jobs as $job) {
			if ($job->isScan()) {
				$table->addRow([
					(int)$job->getId(),
					OutputFormatter::escape($job->getUserId()),
					're-index',
					$job->getStatus() . ($job->getCurrentAction() ? ' (' . $job->getCurrentAction() . ')' : ''),
					sprintf('%d/%d folders', (int)$job->getFilesDone(), (int)$job->getFilesTotal()),
					sprintf('%d files, %d new, %d folders failed', (int)$job->getBytesTotal(), (int)$job->getBytesDone(), (int)$job->getFilesFailed()),
					'',
					OutputFormatter::escape($job->getSourcePath()),
				]);
				continue;
			}
			$total = max(1, (int)$job->getBytesTotal());
			$done = $job->progressBytes();
			$table->addRow([
				(int)$job->getId(),
				OutputFormatter::escape($job->getUserId()),
				$job->getMode(),
				$job->getStatus() . ($job->getCurrentAction() ? ' (' . $job->getCurrentAction() . ')' : ''),
				sprintf('%5.1f%% %s / %s', min(100, 100 * $done / $total), Util::humanFileSize($done), Util::humanFileSize((int)$job->getBytesTotal())),
				sprintf('%d/%d/%d/%d', (int)$job->getFilesDone(), (int)$job->getFilesSkipped(), (int)$job->getFilesFailed(), (int)$job->getFilesTotal()),
				(int)$job->getSpeed() > 0 ? sprintf('%.1f MB/s', (int)$job->getSpeed() / 1_000_000) : '',
				OutputFormatter::escape($job->getSourcePath() . ' → ' . $job->getTargetPath()),
			]);
		}
		$table->render();
		return 0;
	}
}
