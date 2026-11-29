<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Tests\Integration;

use OCA\BulkTransfer\Db\Item;
use OCA\BulkTransfer\Db\Job;
use OCA\BulkTransfer\Db\JobMapper;
use OCA\BulkTransfer\Db\LockMapper;
use OCA\BulkTransfer\Exception\ValidationException;
use OCA\BulkTransfer\Service\Engine;
use OCA\BulkTransfer\Service\JobService;
use OCA\BulkTransfer\Service\SettingsService;
use OCA\Files_Trashbin\Trash\ITrashManager;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

/**
 * End to end: real users, files and shares; jobs created through the service and run by the engine.
 */
class TransferTest extends DatabaseTestCase {
	private const GROUP = 'bulktransfer-it';
	private const PASSWORD = 'Bulk-Transfer-Integration-2026!';

	private IRootFolder $root;
	private JobService $service;
	private Engine $engine;
	private JobMapper $realJobs;
	/** @var IUser[] */
	private array $users = [];

	protected function setUp(): void {
		parent::setUp();
		// Like a fresh worker slice: Nextcloud's trash bin only works for the first user whose files a
		// process sets up, so start every test with no user set up.
		\OC_Util::tearDownFS();
		$this->root = Server::get(IRootFolder::class);
		$this->service = Server::get(JobService::class);
		$this->engine = Server::get(Engine::class);
		$this->realJobs = Server::get(JobMapper::class);
		$groups = Server::get(IGroupManager::class);
		if (!$groups->groupExists(self::GROUP)) {
			$groups->createGroup(self::GROUP);
		}
		Server::get(SettingsService::class)->setAllowedGroups([self::GROUP]);
	}

	protected function tearDown(): void {
		foreach ($this->users as $user) {
			$user->delete();
		}
		parent::tearDown();
	}

	private function user(string $prefix): IUser {
		$uid = $prefix . '-' . bin2hex(random_bytes(3));
		$user = Server::get(IUserManager::class)->createUser($uid, self::PASSWORD);
		$this->assertInstanceOf(IUser::class, $user);
		Server::get(IGroupManager::class)->get(self::GROUP)?->addUser($user);
		$this->users[] = $user;
		return $user;
	}

	private function files(IUser $user): Folder {
		return $this->root->getUserFolder($user->getUID());
	}

	private function share(IUser $owner, Folder $node, IUser $with): void {
		$manager = Server::get(IShareManager::class);
		$share = $manager->newShare();
		$share->setNode($node)
			->setShareType(IShare::TYPE_USER)
			->setSharedWith($with->getUID())
			->setSharedBy($owner->getUID())
			->setShareOwner($owner->getUID())
			->setPermissions(Constants::PERMISSION_ALL);
		$manager->createShare($share);
	}

	/**
	 * Set up all of a user's mounts from scratch, so shares created moments ago are mounted (Nextcloud
	 * otherwise sets up mounts per path and may rely on a cached list of the user's mounts).
	 */
	private function remount(IUser $user): Folder {
		\OC_Util::tearDownFS();
		$folder = $this->files($user);
		$folder->getDirectoryListing();
		return $folder;
	}

	private function describe(int $jobId): string {
		$job = $this->job($jobId);
		$items = [];
		foreach ([Item::STATUS_FAILED, Item::STATUS_SKIPPED, Item::STATUS_DONE] as $status) {
			foreach ($this->service->listItems($job, $status) as $item) {
				$items[] = $status . ' ' . $item->getRelPath() . ' ' . (string)$item->getError();
			}
		}
		return json_encode(['status' => $job->getStatus(), 'error' => $job->getError(), 'items' => $items], JSON_UNESCAPED_SLASHES) ?: '';
	}

	private function runUntilIdle(): void {
		for ($i = 0; $i < 50; $i++) {
			if (!$this->engine->runSlice('worker:integration:' . getmypid(), 30)) {
				return;
			}
		}
		$this->fail('The engine did not finish');
	}

	private function job(int $id): Job {
		return $this->realJobs->find($id);
	}

