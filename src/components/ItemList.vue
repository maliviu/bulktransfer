<!--
  - SPDX-FileCopyrightText: 2026 maliviu
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="items">
		<NcLoadingIcon v-if="loading && items.length === 0" />
		<ul v-else>
			<li v-for="item in items" :key="item.id" class="items__row">
				<span class="items__path" :title="item.relPath">{{ item.relPath }}{{ item.isDir ? '/' : '' }}</span>
				<span class="items__reason">{{ item.error }}</span>
			</li>
		</ul>
		<NcButton v-if="hasMore" variant="tertiary" :disabled="loading" @click="load">
			{{ t('bulktransfer', 'Show more') }}
		</NcButton>
	</div>
</template>

<script setup>
import { onMounted, ref, watch } from 'vue'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { errorMessage, listItems } from '../api.js'

const PAGE = 100
const props = defineProps({
	jobId: { type: Number, required: true },
	status: { type: String, required: true },
})

const items = ref([])
const loading = ref(false)
const hasMore = ref(false)

async function load() {
	loading.value = true
	try {
		const page = await listItems(props.jobId, props.status, PAGE, items.value.length)
		items.value.push(...page)
		hasMore.value = page.length === PAGE
	} catch (error) {
		showError(errorMessage(error, t('bulktransfer', 'Could not load the file list')))
	} finally {
		loading.value = false
	}
}

watch(() => props.status, () => {
	items.value = []
	load()
})
onMounted(load)
</script>

<style scoped>
.items {
	margin-top: 10px;
	max-height: 320px;
	overflow-y: auto;
	border-top: 1px solid var(--color-border);
	padding-top: 6px;
}
.items__row {
	display: flex;
	gap: 16px;
	padding: 2px 0;
}
.items__path {
	flex: 1;
	min-width: 0;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.items__reason {
	color: var(--color-text-maxcontrast);
	flex: 1;
}
</style>
