<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BulkTransfer\Tests\Integration;

use OCA\BulkTransfer\Db\Job;
use OCA\BulkTransfer\Db\JobMapper;
use OCA\BulkTransfer\Exception\ValidationException;
use OCA\BulkTransfer\Service\Engine;
use OCA\BulkTransfer\Service\JobService;
use OCA\BulkTransfer\Service\SettingsService;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;

/**
 * Re-index jobs: files written straight to the data directory (as FTP would) become visible.
 */
class ReindexTest extends DatabaseTestCase {
	private const GROUP = 'bulktransfer-it';

	private JobService $service;
	private Engine $engine;
	private JobMapper $realJobs;
	private IUser $user;
	private Folder $home;
	private string $disk;

	protected function setUp(): void {
		parent::setUp();
		\OC_Util::tearDownFS();
		$this->service = Server::get(JobService::class);
		$this->engine = Server::get(Engine::class);
		$this->realJobs = Server::get(JobMapper::class);
		$groups = Server::get(IGroupManager::class);
		if (!$groups->groupExists(self::GROUP)) {
			$groups->createGroup(self::GROUP);
		}
		Server::get(SettingsService::class)->setAllowedGroups([self::GROUP]);

		$user = Server::get(IUserManager::class)->createUser('ftp-' . bin2hex(random_bytes(3)), 'Bulk-Transfer-Integration-2026!');
		$this->assertInstanceOf(IUser::class, $user);
		$groups->get(self::GROUP)?->addUser($user);
		$this->user = $user;
		$this->home = Server::get(IRootFolder::class)->getUserFolder($user->getUID());
		$this->disk = rtrim(Server::get(IConfig::class)->getSystemValueString('datadirectory'), '/') . '/' . $user->getUID() . '/files';
	}

	protected function tearDown(): void {
		$this->user->delete();
		parent::tearDown();
	}

	/** Write a file the way an FTP upload would: straight to disk, behind Nextcloud's back. */
	private function writeOnDisk(string $path, string $content): void {
		$full = $this->disk . '/' . $path;
		if (!is_dir(dirname($full))) {
			mkdir(dirname($full), 0770, true);
		}
		file_put_contents($full, $content);
	}

	/** @return string[] names Nextcloud lists in a folder (what users see) */
	private function listing(string $path): array {
		$folder = $this->home->get($path);
		$this->assertInstanceOf(Folder::class, $folder);
		$names = array_map(static fn ($node): string => $node->getName(), $folder->getDirectoryListing());
		sort($names);
		return $names;
	}

	/** Size as stored in Nextcloud's file index. */
	private function indexedSize(string $path): int {
		$node = $this->home->get($path);
		$entry = $node->getStorage()->getCache()->get($node->getInternalPath());
		$this->assertNotFalse($entry);
		return (int)$entry->getSize();
	}

	private function indexedEtag(string $path): string {
		$node = $this->home->get($path);
		$entry = $node->getStorage()->getCache()->get($node->getInternalPath());
		$this->assertNotFalse($entry);
		return (string)$entry->getEtag();
	}

	private function reindex(string $path): Job {
		$created = $this->service->create($this->user->getUID(), $path, '', Job::MODE_SCAN);
		for ($i = 0; $i < 50 && $this->engine->runSlice('worker:integration:' . getmypid(), 30); $i++) {
			// until there is nothing left to do
		}
		return $this->realJobs->find((int)$created->getId());
	}

