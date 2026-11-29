<!--
  - SPDX-FileCopyrightText: 2026 maliviu
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSettingsSection :name="t('bulktransfer', 'Bulk Transfer')"
		:description="t('bulktransfer', 'Copy or move large folders in the background, with a speed limit, progress, pause and resume.')">
		<NcNoteCard v-if="processing.workerRunning" type="success">
			{{ t('bulktransfer', 'The dedicated worker is running: transfers start within seconds.') }}
		</NcNoteCard>
		<NcNoteCard v-else-if="processing.cronMode === 'cron'" type="info">
			{{ t('bulktransfer', 'Transfers run from Nextcloud\'s background jobs (system cron), so they can take up to a few minutes to start. For faster processing and recovery, run "occ bulktransfer:worker" as a service; see the app\'s README.') }}
		</NcNoteCard>
		<NcNoteCard v-else type="warning">
			{{ t('bulktransfer', 'Transfers are not processed: background jobs are set to "{mode}". Switch them to "Cron" in the Basic settings, or run "occ bulktransfer:worker" as a service.', { mode: processing.cronMode }) }}
		</NcNoteCard>

		<label class="settings__label" for="bulktransfer-allowed-groups">
			{{ t('bulktransfer', 'Groups that may use Bulk Transfer (administrators always can)') }}
		</label>
		<NcSettingsSelectGroup id="bulktransfer-allowed-groups"
			v-model="allowedGroups"
			class="settings__field"
			:label="t('bulktransfer', 'Groups that may use Bulk Transfer (administrators always can)')" />

		<NcTextField v-model="globalRate"
			class="settings__field"
			type="number"
			min="0"
			step="1"
			:label="t('bulktransfer', 'Maximum speed of any transfer in MB/s (0 = unlimited)')" />

		<NcTextField v-model="defaultRate"
			class="settings__field"
			type="number"
			min="0"
			step="1"
			:label="t('bulktransfer', 'Default speed limit for new transfers in MB/s (0 = unlimited)')" />

		<NcCheckboxRadioSwitch v-model="skipTrash" type="switch" class="settings__field">
			{{ t('bulktransfer', 'When moving, delete originals permanently instead of putting them in the trash') }}
		</NcCheckboxRadioSwitch>

		<NcButton variant="primary" :disabled="saving" @click="save">
			<template #icon>
				<NcLoadingIcon v-if="saving" />
				<NcIconSvgWrapper v-else :path="mdiContentSave" />
			</template>
			{{ t('bulktransfer', 'Save') }}
		</NcButton>
	</NcSettingsSection>
</template>

<script setup>
import { ref } from 'vue'
import { mdiContentSave } from '@mdi/js'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcSettingsSelectGroup from '@nextcloud/vue/components/NcSettingsSelectGroup'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { errorMessage, saveSettings } from '../api.js'
import { fromMBps, toMBps } from '../format.js'

const initial = loadState('bulktransfer', 'admin-config')
const allowedGroups = ref(initial.allowedGroups)
const globalRate = ref(String(toMBps(initial.globalRateLimit)))
const defaultRate = ref(String(toMBps(initial.defaultRateLimit)))
const skipTrash = ref(initial.skipTrash)
const processing = ref(initial.processing)
const saving = ref(false)

async function save() {
	saving.value = true
	try {
		const saved = await saveSettings({
			allowedGroups: allowedGroups.value,
			globalRateLimit: fromMBps(globalRate.value),
			defaultRateLimit: fromMBps(defaultRate.value),
			skipTrash: skipTrash.value,
		})
		allowedGroups.value = saved.allowedGroups
		processing.value = saved.processing
		showSuccess(t('bulktransfer', 'Settings saved'))
	} catch (error) {
		showError(errorMessage(error, t('bulktransfer', 'Could not save the settings')))
	} finally {
		saving.value = false
	}
}
</script>

<style scoped>
.settings__label {
	display: block;
	margin-bottom: 4px;
}
.settings__field {
	display: block;
	max-width: 600px;
	margin-bottom: 16px;
}
</style>
