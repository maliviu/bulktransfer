<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Command;

use OCA\BulkTransfer\Db\Item;
use OCA\BulkTransfer\Db\JobMapper;
use OCA\BulkTransfer\Exception\ValidationException;
use OCA\BulkTransfer\Service\JobService;
use OCP\AppFramework\Db\DoesNotExistException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class JobAction extends Command {
	private const ACTIONS = ['show', 'pause', 'resume', 'cancel', 'retry', 'speed', 'delete', 'failed', 'skipped'];

	public function __construct(
		private JobService $jobService,
		private JobMapper $jobs,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('bulktransfer:job')
			->setDescription('Show or control one Bulk Transfer job')
			->addArgument('action', InputArgument::REQUIRED, implode('|', self::ACTIONS))
			->addArgument('id', InputArgument::REQUIRED, 'Job number')
			->addOption('speed', 's', InputOption::VALUE_REQUIRED, 'New speed limit in MB/s for "speed" (0 = unlimited)')
			->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'How many items "failed"/"skipped" list', '50');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$action = (string)$input->getArgument('action');
		if (!in_array($action, self::ACTIONS, true)) {
			$output->writeln('<error>Unknown action. Use one of: ' . implode(', ', self::ACTIONS) . '</error>');
			return 1;
		}
		try {
			$job = $this->jobs->find((int)$input->getArgument('id'));
		} catch (DoesNotExistException) {
			$output->writeln('<error>No such job</error>');
			return 1;
		}

		try {
			switch ($action) {
				case 'pause':
					$job = $this->jobService->pause($job);
					break;
				case 'resume':
					$job = $this->jobService->resume($job);
					break;
				case 'cancel':
					$job = $this->jobService->cancel($job);
					break;
				case 'retry':
					$job = $this->jobService->retry($job);
					break;
				case 'speed':
					$speed = $input->getOption('speed');
					if (!is_numeric($speed) || (float)$speed < 0) {
						$output->writeln('<error>Give the new limit with --speed=MB/s (0 = unlimited)</error>');
						return 1;
					}
					$job = $this->jobService->setRateLimit($job, (int)round((float)$speed * 1_000_000.0));
					break;
				case 'delete':
					$this->jobService->delete($job);
					$output->writeln('Deleted.');
					return 0;
				case 'failed':
				case 'skipped':
					$status = $action === 'failed' ? Item::STATUS_FAILED : Item::STATUS_SKIPPED;
					foreach ($this->jobService->listItems($job, $status, (int)$input->getOption('limit')) as $item) {
						$output->writeln(OutputFormatter::escape(sprintf('%s%s  %s', $item->getRelPath(), $item->getIsDir() ? '/' : '', (string)$item->getError())));
					}
					return 0;
			}
		} catch (ValidationException $e) {
			$output->writeln('<error>' . OutputFormatter::escape($e->getMessage()) . '</error>');
			return 1;
		}
		$output->writeln((string)json_encode($job->jsonSerialize(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
		return 0;
	}
}