	public function testCopyAndMoveWithinOwnFiles(): void {
		$alice = $this->user('alice');
		$home = $this->files($alice);
		$src = $home->newFolder('Photos');
		$src->newFolder('2025')->newFile('a.jpg', str_repeat('A', 300_000));
		$src->newFile('b.txt', 'bee');
		$home->newFolder('Archive');

		$copy = $this->service->create($alice->getUID(), '/Photos', '/Archive', Job::MODE_COPY, 0, Job::POLICY_UPDATE, true);
		$this->runUntilIdle();
		$job = $this->job((int)$copy->getId());
		$this->assertSame(Job::STATUS_COMPLETED, $job->getStatus(), (string)$job->getError());
		$this->assertSame(str_repeat('A', 300_000), $this->fileAt($home, '/Archive/Photos/2025/a.jpg')->getContent());
		$this->assertTrue($home->nodeExists('/Photos/b.txt'), 'copy keeps the originals');

		$home->newFolder('Moved');
		$move = $this->service->create($alice->getUID(), '/Photos', '/Moved', Job::MODE_MOVE);
		$this->runUntilIdle();
		$this->assertSame(Job::STATUS_COMPLETED, $this->job((int)$move->getId())->getStatus());
		$this->assertSame('bee', $this->fileAt($home, '/Moved/Photos/b.txt')->getContent());
		$this->assertFalse($home->nodeExists('/Photos'), 'a move removes the originals');
	}

	public function testTheSameFilesThroughTwoSharesAreNeverDeleted(): void {
		$alice = $this->user('alice');
		$carol = $this->user('carol');
		$project = $this->files($alice)->newFolder('P');
		$sub = $project->newFolder('Sub');
		$sub->newFolder('inner')->newFile('f.txt', 'only copy');
		$this->share($alice, $project, $carol);
		$this->share($alice, $sub, $carol);
		$carolFiles = $this->remount($carol);
		$this->assertTrue($carolFiles->nodeExists('/P/Sub/inner/f.txt'));
		$this->assertTrue($carolFiles->nodeExists('/Sub/inner/f.txt'));

		try {
			$this->service->create($carol->getUID(), '/Sub/inner', '/P/Sub', Job::MODE_MOVE);
			$this->fail('creating the transfer must be refused');
		} catch (ValidationException) {
			// expected: the destination already holds the very same folder
		}
		try {
			$this->service->create($carol->getUID(), '/Sub', '/P', Job::MODE_MOVE);
			$this->fail('moving the top folder of a received share must be refused');
		} catch (ValidationException) {
			// expected
		}

		// Should the overlap appear only after the transfer was created, the engine must refuse too.
		$job = new Job();
		$job->setUserId($carol->getUID());
		$job->setMode(Job::MODE_MOVE);
		$job->setSourcePath('/Sub/inner');
		$job->setTargetPath('/P/Sub');
		$job->setStatus(Job::STATUS_QUEUED);
		$job->setConflictPolicy(Job::POLICY_UPDATE);
		$job->setRateLimit(0);
		$job->setVerify(1);
		$job->setRescanTarget(1);
		$job->setSkipTrash(1);
		$job->setCreatedAt(time());
		$job->setUpdatedAt(time());
		$id = (int)$this->realJobs->insert($job)->getId();
		$this->runUntilIdle();

		$this->assertSame(Job::STATUS_COMPLETED_WITH_ERRORS, $this->job($id)->getStatus(), $this->describe($id));
		$this->assertSame('only copy', $this->fileAt($this->files($alice), '/P/Sub/inner/f.txt')->getContent());
		$failed = $this->service->listItems($this->job($id), Item::STATUS_FAILED);
		$this->assertNotEmpty($failed);
		$this->assertStringContainsString('same file', (string)$failed[0]->getError());
	}

