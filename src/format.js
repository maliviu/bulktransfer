/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { formatFileSize } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'

/** Speeds are entered in MB/s (1 MB = 1,000,000 bytes). */
export const MB = 1000000

export const toMBps = (bytesPerSecond) => (bytesPerSecond > 0 ? Math.round(bytesPerSecond / MB * 10) / 10 : 0)
export const fromMBps = (value) => Math.max(0, Math.round(Number(value || 0) * MB))

export const size = (bytes) => formatFileSize(Math.max(0, bytes || 0), true)
// Speeds in decimal units, the same MB/s the user types in (sizes stay binary, like in the Files app).
export const speed = (bytesPerSecond) => (bytesPerSecond > 0 ? t('bulktransfer', '{size}/s', { size: formatFileSize(bytesPerSecond, true, false, true) }) : '')
export const count = (value) => Number(value || 0).toLocaleString()

/**
 * "2 h 5 min", "12 min", "40 s"
 *
 * @param {number} seconds duration
 */
export function duration(seconds) {
	if (!Number.isFinite(seconds) || seconds <= 0) {
		return ''
	}
	const s = Math.round(seconds)
	if (s < 60) {
		return t('bulktransfer', '{n} s', { n: s })
	}
	const minutes = Math.round(s / 60)
	if (minutes < 60) {
		return t('bulktransfer', '{n} min', { n: minutes })
	}
	return t('bulktransfer', '{h} h {m} min', { h: Math.floor(minutes / 60), m: minutes % 60 })
}

export const STATUS_LABELS = {
	queued: () => t('bulktransfer', 'Waiting'),
	planning: () => t('bulktransfer', 'Preparing'),
	running: () => t('bulktransfer', 'Running'),
	paused: () => t('bulktransfer', 'Paused'),
	cancelling: () => t('bulktransfer', 'Cancelling'),
	completed: () => t('bulktransfer', 'Done'),
	completed_with_errors: () => t('bulktransfer', 'Done with errors'),
	failed: () => t('bulktransfer', 'Failed'),
	cancelled: () => t('bulktransfer', 'Cancelled'),
}

export const ACTION_LABELS = {
	planning: () => t('bulktransfer', 'Listing files'),
	rescanning: () => t('bulktransfer', 'Indexing existing files at the destination'),
	creating: () => t('bulktransfer', 'Creating folder'),
	copying: () => t('bulktransfer', 'Copying'),
	verifying: () => t('bulktransfer', 'Checking the copy'),
	comparing: () => t('bulktransfer', 'Comparing with the existing file'),
	deleting: () => t('bulktransfer', 'Removing the original'),
	moving: () => t('bulktransfer', 'Moving'),
	cleaning: () => t('bulktransfer', 'Removing empty folders'),
	indexing: () => t('bulktransfer', 'Checking folder'),
	sizing: () => t('bulktransfer', 'Updating folder sizes'),
}

export const ACTIVE_STATUSES = ['queued', 'planning', 'running', 'paused', 'cancelling']

export const basename = (path) => (path || '').split('/').filter(Boolean).pop() || '/'
