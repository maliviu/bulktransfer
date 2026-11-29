<!--
  - SPDX-FileCopyrightText: 2026 maliviu
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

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
- `occ bulktransfer:create`, `bulktransfer:list`, `bulktransfer:job` and `bulktransfer:worker` commands.

[Unreleased]: https://github.com/maliviu/bulktransfer/commits/main
