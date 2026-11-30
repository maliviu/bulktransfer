<!--
  - SPDX-FileCopyrightText: 2026 maliviu
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project uses
[Semantic Versioning](https://semver.org/).

## [1.0.0] - not released yet

First release.

### Added
- Background copy and move of files and folders between any locations a user can access.
- "Bulk transfer…" action in the Files app (right-click and file actions menu) with destination picker,
  speed limit, conflict policy and optional checksum verification.
- Transfers page with live progress, speed, time left, pause/resume/cancel, speed changes while running,
  retry of failed files and lists of failed or skipped files.
- Admin settings: allowed groups, default speed limit, global speed cap, permanent deletion of moved originals.
- Processing through Nextcloud's cron background jobs, or continuously with the optional
  `occ bulktransfer:worker` service.
- Recovery after interruptions; takeover of transfers left by a crashed worker.
- Indexing and comparison of files already present at the destination but missing from Nextcloud's index.
- Notifications when a transfer finishes or fails.
- Re-index: make Nextcloud notice files added, changed or removed outside it (FTP, directly on the server)
  in a folder and all its subfolders, from the Bulk transfer dialog or with `occ bulktransfer:reindex`.
  The open Files list refreshes by itself when a re-index started from it finishes.
- `occ bulktransfer:create`, `bulktransfer:list`, `bulktransfer:job` and `bulktransfer:worker` commands.

### Security
- Never delete an original when the destination turns out to be the same file through another path
  (a folder shared twice, or different upper/lower case on storages that ignore case).
- Refuse to move the top folder of a share, group folder or external storage.
- Check free space and quota before every file; temporary files use Nextcloud's upload naming, so permission
  masks and server-side encryption treat them like uploads.
- Replaced files go to the trash. Originals in shares received from others always go to the trash. Permanent
  deletion of moved originals is now off by default and is re-checked while a transfer runs.
- The worker runs every slice in a fresh process and re-checks that the user is enabled and allowed, so
  revoked access, shares and permissions apply at once.
- Minimum speed limit of 0.1 MB/s, at most 100 unfinished transfers per user, and transfers that keep crashing
  the worker are stopped instead of blocking the queue.
- Users see generic messages for unexpected errors (details go to the log); worker host names are shown to
  admins only; file names are escaped in `occ` output.

[1.0.0]: https://github.com/maliviu/bulktransfer/releases/tag/v1.0.0