	public function testFilesWrittenOnDiskBecomeVisible(): void {
		$this->home->newFolder('Drop');
		$this->home->newFolder('Other')->newFile('o.txt', 'xyz');
		$this->writeOnDisk('Drop/a.txt', str_repeat('a', 10));
		$this->writeOnDisk('Drop/sub/b.bin', str_repeat('b', 200));
		$this->writeOnDisk('Drop/sub/deeper/c.bin', str_repeat('c', 3000));
		$this->assertSame([], $this->listing('/Drop'), 'not visible before re-indexing');
		$rootEtag = $this->indexedEtag('/');

		$job = $this->reindex('/Drop');

		$this->assertSame(Job::STATUS_COMPLETED, $job->getStatus(), (string)$job->getError());
		$this->assertSame(['a.txt', 'sub'], $this->listing('/Drop'));
		$this->assertSame(['b.bin', 'deeper'], $this->listing('/Drop/sub'));
		$this->assertSame(['c.bin'], $this->listing('/Drop/sub/deeper'));

		$this->assertSame(3000, $this->indexedSize('/Drop/sub/deeper'));
		$this->assertSame(3200, $this->indexedSize('/Drop/sub'));
		$this->assertSame(3210, $this->indexedSize('/Drop'));
		$this->assertSame(3213, $this->indexedSize('/'), 'the size change reaches the folders above (quota)');
		$this->assertNotSame($rootEtag, $this->indexedEtag('/'), 'sync clients see that something changed below');

		$data = $job->jsonSerialize();
		$this->assertSame(3, $data['foldersTotal']);
		$this->assertSame(3, $data['foldersDone']);
		$this->assertSame(3, $data['filesFound']);
		$this->assertSame(5, $data['newEntries'], 'a.txt, sub, b.bin, deeper, c.bin');
	}

	public function testASiblingWithUnknownSizeDoesNotSpoilTheTotal(): void {
		$this->home->newFolder('Drop');
		$other = $this->home->newFolder('Other');
		$other->newFile('o.txt', 'xyz');
		// Another folder that Nextcloud never finished scanning (its size is unknown).
		$other->getStorage()->getCache()->update($other->getId(), ['size' => -1]);
		$this->writeOnDisk('Drop/a.txt', str_repeat('a', 10));

		$job = $this->reindex('/Drop');

		$this->assertSame(Job::STATUS_COMPLETED, $job->getStatus(), (string)$job->getError());
		$this->assertSame(10, $this->indexedSize('/Drop'));
		$this->assertSame(13, $this->indexedSize('/'), 'only the difference is added; the total does not become unknown');
	}

	public function testFilesRemovedOnDiskDisappear(): void {
		$this->home->newFolder('Drop')->newFile('gone.txt', 'bye');
		$this->assertSame(['gone.txt'], $this->listing('/Drop'));
		unlink($this->disk . '/Drop/gone.txt');

		$job = $this->reindex('/Drop');

		$this->assertSame(Job::STATUS_COMPLETED, $job->getStatus(), (string)$job->getError());
		$this->assertSame([], $this->listing('/Drop'));
		$this->assertSame(0, $this->indexedSize('/Drop'));
		$this->assertSame(0, $this->indexedSize('/'));
	}

	public function testUnchangedFoldersStayAsTheyAre(): void {
		$drop = $this->home->newFolder('Drop');
		$drop->newFolder('sub')->newFile('x.txt', 'xx');
		$etag = $this->home->get('/Drop')->getEtag();

		$job = $this->reindex('/Drop');

		$this->assertSame(Job::STATUS_COMPLETED, $job->getStatus(), (string)$job->getError());
		$this->assertSame(0, $job->jsonSerialize()['newEntries']);
		$this->assertSame($etag, $this->home->get('/Drop')->getEtag(), 'nothing changed, so sync clients see nothing new');
		$this->assertSame(2, $this->indexedSize('/Drop'));
	}

	public function testASingleChangedFile(): void {
		$this->home->newFolder('Drop')->newFile('doc.txt', 'short');
		file_put_contents($this->disk . '/Drop/doc.txt', 'a much longer text');

		$job = $this->reindex('/Drop/doc.txt');

		$this->assertSame(Job::STATUS_COMPLETED, $job->getStatus(), (string)$job->getError());
		$this->assertSame(18, $this->indexedSize('/Drop/doc.txt'));
		$this->assertSame(18, $this->indexedSize('/Drop'));
		$this->assertSame(18, $this->indexedSize('/'));
	}

	public function testRefusesTheWholeFilesFolderAndUnknownPaths(): void {
		try {
			$this->service->create($this->user->getUID(), '/', '', Job::MODE_SCAN);
			$this->fail('re-indexing "/" must be refused');
		} catch (ValidationException) {
			// expected
		}
		$this->expectException(ValidationException::class);
		$this->service->create($this->user->getUID(), '/does-not-exist', '', Job::MODE_SCAN);
	}
}
