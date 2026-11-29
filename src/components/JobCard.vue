<!--
  - SPDX-FileCopyrightText: 2026 maliviu
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<li class="job" :class="'job--' + job.status">
		<div class="job__head">
			<NcIconSvgWrapper class="job__icon" :path="icon" />
			<div class="job__title">
				<strong :title="job.sourcePath">{{ name }}</strong>
				<span class="job__route">
					<template v-if="isScan">
						{{ t('bulktransfer', 'Re-index') }}
						<span :title="job.sourcePath">{{ job.sourcePath }}</span>
					</template>
					<template v-else>
						{{ job.mode === 'move' ? t('bulktransfer', 'Move') : t('bulktransfer', 'Copy') }}
						<span :title="job.sourcePath">{{ sourceFolder }}</span>
						→
						<span :title="job.targetPath">{{ job.targetPath }}</span>
					</template>
					<span v-if="showOwner"> · {{ job.userId }}</span>
				</span>
			</div>
			<span class="job__status">{{ statusLabel }}</span>
		</div>

		<NcProgressBar class="job__bar"
			:value="percent"
			size="medium"
			:error="job.status === 'failed' || job.filesFailed > 0" />

		<div v-if="isScan" class="job__stats">
			<span>{{ n('bulktransfer', '{done} of %n folder checked', '{done} of %n folders checked', job.foldersTotal, { done: count(job.foldersDone) }) }}</span>
			<span>{{ n('bulktransfer', '%n file', '%n files', job.filesFound) }}</span>
			<span>{{ n('bulktransfer', '%n new', '%n new', job.newEntries) }}</span>
			<span v-if="job.foldersFailed > 0" class="job__failed">{{ n('bulktransfer', '%n folder could not be read', '%n folders could not be read', job.foldersFailed) }}</span>
		</div>
		<div v-else class="job__stats">
			<span>{{ t('bulktransfer', '{done} of {total}', { done: size(bytesDone), total: size(job.bytesTotal) }) }} ({{ percent }} %)</span>
			<span>{{ n('bulktransfer', '{done} of %n file', '{done} of %n files', job.filesTotal, { done: count(job.filesDone + job.filesSkipped) }) }}</span>
			<span v-if="job.filesSkipped > 0">{{ n('bulktransfer', '%n skipped', '%n skipped', job.filesSkipped) }}</span>
			<span v-if="job.filesFailed > 0" class="job__failed">{{ n('bulktransfer', '%n failed', '%n failed', job.filesFailed) }}</span>
			<span v-if="isRunning && job.speed > 0">{{ speed(job.speed) }}</span>
			<span v-if="isRunning && eta">{{ t('bulktransfer', 'about {time} left', { time: eta }) }}</span>
			<span>{{ t('bulktransfer', 'Limit: {limit}', { limit: limitLabel }) }}</span>
		</div>

		<p v-if="isRunning && job.currentAction" class="job__current">
			{{ actionLabel }}<template v-if="job.currentPath">: <span :title="job.currentPath">{{ basename(job.currentPath) }}</span></template>
			<template v-if="job.currentTotal > 0"> ({{ size(job.currentBytes) }} / {{ size(job.currentTotal) }})</template>
		</p>
		<NcNoteCard v-if="job.error" :type="job.status === 'failed' ? 'error' : 'warning'" :text="job.error" />

		<div class="job__actions">
			<NcButton v-if="canPause" :disabled="busy" @click="act('pause')">
				<template #icon><NcIconSvgWrapper :path="mdiPause" /></template>
				{{ t('bulktransfer', 'Pause') }}
			</NcButton>
			<NcButton v-if="job.status === 'paused'" :disabled="busy" variant="primary" @click="act('resume')">
				<template #icon><NcIconSvgWrapper :path="mdiPlay" /></template>
				{{ t('bulktransfer', 'Resume') }}
			</NcButton>
			<NcButton v-if="canRetry" :disabled="busy" @click="act('retry')">
				<template #icon><NcIconSvgWrapper :path="mdiRestart" /></template>
				{{ job.filesFailed > 0 ? (isScan ? t('bulktransfer', 'Retry failed folders') : t('bulktransfer', 'Retry failed files')) : t('bulktransfer', 'Retry') }}
			</NcButton>
			<NcButton v-if="canCancel" :disabled="busy" variant="tertiary" @click="cancel">
				<template #icon><NcIconSvgWrapper :path="mdiCancel" /></template>
				{{ t('bulktransfer', 'Cancel') }}
			</NcButton>
			<NcButton v-if="job.filesFailed > 0" variant="tertiary" @click="toggleItems('failed')">
				{{ itemsStatus === 'failed' ? t('bulktransfer', 'Hide failed') : t('bulktransfer', 'Show failed') }}
			</NcButton>
			<NcButton v-if="job.filesSkipped > 0" variant="tertiary" @click="toggleItems('skipped')">
				{{ itemsStatus === 'skipped' ? t('bulktransfer', 'Hide skipped') : t('bulktransfer', 'Show skipped') }}
			</NcButton>

			<NcActions :force-name="false" class="job__more">
				<NcActionInput v-if="!isFinished && !isScan"
					type="number"
					v-model="rateInput"
					:label="t('bulktransfer', 'Speed limit in MB/s (0 = unlimited)')"
					@submit="changeRate">
					<template #icon><NcIconSvgWrapper :path="mdiSpeedometer" /></template>
				</NcActionInput>
				<NcActionButton v-if="isFinished" :close-after-click="true" @click="remove">
					<template #icon><NcIconSvgWrapper :path="mdiDelete" /></template>
					{{ t('bulktransfer', 'Remove from list') }}
				</NcActionButton>
			</NcActions>
		</div>

		<ItemList v-if="itemsStatus" :job-id="job.id" :status="itemsStatus" />
	</li>
