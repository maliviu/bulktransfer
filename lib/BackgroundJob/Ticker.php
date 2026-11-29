<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\BackgroundJob;

use OCA\BulkTransfer\AppInfo\Application;
use OCA\BulkTransfer\Db\LockMapper;
use OCA\BulkTransfer\Service\Engine;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * Processes transfers from Nextcloud's regular background jobs, so the app works without any
 * extra setup. Runs only with system cron (web and AJAX cron cannot run long enough) and stands
 * back while the optional dedicated worker is alive.
 */
class Ticker extends TimedJob {
	/** Start no new file after this many seconds; a file in progress may finish. */
	private const SLICE_SECONDS = 240;

	public function __construct(
		ITimeFactory $time,
		private Engine $engine,
		private LockMapper $locks,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(60);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	protected function run($argument): void {
		if ($this->appConfig->getValueString('core', 'backgroundjobs_mode', 'ajax') !== 'cron') {
			return;
		}
		if ($this->locks->isWorkerActive()) {
			return;
		}
		try {
			$this->engine->runSlice('cron:' . (string)gethostname() . ':' . (string)getmypid(), self::SLICE_SECONDS);
		} catch (\Throwable $e) {
			$this->logger->error('Bulk Transfer background run failed', ['app' => Application::APP_ID, 'exception' => $e]);
		}
	}
}
