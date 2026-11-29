<!--
  - SPDX-FileCopyrightText: 2026 maliviu
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcContent app-name="bulktransfer">
		<NcAppContent :page-heading="t('bulktransfer', 'Bulk Transfer')">
			<div class="transfers">
				<div class="transfers__header">
					<h2>{{ t('bulktransfer', 'Transfers') }}</h2>
					<NcCheckboxRadioSwitch v-if="config.isAdmin" v-model="showAll" type="switch">
						{{ t('bulktransfer', 'Show transfers of all users') }}
					</NcCheckboxRadioSwitch>
				</div>

				<NcNoteCard v-if="!processing.canProcess" type="warning" :heading="t('bulktransfer', 'Transfers are not being processed')">
					{{ t('bulktransfer', 'Bulk Transfer runs from Nextcloud\'s background jobs, which need to use system cron. Ask your administrator to switch background jobs to cron or to run the Bulk Transfer worker.') }}
				</NcNoteCard>
				<p class="transfers__hint">
					{{ t('bulktransfer', 'To start a transfer, select files or folders in Files and choose “Bulk transfer…” from their menu (right-click). Transfers continue when you close this page.') }}
				</p>

				<NcLoadingIcon v-if="!loaded" :size="44" />
				<NcEmptyContent v-else-if="jobs.length === 0"
					:name="t('bulktransfer', 'No transfers')"
					:description="t('bulktransfer', 'Transfers you start appear here with their progress.')">
					<template #icon>
						<NcIconSvgWrapper :path="mdiSwapHorizontal" />
					</template>
				</NcEmptyContent>
				<template v-else>
					<section v-if="active.length > 0">
						<h3>{{ t('bulktransfer', 'In progress') }}</h3>
						<ul>
							<JobCard v-for="job in active" :key="job.id" :job="job" :show-owner="showAll" @changed="refresh" />
						</ul>
					</section>
					<section v-if="finished.length > 0">
						<h3>{{ t('bulktransfer', 'Finished') }}</h3>
						<ul>
							<JobCard v-for="job in finished" :key="job.id" :job="job" :show-owner="showAll" @changed="refresh" />
						</ul>
					</section>
				</template>
			</div>
		</NcAppContent>
	</NcContent>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { mdiSwapHorizontal } from '@mdi/js'
import { showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import JobCard from '../components/JobCard.vue'
import { errorMessage, getStatus, listJobs } from '../api.js'
import { ACTIVE_STATUSES } from '../format.js'

const POLL_ACTIVE = 2000
const POLL_IDLE = 15000

const config = loadState('bulktransfer', 'page-config')
const jobs = ref([])
const loaded = ref(false)
const showAll = ref(false)
const processing = ref(config.processing)
let timer = null
let failed = false

const active = computed(() => jobs.value.filter((job) => ACTIVE_STATUSES.includes(job.status)))
const finished = computed(() => jobs.value.filter((job) => !ACTIVE_STATUSES.includes(job.status)))

async function refresh() {
	try {
		jobs.value = await listJobs(showAll.value)
		loaded.value = true
		failed = false
	} catch (error) {
		if (!failed) {
			showError(errorMessage(error, t('bulktransfer', 'Could not load the transfers')))
		}
		failed = true
	}
}

async function refreshStatus() {
	try {
		processing.value = (await getStatus()).processing
	} catch {
		// keep the last known state
	}
}

function schedule() {
	clearTimeout(timer)
	if (document.visibilityState !== 'visible') {
		return
	}
	timer = setTimeout(async () => {
		await refresh()
		schedule()
	}, active.value.length > 0 ? POLL_ACTIVE : POLL_IDLE)
}

function onVisibility() {
	if (document.visibilityState === 'visible') {
		refresh().then(schedule)
		refreshStatus()
	} else {
		clearTimeout(timer)
	}
}

watch(showAll, () => refresh())

onMounted(async () => {
	await refresh()
	schedule()
	document.addEventListener('visibilitychange', onVisibility)
})
onBeforeUnmount(() => {
	clearTimeout(timer)
	document.removeEventListener('visibilitychange', onVisibility)
})
</script>

<style scoped>
.transfers {
	max-width: 1000px;
	margin: 0 auto;
	padding: 16px 24px 32px;
}
.transfers__header {
	display: flex;
	align-items: center;
	justify-content: space-between;
	flex-wrap: wrap;
	gap: 12px;
	margin-inline-start: 44px;
}
.transfers__hint {
	color: var(--color-text-maxcontrast);
	margin: 8px 0 16px;
}
h3 {
	margin: 20px 0 10px;
}
</style>