</template>

<script setup>
import { computed, ref } from 'vue'
import { mdiCancel, mdiContentCopy, mdiDelete, mdiFolderMove, mdiFolderRefresh, mdiPause, mdiPlay, mdiRestart, mdiSpeedometer } from '@mdi/js'
import { showConfirmation, showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar'
import ItemList from './ItemList.vue'
import { controlJob, deleteJob, errorMessage, setJobRate } from '../api.js'
import { ACTION_LABELS, STATUS_LABELS, basename, count, duration, fromMBps, size, speed, toMBps } from '../format.js'

const props = defineProps({
	job: { type: Object, required: true },
	showOwner: { type: Boolean, default: false },
})
const emit = defineEmits(['changed'])

const busy = ref(false)
const rateInput = ref(String(toMBps(props.job.rateLimit)))
const itemsStatus = ref(null)

const name = computed(() => basename(props.job.sourcePath))
const isScan = computed(() => props.job.mode === 'scan')
const icon = computed(() => ({ move: mdiFolderMove, scan: mdiFolderRefresh })[props.job.mode] ?? mdiContentCopy)
const sourceFolder = computed(() => props.job.sourcePath.slice(0, props.job.sourcePath.length - name.value.length - 1) || '/')
const statusLabel = computed(() => (STATUS_LABELS[props.job.status] ?? (() => props.job.status))())
const actionLabel = computed(() => (ACTION_LABELS[props.job.currentAction] ?? (() => props.job.currentAction))())
const isRunning = computed(() => ['planning', 'running', 'cancelling'].includes(props.job.status))
const isFinished = computed(() => ['completed', 'completed_with_errors', 'failed', 'cancelled'].includes(props.job.status))
const canPause = computed(() => ['queued', 'planning', 'running'].includes(props.job.status))
const canCancel = computed(() => ['queued', 'planning', 'running', 'paused'].includes(props.job.status))
const canRetry = computed(() => props.job.status === 'failed' || (props.job.status === 'completed_with_errors' && props.job.filesFailed > 0))
const bytesDone = computed(() => props.job.progressBytes)
const percent = computed(() => {
	if (props.job.status === 'completed') {
		return 100
	}
	if (isScan.value) {
		// the number of folders grows while they are discovered, so stay below 100 % until done
		return props.job.foldersTotal > 0 ? Math.min(99, Math.floor(100 * props.job.foldersDone / props.job.foldersTotal)) : 0
	}
	if (props.job.bytesTotal > 0) {
		return Math.floor(100 * bytesDone.value / props.job.bytesTotal)
	}
	return props.job.filesTotal > 0 ? Math.floor(100 * (props.job.filesDone + props.job.filesSkipped) / props.job.filesTotal) : 0
})
const eta = computed(() => (props.job.speed > 0 ? duration((props.job.bytesTotal - bytesDone.value) / props.job.speed) : ''))
const limitLabel = computed(() => (props.job.rateLimit > 0 ? speed(props.job.rateLimit) : t('bulktransfer', 'none')))

async function act(action) {
	busy.value = true
	try {
		await controlJob(props.job.id, action)
		emit('changed')
	} catch (error) {
		showError(errorMessage(error, t('bulktransfer', 'Could not update the transfer')))
	} finally {
		busy.value = false
	}
}

async function cancel() {
	const confirmed = await showConfirmation({
		name: t('bulktransfer', 'Cancel transfer'),
		text: {
			move: t('bulktransfer', 'Files that were already moved stay at the destination; the rest stays where it is.'),
			scan: t('bulktransfer', 'Files found so far stay visible in Nextcloud.'),
		}[props.job.mode] ?? t('bulktransfer', 'Files that were already copied stay at the destination.'),
		labelConfirm: t('bulktransfer', 'Cancel transfer'),
		labelReject: t('bulktransfer', 'Keep going'),
		severity: 'warning',
	})
	if (confirmed) {
		await act('cancel')
	}
}

async function changeRate() {
	try {
		await setJobRate(props.job.id, fromMBps(rateInput.value))
		emit('changed')
	} catch (error) {
		showError(errorMessage(error, t('bulktransfer', 'Could not change the speed limit')))
	}
}

async function remove() {
	try {
		await deleteJob(props.job.id)
		emit('changed')
	} catch (error) {
		showError(errorMessage(error, t('bulktransfer', 'Could not remove the transfer')))
	}
}

function toggleItems(status) {
	itemsStatus.value = itemsStatus.value === status ? null : status
}
</script>

<style scoped>
.job {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: 12px 16px;
	margin-bottom: 12px;
	background: var(--color-main-background);
}
.job__head {
	display: flex;
	align-items: center;
	gap: 12px;
}
.job__title {
	display: flex;
	flex-direction: column;
	min-width: 0;
	flex: 1;
}
.job__title strong,
.job__route {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.job__route {
	color: var(--color-text-maxcontrast);
}
.job__status {
	font-weight: bold;
	white-space: nowrap;
}
.job--failed .job__status,
.job__failed {
	color: var(--color-error-text);
}
.job--completed .job__status {
	color: var(--color-success-text);
}
.job__bar {
	margin: 10px 0 6px;
}
.job__stats {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 16px;
	color: var(--color-text-maxcontrast);
}
.job__current {
	margin-top: 4px;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.job__actions {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	margin-top: 10px;
}
.job__more {
	margin-inline-start: auto;
}
</style>
