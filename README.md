<!--
  - SPDX-FileCopyrightText: 2026 maliviu
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Bulk Transfer for Nextcloud

Copy or move large folders between any two places in Nextcloud as a **background job**: with a speed
limit, live progress, pause/resume/cancel, and automatic recovery after interruptions.

Moving tens of gigabytes through the Files app runs inside a single web request. When the request times
out (or the browser is closed) the move stops halfway, leaving files at the destination that Nextcloud
does not know about. Bulk Transfer does the same work in the background, one file at a time, and
remembers where it was.

![Transfers page with a running and a finished transfer](screenshots/transfers.png)

| Start from the Files app | Choose what to do |
|---|---|
| ![The “Bulk transfer…” entry in the Files app's right-click menu](screenshots/files-menu.png) | ![The dialog: copy, move or re-index, with destination, speed limit and conflict options](screenshots/dialog.png) |

## Features

- **Background processing**: start a transfer and close the browser; it keeps going.
- **Anywhere to anywhere**: your files, group folders, shares and external storages, as long as you have
  the permissions. Everything goes through Nextcloud's file layer, so permissions, quotas, encryption and
  access control rules apply.
- **Speed limit** per transfer (MB/s), changeable while it runs, plus an optional global cap set by the admin.
- **Progress**: files and bytes done, current file, speed and estimated time left.
- **Pause, resume, cancel, retry failed files** from the web page or the command line.
- **Survives interruptions**: after a crash, reboot or maintenance window the transfer continues where it stopped.
- **Safe moves**: each file is copied and checked before its original is deleted. Optionally every copy is
  read back and compared by checksum (on by default for moves).
- **Conflict handling**: skip identical files and replace different ones, keep both (`name (2).ext`), or never
  touch existing files.
- **Recovers half-finished moves**: files that already exist at the destination but are missing from
  Nextcloud's index (for example after an interrupted move in the web UI) are indexed and compared instead
  of being copied again, and get their original modification dates back.
- **Re-index**: make Nextcloud show files that were added, changed or removed outside it, for example
  uploaded over FTP or copied directly on the server, in the selected folders and all their subfolders.
  Runs in the background like a transfer, with progress, pause and cancel.
- **Notifications** when a transfer finishes or fails.

## Requirements

- Nextcloud 33, 34 or 35
- PHP 8.2 or later
- Background jobs set to **Cron** (Administration settings → Basic settings), or the dedicated worker below.
  Transfers are not processed in AJAX or Webcron mode because those only run during page loads.

## Using it

1. In **Files**, select one or more files or folders, right-click and choose **Bulk transfer…**
   (also available in the file actions menu).
2. Choose copy or move, the destination folder, a speed limit (0 = unlimited) and what to do with files that
   already exist, then start.
3. Follow the transfer on the **Bulk Transfer** page (app menu). You get a notification when it is done.

Selecting several items creates one transfer per item.

### Re-index

Nextcloud only knows about files that came in through Nextcloud. Files put into a folder another way (FTP,
SMB, rsync or a copy on the server itself) stay invisible in Files, sync clients and search until the folder is
re-indexed. Choose **Re-index** in the Bulk transfer dialog: the selected folders and everything below them
are checked on the server, new files show up as soon as their folder has been checked, removed files
disappear, and folder sizes and quota are updated. When the re-index is done, the Files page you started it
from refreshes by itself if it shows that folder, a folder inside it or one above it. Re-index after the upload has finished; files that are
still being written are indexed with the size they had at that moment.

From the command line: `occ bulktransfer:reindex <user> <folder>`.

## Administration

**Administration settings → Bulk Transfer**:

| Setting | Default | Meaning |
|---|---|---|
| Groups that may use Bulk Transfer | `admin` | Administrators can always use it. |
| Maximum speed of any transfer | unlimited | A cap for all transfers, whatever their own limit. |
| Default speed limit for new transfers | unlimited | Pre-filled in the dialog. |
| Delete originals permanently when moving | off | When on, each moved original is deleted without going to the trash (only after its copy was checked). Originals in folders shared with the user by someone else always go to the trash. |

### Dedicated worker (recommended for large transfers)

With Cron only, transfers run in slices of up to four minutes each time cron fires (usually every five
minutes). A dedicated worker processes them continuously and picks up interrupted transfers immediately.
Install [`docs/nextcloud-bulktransfer.service`](docs/nextcloud-bulktransfer.service) as a systemd service
(adjust the user, PHP binary and Nextcloud path first):

```sh
sudo cp docs/nextcloud-bulktransfer.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now nextcloud-bulktransfer
```

While the worker runs, the cron job leaves transfers to it. The worker starts a separate short-lived process
for each slice of work (so permission changes apply right away), restarts itself every hour on purpose
(systemd starts a fresh process) and pauses while Nextcloud is in maintenance mode.

### Command line

| Command | Purpose |
|---|---|
| `occ bulktransfer:create <user> <source> <target> [--move] [--speed=MB/s] [--policy=update\|keep_both\|skip] [--verify\|--no-verify] [--no-rescan]` | Queue a transfer as a user (their permissions apply). Paths are relative to the user's files, e.g. `/Photos/2025` → `/Archive`. |
| `occ bulktransfer:list [--all] [--user=<user>] [--output=json]` | Show transfers (`--all` includes finished ones). |
| `occ bulktransfer:job show\|pause\|resume\|cancel\|retry\|speed\|delete\|failed\|skipped <id> [--speed=MB/s]` | Inspect or control one transfer. `failed` / `skipped` list the affected files with reasons. |
| `occ bulktransfer:reindex <user> <folder>` | Queue a re-index of a folder (or file) as a user. |
| `occ bulktransfer:worker [--once] [--stop-after=3600] [--idle-sleep=5]` | Run the worker (see above). |

## How it works and limitations

- A transfer first lists the source (and, unless disabled, indexes files already present at the destination),
  then processes one file at a time. Progress is saved continuously; a stopped transfer resumes with the next
  unfinished file.
- A file that was interrupted mid-copy is copied again from the start. Partial files are written under a
  hidden temporary name (`.bulktransfer-*.part`) and renamed when complete, so nobody sees half-written files.
- Pausing finishes the current file first, unless more than 1 GiB of it is left; then it stops at once and
  that file restarts later.
- A move within the same storage is a plain rename and keeps everything (shares, versions, tags, comments).
  A move to another storage or group folder copies the files, so, as with Nextcloud's own cross-storage moves,
  **file versions, shares, tags and comments are not carried over**.
- Storages mounted *inside* the source folder (shares, external storages) are not entered; they are listed as
  skipped.
- The top folder of a share, group folder or external storage cannot be moved (that would empty it for everyone
  who has access); copy it, or move the items inside it.
- Files replaced at the destination ("replace different ones") are moved to the trash first.
- When moving, two items in one folder whose names differ only in upper/lower case are not both moved (storages
  that ignore case would merge them); the second one is skipped with an explanation.
- Free space and quota at the destination are checked before every file.
- Re-indexing reads every folder once; folders whose contents changed are read a second time to update
  their sizes. Storages mounted inside the folder (shares, external storages) are not re-indexed.
- Only one transfer is processed at a time, in the order they were started. Each user can have up to 100
  unfinished transfers. Speed limits are 0 (unlimited) or at least 0.1 MB/s.
- Permissions are checked again for every slice of work (at least once a minute with the worker): a transfer
  stops when its user is disabled or loses access to the app, and revoked shares apply to it right away.
- If the process working on a transfer dies three times in a row (for example out of memory), the transfer is
  stopped so the others can continue; retry it after fixing the cause.
- With Cron only: if the server crashes in the middle of a slice, Nextcloud can keep that background job
  locked for up to 12 hours before running it again. The dedicated worker does not have this delay.

## Development

```sh
composer install          # PHP tools (PHPUnit, Psalm, coding standard)
npm ci && npm run build   # frontend → js/
composer test:unit        # unit tests
composer psalm            # static analysis
composer cs:check         # coding standard
make appstore             # release archive in build/artifacts/
```

Integration tests run against a real Nextcloud server and database; see
[`tests/Integration`](tests/Integration) and the GitHub Actions workflows.

## License

[AGPL-3.0-or-later](LICENSES/AGPL-3.0-or-later.txt)
