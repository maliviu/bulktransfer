<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Command;

use OCA\BulkTransfer\AppInfo\Application;
use OCA\BulkTransfer\Db\LockMapper;
use OCA\BulkTransfer\Service\Engine;
use OCP\Server;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Optional dedicated worker. Run it under a process supervisor (e.g. systemd, see README);
 * it exits after --stop-after seconds so the supervisor restarts it with a fresh process.
 *
 * The worker itself never opens anyone's files: it starts "occ bulktransfer:worker --once" for
 * every slice of work. Each slice therefore sees the users' current shares and permissions
 * (Nextcloud sets up a user's mounts once per process), and memory or file handles a slice
 * used are released when it ends.
 */
class Worker extends Command {
	private const HEARTBEAT_TTL = 120;
	private const HEARTBEAT_EVERY = 30;
	private const SLICE_SECONDS = 60;
	/** Exit code of a --once run that found nothing to do. */
	private const EXIT_IDLE = 3;

	private bool $stop = false;

	public function __construct(
		private Engine $engine,
		private LockMapper $locks,
		private LoggerInterface $logger,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('bulktransfer:worker')
			->setDescription('Process Bulk Transfer jobs continuously (optional, for fast and reliable processing)')
			->addOption('once', null, InputOption::VALUE_NONE, 'Work for one slice (up to a minute, or until the current file is done) in this process and exit')
			->addOption('stop-after', null, InputOption::VALUE_REQUIRED, 'Exit after this many seconds, 0 = never', '3600')
			->addOption('idle-sleep', null, InputOption::VALUE_REQUIRED, 'Seconds to wait when there is nothing to do', '5');
	}

	/** Set asynchronously by the signal handler, hence a method (static analysis would assume it never changes). */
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
		$stopRequested = fn (): bool => $this->stopRequested();

		if ($input->getOption('once')) {
			return $this->engine->runSlice($owner, self::SLICE_SECONDS, $stopRequested) ? 0 : self::EXIT_IDLE;
		}

		$stopAfter = max(0, (int)$input->getOption('stop-after'));
		$idleSleep = max(1, (int)$input->getOption('idle-sleep'));
		$end = $stopAfter > 0 ? time() + $stopAfter : PHP_INT_MAX;
		$sliceCommand = $this->sliceCommand();
		if ($sliceCommand === null) {
			$this->logger->warning('Bulk Transfer worker cannot start separate processes (proc_open disabled or occ not found); working in its own process. On Nextcloud 33 revoked shares or permissions then only take effect when the worker restarts.', ['app' => Application::APP_ID]);
		}

		$output->writeln('Bulk Transfer worker ' . $owner . ' started', OutputInterface::VERBOSITY_VERBOSE);
		while (!$this->stopRequested() && time() < $end) {
			$this->locks->acquire(LockMapper::WORKER, $owner, self::HEARTBEAT_TTL);
			$worked = false;
			if ($this->engine->hasWork()) {
				if ($sliceCommand !== null) {
					$worked = $this->runSliceProcess($sliceCommand, $owner);
				} else {
					$this->tearDownFilesystem();
					$worked = $this->engine->runSlice($owner, self::SLICE_SECONDS, $stopRequested);
				}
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

	/**
	 * Forget the users' mounts set up by the previous slice (Nextcloud 34+), so permissions are
	 * current and the trash bin works for the next job's user.
	 */
	private function tearDownFilesystem(): void {
		$setupManager = 'OCP\\Files\\ISetupManager';
		if (interface_exists($setupManager)) {
			/** @psalm-suppress MixedMethodCall,ArgumentTypeCoercion the interface only exists from Nextcloud 34 */
			Server::get($setupManager)->tearDown();
		}
	}

	/**
	 * @return list<string>|null the command for one slice, or null when processes cannot be started
	 */
	private function sliceCommand(): ?array {
		if (!function_exists('proc_open') || !function_exists('proc_get_status') || !function_exists('proc_terminate')) {
			return null;
		}
		$script = realpath($_SERVER['argv'][0] ?? '');
		if ($script === false || basename($script) !== 'occ') {
			return null;
		}
		$command = [PHP_BINARY];
		$memory = ini_get('memory_limit');
		if (is_string($memory) && $memory !== '') {
			$command[] = '-d';
			$command[] = 'memory_limit=' . $memory;
		}
		array_push($command, $script, 'bulktransfer:worker', '--once');
		return $command;
	}

	/**
	 * @param list<string> $command
	 * @return bool whether the slice did some work
	 */
	private function runSliceProcess(array $command, string $owner): bool {
		$pipes = [];
		$process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
		if (!is_resource($process)) {
			$this->logger->error('Bulk Transfer worker could not start a slice process', ['app' => Application::APP_ID]);
			return false;
		}
		$signalled = false;
		$lastBeat = time();
		$exitCode = -1;
		while (true) {
			$status = proc_get_status($process);
			if (!$status['running']) {
				$exitCode = $status['exitcode'];
				break;
			}
			if ($this->stopRequested() && !$signalled) {
				proc_terminate($process, 15); // SIGTERM: the slice finishes its current chunk and exits
				$signalled = true;
			}
			if (time() - $lastBeat >= self::HEARTBEAT_EVERY) {
				$this->locks->acquire(LockMapper::WORKER, $owner, self::HEARTBEAT_TTL);
				$lastBeat = time();
			}
			usleep(200_000);
		}
		proc_close($process);
		if ($exitCode !== 0 && $exitCode !== self::EXIT_IDLE) {
			$this->logger->warning('Bulk Transfer slice process ended with exit code ' . $exitCode, ['app' => Application::APP_ID]);
		}
		return $exitCode === 0;
	}
}
