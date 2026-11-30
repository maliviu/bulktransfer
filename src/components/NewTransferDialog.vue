<!--
  - SPDX-FileCopyrightText: 2026 maliviu
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :open="true"
		:name="t('bulktransfer', 'Bulk transfer')"
		size="normal"
		@update:open="(open) => !open && emit('close', false)">
		<form class="transfer" @submit.prevent="submit">
			<p class="transfer__what">
				<template v-if="nodes.length === 1">
					<strong>{{ nodes[0].name }}</strong>
				</template>
				<template v-else>
					{{ n('bulktransfer', '%n item selected', '%n items selected', nodes.length) }}
				</template>
			</p>

			<fieldset class="transfer__group">
				<legend>{{ t('bulktransfer', 'What to do') }}</legend>
				<NcCheckboxRadioSwitch v-model="mode" type="radio" value="copy" name="bt-mode">
					{{ t('bulktransfer', 'Copy (keep the originals)') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-model="mode"
					type="radio"
					value="move"
					name="bt-mode"
					:disabled="!canMove">
					{{ t('bulktransfer', 'Move (remove the originals after checking each copy)') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-model="mode" type="radio" value="scan" name="bt-mode">
					{{ t('bulktransfer', 'Re-index (show files added outside Nextcloud, for example by FTP)') }}
				</NcCheckboxRadioSwitch>
				<p v-if="!canMove" class="transfer__note">
					{{ t('bulktransfer', 'You cannot delete some of the selected items, so they can only be copied.') }}
				</p>
			</fieldset>

			<NcNoteCard v-if="isScan" type="info">
				{{ t('bulktransfer', 'Nextcloud only shows files that were added through Nextcloud. Re-indexing goes through the selected folders and all their subfolders on the server, so files added, changed or removed there by other means (FTP, directly on the server) show up correctly. Nothing is copied or moved.') }}
			</NcNoteCard>

			<template v-if="!isScan">
				<div class="transfer__group transfer__destination">
					<span class="transfer__label">{{ t('bulktransfer', 'Destination folder') }}</span>
					<code v-if="target">{{ target }}</code>
					<span v-else class="transfer__note">{{ t('bulktransfer', 'Not chosen yet') }}</span>
					<NcButton @click="pickTarget">
						<template #icon><NcIconSvgWrapper :path="mdiFolderOpen" /></template>
						{{ target ? t('bulktransfer', 'Change…') : t('bulktransfer', 'Choose folder…') }}
					</NcButton>
				</div>

				<NcTextField v-model="speedInput"
					class="transfer__group"
					type="number"
					min="0"
					step="1"
					:label="t('bulktransfer', 'Speed limit in MB/s (0 = unlimited)')"
					:helper-text="speedHelp" />

				<fieldset class="transfer__group">
					<legend>{{ t('bulktransfer', 'If a file already exists at the destination') }}</legend>
					<NcCheckboxRadioSwitch v-model="policy" type="radio" value="update" name="bt-policy">
						{{ t('bulktransfer', 'Skip identical files, replace different ones (replaced files go to the trash)') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch v-model="policy" type="radio" value="keep_both" name="bt-policy">
						{{ t('bulktransfer', 'Skip identical files, keep both when different') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch v-model="policy" type="radio" value="skip" name="bt-policy">
						{{ t('bulktransfer', 'Never touch existing files') }}
					</NcCheckboxRadioSwitch>
				</fieldset>

				<NcCheckboxRadioSwitch :model-value="verify"
					type="checkbox"
					class="transfer__group"
					@update:model-value="setVerify">
					{{ t('bulktransfer', 'Double-check every copy by reading it back (slower, safer)') }}
				</NcCheckboxRadioSwitch>

				<NcNoteCard v-if="mode === 'move'" type="info">
					{{ config.skipTrash
						? t('bulktransfer', 'Originals are deleted permanently (not moved to the trash) once their copy has been checked. Originals in folders other people shared with you go to the trash.')
						: t('bulktransfer', 'Originals are moved to the trash once their copy has been checked.') }}
					{{ t('bulktransfer', 'When moving to another storage or group folder, versions, shares, tags and comments of the files are not carried over.') }}
				</NcNoteCard>
			</template>
			<NcNoteCard v-if="!config.processing.canProcess" type="warning">
				{{ t('bulktransfer', 'Transfers are currently not being processed on this server. Ask your administrator.') }}
			</NcNoteCard>
			<NcNoteCard v-if="error" type="error" :text="error" />
		</form>

		<template #actions>
			<NcButton @click="emit('close', false)">
				{{ t('bulktransfer', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary" :disabled="(!target && !isScan) || busy" @click="submit">
				<template #icon>
					<NcLoadingIcon v-if="busy" />
					<NcIconSvgWrapper v-else :path="isScan ? mdiFolderRefresh : mdiSwapHorizontal" />
				</template>
				{{ submitLabel }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { mdiFolderOpen, mdiFolderRefresh, mdiSwapHorizontal } from '@mdi/js'
import { getFilePickerBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { createJobs, errorMessage } from '../api.js'
import { fromMBps, speed, toMBps } from '../format.js'

const props = defineProps({
	/** [{ path, name, isFolder, canDelete }] */
	nodes: { type: Array, required: true },
	currentDir: { type: String, default: '/' },
	config: { type: Object, required: true },
})
const emit = defineEmits(['close'])

const canMove = computed(() => props.nodes.every((node) => node.canDelete))
const mode = ref('copy')
const isScan = computed(() => mode.value === 'scan')
const submitLabel = computed(() => {
	switch (mode.value) {
	case 'move': return t('bulktransfer', 'Start moving')
	case 'scan': return t('bulktransfer', 'Start re-indexing')
	default: return t('bulktransfer', 'Start copying')
	}
})
const target = ref('')
const policy = ref('update')
const verify = ref(false)
const verifyTouched = ref(false)
const speedInput = ref(String(toMBps(props.config.defaultRateLimit)))
const busy = ref(false)
const error = ref('')

const speedHelp = computed(() => (props.config.globalRateLimit > 0
	? t('bulktransfer', 'The administrator limits all transfers to {limit}.', { limit: speed(props.config.globalRateLimit) })
	: ''))

// Moves are verified by default because the originals are deleted.
watch(mode, (value) => {
	if (!verifyTouched.value) {
		verify.value = value === 'move'
	}
})
function setVerify(value) {
	verify.value = value
	verifyTouched.value = true
}

async function pickTarget() {
	const picker = getFilePickerBuilder(t('bulktransfer', 'Choose the destination folder'))
		.setMultiSelect(false)
		.allowDirectories(true)
		.setMimeTypeFilter(['httpd/unix-directory'])
		.startAt(target.value || props.currentDir)
		.setButtonFactory((selected, currentPath) => [{
			label: selected.length === 1
				? t('bulktransfer', 'Choose {folder}', { folder: selected[0].displayname || selected[0].basename })
				: t('bulktransfer', 'Choose this folder'),
			variant: 'primary',
			callback: () => {
				target.value = selected.length === 1 ? selected[0].path : (currentPath || '/')
			},
		}])
		.build()
	try {
		await picker.pick()
	} catch {
		// closed without choosing
	}
}

async function submit() {
	if ((!target.value && !isScan.value) || busy.value) {
		return
	}
	busy.value = true
	error.value = ''
	const sources = props.nodes.map((node) => node.path)
	try {
		const result = await createJobs(isScan.value
			? { sources, mode: 'scan' }
			: {
				sources,
				target: target.value,
				mode: mode.value,
				rateLimit: fromMBps(speedInput.value),
				policy: policy.value,
				verify: verify.value,
			})
		for (const failure of result.errors ?? []) {
			showError(`${failure.source}: ${failure.message}`)
		}
		const started = isScan.value
			? n('bulktransfer', 'Re-indexing started. Click to follow its progress.', '%n re-indexes started. Click to follow their progress.', result.jobs.length)
			: n('bulktransfer', 'Transfer started. Click to follow its progress.', '%n transfers started. Click to follow their progress.', result.jobs.length)
		showSuccess(started, {
			onClick: () => { window.location.href = generateUrl('/apps/bulktransfer/') },
		})
		emit('close', result.jobs)
	} catch (e) {
		error.value = errorMessage(e, t('bulktransfer', 'Could not start the transfer'))
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.transfer__what {
	margin-bottom: 12px;
}
.transfer__group {
	margin-bottom: 14px;
}
.transfer__group legend,
.transfer__label {
	font-weight: bold;
}
.transfer__destination {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 12px;
}
.transfer__destination code {
	overflow-wrap: anywhere;
}
.transfer__note {
	color: var(--color-text-maxcontrast);
}
</style>