	public function testQuotaIsCheckedForEveryFile(): void {
		$alice = $this->user('alice');
		$carol = $this->user('carol');
		$shared = $this->files($alice)->newFolder('Big');
		$shared->newFile('big.bin', str_repeat('x', 600_000));
		$this->share($alice, $shared, $carol);
		$carol->setQuota('1 MB');
		$inbox = $this->remount($carol)->newFolder('Inbox');
		$created = $this->service->create($carol->getUID(), '/Big/big.bin', '/Inbox', Job::MODE_COPY);
		$id = (int)$created->getId();

		// Plan while there is room, then use the space up before the copy starts (for example
		// another transfer or an upload). Nextcloud does not apply quota to ".part" files itself.
		$this->engine->runSlice('worker:integration:' . getmypid(), 30, fn (): bool => $this->job($id)->getStatus() === Job::STATUS_RUNNING);
		$this->assertSame(Job::STATUS_RUNNING, $this->job($id)->getStatus());
		$inbox->newFile('upload.bin', str_repeat('u', 700_000));
		$this->runUntilIdle();

		$job = $this->job($id);
		$this->assertSame(1, (int)$job->getFilesFailed(), $this->describe($id));
		$this->assertSame(['upload.bin'], array_map(static fn ($n): string => $n->getName(), $inbox->getDirectoryListing()));
		$this->assertStringContainsString('space', (string)$this->service->listItems($job, Item::STATUS_FAILED)[0]->getError());
	}

	public function testReplacedFilesGoToTheTrash(): void {
		$alice = $this->user('alice');
		$home = $this->files($alice);
		$home->newFolder('Src')->newFile('a.txt', 'new content');
		$home->newFolder('Docs')->newFile('a.txt', 'old');

		$created = $this->service->create($alice->getUID(), '/Src/a.txt', '/Docs', Job::MODE_COPY, 0, Job::POLICY_UPDATE);
		$this->runUntilIdle();

		$this->assertSame(Job::STATUS_COMPLETED, $this->job((int)$created->getId())->getStatus());
		$this->assertSame('new content', $this->fileAt($home, '/Docs/a.txt')->getContent());
		$trashed = array_map(static fn ($item): string => $item->getName(), Server::get(ITrashManager::class)->listTrashRoot($alice));
		$this->assertContains('a.txt', $trashed, 'the replaced file can be restored from the trash');
	}

	public function testLosingAccessPausesTheTransfer(): void {
		$alice = $this->user('alice');
		$home = $this->files($alice);
		$home->newFolder('Src')->newFile('a.txt', 'x');
		$home->newFolder('Dst');
		$created = $this->service->create($alice->getUID(), '/Src', '/Dst', Job::MODE_COPY);

		Server::get(IGroupManager::class)->get(self::GROUP)?->removeUser($alice);
		$this->runUntilIdle();

		$job = $this->job((int)$created->getId());
		$this->assertSame(Job::STATUS_PAUSED, $job->getStatus());
		$this->assertStringContainsString('no longer allowed', (string)$job->getError());
		$this->assertFalse($home->nodeExists('/Dst/Src'));
	}

	public function testAJobThatKeepsCrashingTheWorkerIsStopped(): void {
		$id = (int)$this->newJob(Job::STATUS_RUNNING)->getId();
		$this->realJobs->setColumns($id, ['restarts' => 2]);
		// A lease that expired without being released: its holder died.
		$this->now = time() - 400;
		$this->assertTrue($this->locks->acquire(LockMapper::ENGINE, 'worker:elsewhere:1', 300));

		$this->assertTrue($this->engine->runSlice('worker:integration:' . getmypid(), 30));

		$job = $this->job($id);
		$this->assertSame(Job::STATUS_FAILED, $job->getStatus());
		$this->assertSame(3, (int)$job->getRestarts());
		$this->assertStringContainsString('ended unexpectedly', (string)$job->getError());
	}

	public function testSpeedLimitsBelowTheMinimumAreRefused(): void {
		$alice = $this->user('alice');
		$this->files($alice)->newFolder('Src');
		$this->files($alice)->newFolder('Dst');
		$this->expectException(ValidationException::class);
		$this->service->create($alice->getUID(), '/Src', '/Dst', Job::MODE_COPY, 1);
	}

	private function fileAt(Folder $home, string $path): File {
		$node = $home->get($path);
		$this->assertInstanceOf(File::class, $node);
		return $node;
	}
}
