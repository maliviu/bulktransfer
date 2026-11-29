<?php

/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Psalm stub for the optional integration with the shipped files_trashbin app.
 */

namespace OCA\Files_Trashbin\Trash;

interface ITrashManager {
	public function pauseTrash();

	public function resumeTrash();
}
