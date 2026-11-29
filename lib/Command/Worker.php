<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Command;

use OCA\BulkTransfer\Db\LockMapper;
use OCA\BulkTransfer\Service\Engine;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Optional dedicated worker. Run it under a process supervisor (e.g. systemd, see README);
 * it exits after --stop-after seconds so the supervisor restarts it with a fresh process.
 */
class Worker extends Command {
	private const HEARTBEAT_TTL = 120;
	private const SLICE_SECONDS = 60;

	private bool $stop = false;

	public function __construct(
		private Engine $engine,
		private LockMapper $locks,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('bulktransfer:worker')
			->setDescription('Process Bulk Transfer jobs continuously (optional, for fast and reliable processing)')
			->addOption('once', null, InputOption::VALUE_NONE, 'Work for one slice (up to a minute) and exit')
			->addOption('stop-after', null, InputOption::VALUE_REQUIRED, 'Exit after this many seconds, 0 = never', '3600')
			->addOption('idle-sleep', null, InputOption::VALUE_REQUIRED, 'Seconds to wait when there is nothing to do', '5');
	}

	private function stopRequested(): bool {
		return $this->stop;
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$owner = 'worker:' . (string)gethostname() . ':' . (string)getmypid();
		if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal') && defined('SIGTERM') && defined('SIGINT')) {
			pcntl_async_signals(true);
			$handler = function () use ($output): void {
				$this->stop = true;
				$output->writeln('<info>Stop requested; abandoning the current file and exiting</info>');
			};
			pcntl_signal(SIGTERM, $handler);
			pcntl_signal(SIGINT, $handler);
		}

		$stopAfter = max(0, (int)$input->getOption('stop-after'));
		$idleSleep = max(1, (int)$input->getOption('idle-sleep'));
		$end = $stopAfter > 0 ? time() + $stopAfter : PHP_INT_MAX;
		$stopRequested = fn (): bool => $this->stopRequested();

		$output->writeln('Bulk Transfer worker ' . $owner . ' started', OutputInterface::VERBOSITY_VERBOSE);
		while (!$this->stopRequested() && time() < $end) {
			$this->locks->acquire(LockMapper::WORKER, $owner, self::HEARTBEAT_TTL);
			$worked = $this->engine->runSlice($owner, self::SLICE_SECONDS, $stopRequested);
			if ($worked) {
				$output->writeln('Worked on a transfer', OutputInterface::VERBOSITY_VERY_VERBOSE);
			}
			if ($input->getOption('once')) {
				break;
			}
			if (!$worked) {
				for ($i = 0; $i < $idleSleep && !$this->stopRequested(); $i++) {
					sleep(1);
				}
			}
		}
		$this->locks->release(LockMapper::WORKER, $owner);
		$output->writeln('Bulk Transfer worker ' . $owner . ' stopped', OutputInterface::VERBOSITY_VERBOSE);
		return 0;
	}
}
