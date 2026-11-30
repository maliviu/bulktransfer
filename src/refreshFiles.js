/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Refresh the Files list when a re-index started from this page finishes, so the files it found and the new
 * folder sizes show up without "Reload content".
 */
import { emit } from '@nextcloud/event-bus'
import { getClient, getDefaultPropfind, getRootPath, resultToNode } from '@nextcloud/files/dav'
import { listActiveJobs } from './api.js'

/** job id → re-indexed path */
const watched = new Map()
let timer = null

/**
 * @param {Array<{id: number, mode: string, sourcePath: string}>} jobs jobs just created
 */
export function watchReindexes(jobs) {
	for (const job of jobs) {
		if (job.mode === 'scan') {
			watched.set(job.id, job.sourcePath)
		}
	}
	schedule()
}

function schedule() {
	if (timer === null && watched.size > 0) {
		timer = setTimeout(check, document.hidden ? 15000 : 4000)
	}
}

async function check() {
	let active
	try {
		active = new Set((await listActiveJobs()).map((job) => job.id))
	} catch (error) {
		if (error?.response?.status === 401) {
			watched.clear() // logged out
		}
		active = null
	}
	if (active !== null) {
		const finished = [...watched].filter(([id]) => !active.has(id)).map(([id, path]) => {
			watched.delete(id)
			return path
		})
		if (finished.length > 0) {
			await refreshIfShown(finished)
		}
	}
	timer = null
	schedule()
}

/** Whether `path` is `folder` or inside it. */
const within = (path, folder) => folder === '/' || path === folder || path.startsWith(folder + '/')

/**
 * Reload the folder that is open if it is one of the re-indexed folders, inside one, or above one (its sizes changed).
 *
 * @param {string[]} paths re-indexed paths
 */
async function refreshIfShown(paths) {
	const query = window.OCP?.Files?.Router?.query ?? {}
	if (typeof query.dir !== 'string') {
		return
	}
	const dir = query.dir.length > 1 ? query.dir.replace(/\/+$/, '') : '/'
	if (!paths.some((path) => within(dir, path) || within(path, dir))) {
		return
	}
	try {
		const result = await getClient().stat(getRootPath() + dir, { details: true, data: getDefaultPropfind() })
		// The Files app reloads the list when the folder it shows is updated, like after "Reload content".
		emit('files:node:updated', resultToNode(result.data))
	} catch {
		// The folder is gone or not reachable: nothing to refresh.
	}
}
