<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Controller;

use OCA\BulkTransfer\AppInfo\Application;
use OCA\BulkTransfer\Db\Item;
use OCA\BulkTransfer\Db\Job;
use OCA\BulkTransfer\Exception\AccessDeniedException;
use OCA\BulkTransfer\Exception\ValidationException;
use OCA\BulkTransfer\Service\AccessService;
use OCA\BulkTransfer\Service\JobService;
use OCA\BulkTransfer\Service\StatusService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;

/**
 * OCS API used by the web interface: /ocs/v2.php/apps/bulktransfer/api/v1/...
 */
class JobApiController extends OCSController {
	private const ITEM_STATUSES = ['failed' => Item::STATUS_FAILED, 'skipped' => Item::STATUS_SKIPPED, 'done' => Item::STATUS_DONE];

	public function __construct(
		IRequest $request,
		private JobService $jobService,
		private AccessService $access,
		private StatusService $status,
		private IL10N $l,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * What the current user may do, and whether transfers are being processed.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/status')]
	public function status(): DataResponse {
		$userId = $this->requireUser();
		return new DataResponse($this->status->forUser($userId));
	}

	/**
	 * Transfers of the current user (admins: optionally of everyone), newest first.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/jobs')]
	public function index(bool $all = false, bool $active = false): DataResponse {
		$userId = $this->requireUser();
		$jobs = $this->jobService->listForUser($userId, $all, $active);
		return new DataResponse(['jobs' => array_map(static fn (Job $job): array => $job->jsonSerialize(), $jobs)]);
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/jobs/{id}', requirements: ['id' => '\d+'])]
	public function show(int $id): DataResponse {
		return new DataResponse($this->findJob($id)->jsonSerialize());
	}

	/**
	 * Queue one transfer per source.
	 *
	 * @param list<string> $sources files or folders, relative to the user's files
	 * @param string $target folder to put them in (not used when re-indexing)
	 * @param string $mode copy, move or scan (re-index: make Nextcloud notice files added outside it)
	 * @param int|null $rateLimit bytes per second, 0 = unlimited, null = default
	 * @param string $policy update, keep_both or skip
	 * @param bool|null $verify compare checksums after copying (default: on for moves)
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/jobs')]
	public function create(array $sources, string $target = '', string $mode = Job::MODE_COPY, ?int $rateLimit = null, string $policy = Job::POLICY_UPDATE, ?bool $verify = null): DataResponse {
		$userId = $this->requireUser();
		if ($sources === [] || count($sources) > 100) {
			throw new OCSBadRequestException($this->l->t('Choose between 1 and 100 files or folders'));
		}
		$created = [];
		$errors = [];
		foreach ($sources as $source) {
			try {
				$created[] = $this->jobService->create($userId, (string)$source, $target, $mode, $rateLimit, $policy, $verify)->jsonSerialize();
			} catch (ValidationException $e) {
				$errors[] = ['source' => (string)$source, 'message' => $e->getMessage()];
			} catch (AccessDeniedException $e) {
				throw new OCSForbiddenException($e->getMessage());
			}
		}
		if ($created === []) {
			throw new OCSBadRequestException($errors[0]['message'] ?? $this->l->t('Nothing to transfer'));
		}
		return new DataResponse(['jobs' => $created, 'errors' => $errors]);
	}

	/**
	 * pause, resume, cancel or retry (failed files).
	 *
	 * The placeholder must not be called "action": Nextcloud's router reserves that name and drops it.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/jobs/{id}/{operation}', requirements: ['id' => '\d+', 'operation' => 'pause|resume|cancel|retry'])]
	public function control(int $id, string $operation): DataResponse {
		$job = $this->findJob($id);
		try {
			$job = match ($operation) {
				'pause' => $this->jobService->pause($job),
				'resume' => $this->jobService->resume($job),
				'cancel' => $this->jobService->cancel($job),
				'retry' => $this->jobService->retry($job),
				default => throw new OCSBadRequestException('Unknown action'),
			};
		} catch (ValidationException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
		return new DataResponse($job->jsonSerialize());
	}

	/**
	 * Change the speed limit while the transfer runs.
	 *
	 * @param int $rateLimit bytes per second, 0 = unlimited
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/jobs/{id}/rate', requirements: ['id' => '\d+'])]
	public function rate(int $id, int $rateLimit): DataResponse {
		$job = $this->findJob($id);
		try {
			return new DataResponse($this->jobService->setRateLimit($job, $rateLimit)->jsonSerialize());
		} catch (ValidationException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
	}

	/**
	 * Remove a finished transfer from the list.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/jobs/{id}', requirements: ['id' => '\d+'])]
	public function destroy(int $id): DataResponse {
		$job = $this->findJob($id);
		try {
			$this->jobService->delete($job);
		} catch (ValidationException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
		return new DataResponse([]);
	}

	/**
	 * Files of a transfer with a given outcome (failed, skipped or done), with the reason.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/jobs/{id}/items', requirements: ['id' => '\d+'])]
	public function items(int $id, string $status = 'failed', int $limit = 100, int $offset = 0): DataResponse {
		$job = $this->findJob($id);
		if (!isset(self::ITEM_STATUSES[$status])) {
			throw new OCSBadRequestException('Unknown status');
		}
		$items = $this->jobService->listItems($job, self::ITEM_STATUSES[$status], $limit, $offset);
		return new DataResponse(['items' => array_map(static fn (Item $item): array => $item->jsonSerialize(), $items)]);
	}

	private function requireUser(): string {
		if ($this->userId === null || !$this->access->canUse($this->userId)) {
			throw new OCSForbiddenException($this->l->t('You are not allowed to use Bulk Transfer'));
		}
		return $this->userId;
	}

	private function findJob(int $id): Job {
		$userId = $this->requireUser();
		try {
			return $this->jobService->getForUser($userId, $id);
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException($this->l->t('Transfer not found'));
		}
	}
}
