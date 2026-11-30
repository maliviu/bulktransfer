/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Adds "Bulk transfer…" to the file actions of the Files app.
 */
import { mdiSwapHorizontal } from '@mdi/js'
import { Permission, registerFileAction } from '@nextcloud/files'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { createApp } from 'vue'
import NewTransferDialog from './components/NewTransferDialog.vue'
import { watchReindexes } from './refreshFiles.js'

const config = loadState('bulktransfer', 'files-config', null)

/**
 * Show the dialog and wait until it is closed.
 *
 * @param {import('@nextcloud/files').INode[]} nodes selected files and folders
 * @param {import('@nextcloud/files').IFolder|undefined} folder the folder that is open
 */
function openDialog(nodes, folder) {
	return new Promise((resolve) => {
		const element = document.createElement('div')
		document.body.appendChild(element)
		const app = createApp(NewTransferDialog, {
			nodes: nodes.map((node) => ({
				path: node.path,
				name: node.displayname || node.basename,
				isFolder: node.type === 'folder',
				canDelete: (node.permissions & Permission.DELETE) !== 0,
			})),
			currentDir: folder?.path || '/',
			config,
			onClose: (jobs) => {
				app.unmount()
				element.remove()
				if (Array.isArray(jobs)) {
					watchReindexes(jobs)
				}
				resolve()
			},
		})
		app.mount(element)
	})
}

if (config?.canUse) {
	registerFileAction({
		id: 'bulktransfer',
		displayName: () => t('bulktransfer', 'Bulk transfer…'),
		title: () => t('bulktransfer', 'Copy or move in the background with a speed limit and progress, or re-index files added outside Nextcloud'),
		iconSvgInline: () => `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="${mdiSwapHorizontal}"/></svg>`,
		enabled: ({ nodes }) => nodes.length > 0
			&& nodes.length <= 100
			&& nodes.every((node) => (node.root ?? '').startsWith('/files/') && (node.permissions & Permission.READ) !== 0),
		exec: async ({ nodes, folder }) => {
			await openDialog(nodes, folder)
			return null
		},
		execBatch: async ({ nodes, folder }) => {
			await openDialog(nodes, folder)
			return nodes.map(() => null)
		},
		order: 16,
	})
}
