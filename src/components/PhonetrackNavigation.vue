<!--
  - SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppNavigation ref="nav"
		:class="{ compact }"
		:style="cssVars">
		<template #search>
			<NcAppNavigationSearch v-if="!isPublicPage"
				v-model="sessionFilterQuery"
				label="plop"
				:placeholder="t('Phonetrack', 'Search sessions')">
				<template #actions>
					<NcActions>
						<template #icon>
							<FolderPlusIcon />
						</template>
						<NcActionButton
							:closeAfterClick="true"
							@click="showCreationModal = true">
							<template #icon>
								<PlusIcon :size="20" />
							</template>
							{{ t('phonetrack', 'Create a session') }}
						</NcActionButton>
						<NcActionButton
							:closeAfterClick="true"
							@click="onImportSessionClick">
							<template #icon>
								<PlusIcon :size="20" />
							</template>
							{{ t('phonetrack', 'Import a session') }}
						</NcActionButton>
					</NcActions>
				</template>
			</NcAppNavigationSearch>
			<NavigationCountdownItem
				:loadingDevicePoints="loadingDevicePoints"
				:settings="settings" />
		</template>
		<template #list>
			<NewSessionModal v-if="showCreationModal"
				@close="showCreationModal = false" />
			<FiltersModal v-if="showFilters"
				:settings="settings"
				@close="onCloseFilterModal" />
			<NavigationSessionItem v-for="s in sortedSessions"
				:key="s.id"
				:session="s"
				:compact="compact"
				:selected="!compact && s.id === selectedSessionId"
				:settings="settings" />
		</template>
		<template #footer>
			<div id="app-settings">
				<div id="app-settings-header">
					<NcAppNavigationItem
						:name="t('phonetrack', 'Old interface')"
						:href="oldInterfaceUrl">
						<template #icon>
							<SkipPreviousIcon :size="20" />
						</template>
					</NcAppNavigationItem>
					<NcAppNavigationItem
						:name="t('phonetrack', 'Filters')"
						:menuOpen="filterMenuOpen"
						@contextmenu.stop.prevent="filterMenuOpen = true"
						@update:menuOpen="onUpdateFilterMenuOpen"
						@click="onClickFiltersItem">
						<template #icon>
							<FilterIcon v-if="filterEnabled" :size="20" />
							<FilterOffOutlineIcon v-else :size="20" />
						</template>
						<template #actions>
							<NcActionCheckbox
								:modelValue="filterEnabled"
								@update:modelValue="onToggleFilter">
								{{ t('phonetrack', 'Use filters') }}
							</NcActionCheckbox>
						</template>
					</NcAppNavigationItem>
					<NcAppNavigationItem
						:name="t('phonetrack', 'PhoneTrack settings')"
						@click="showSettings">
						<template #icon>
							<CogOutlineIcon :size="20" />
						</template>
					</NcAppNavigationItem>
				</div>
			</div>
		</template>
	</NcAppNavigation>
</template>

<script>
import FolderPlusIcon from 'vue-material-design-icons/FolderPlus.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'
import CogOutlineIcon from 'vue-material-design-icons/CogOutline.vue'
import FilterOffOutlineIcon from 'vue-material-design-icons/FilterOffOutline.vue'
import FilterIcon from 'vue-material-design-icons/Filter.vue'
import SkipPreviousIcon from 'vue-material-design-icons/SkipPrevious.vue'

import NcActions from '@nextcloud/vue/components/NcActions'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcAppNavigationSearch from '@nextcloud/vue/components/NcAppNavigationSearch'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'

import { defineAsyncComponent } from 'vue'

import NavigationSessionItem from './NavigationSessionItem.vue'
import NavigationCountdownItem from './NavigationCountdownItem.vue'

import { getFilePickerBuilder } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { basename, dirname } from '@nextcloud/paths'
import { generateUrl } from '@nextcloud/router'
import { strcmp } from '../utils.js'

export default {
	name: 'PhonetrackNavigation',

	components: {
		FiltersModal: defineAsyncComponent(() => import('./FiltersModal.vue')),
		NavigationCountdownItem,
		NavigationSessionItem,
		NewSessionModal: defineAsyncComponent(() => import('./NewSessionModal.vue')),
		NcAppNavigationItem,
		NcAppNavigation,
		NcActionButton,
		NcAppNavigationSearch,
		NcActions,
		NcActionCheckbox,
		PlusIcon,
		CogOutlineIcon,
		FolderPlusIcon,
		FilterOffOutlineIcon,
		FilterIcon,
		SkipPreviousIcon,
	},

	inject: ['isPublicPage'],

	props: {
		sessions: {
			type: Object,
			required: true,
		},

		compact: {
			type: Boolean,
			default: false,
		},

		selectedSessionId: {
			type: [String, Number],
			default: 0,
		},

		settings: {
			type: Object,
			required: true,
		},

		loadingDevicePoints: {
			type: Boolean,
			default: false,
		},
	},

	data() {
		return {
			addMenuOpen: false,
			lastBrowsePath: null,
			sessionFilterQuery: '',
			showCreationModal: false,
			showFilters: false,
			filterMenuOpen: false,
			oldInterfaceUrl: generateUrl('/apps/phonetrack'),
		}
	},

	computed: {
		sessionList() {
			return Object.values(this.sessions)
		},

		filteredSessions() {
			return this.sessionFilterQuery
				? this.sessionList.filter(s => basename(s.name).toLowerCase().includes(this.sessionFilterQuery.toLowerCase()))
				: this.sessionList
		},

		sortedSessions() {
			const sortOrder = this.settings.sessionSortOrder ?? 'name'
			const sortDirection = this.settings.sessionSortAscending ?? 'ascending'
			const sessions = this.filteredSessions.slice()
			if (sortOrder === 'name') {
				return sortDirection === 'ascending'
					? sessions.sort((a, b) => strcmp(a.name, b.name))
					: sessions.sort((a, b) => strcmp(b.name, a.name))
			}
			// sort by last point
			// last timestamps by session ID
			const ts = sessions.reduce((acc, session) => {
				acc[session.id] = Object.values(session.devices)
					.map(d => {
						return d.points.length === 0
							? 0
							: d.points[d.points.length - 1].timestamp
					})
					.reduce((acc, val) => Math.max(acc, val), 0)
				return acc
			}, {})
			return sortDirection === 'ascending'
				? sessions.sort((a, b) => {
						const tsA = ts[a.id] ?? 0
						const tsB = ts[b.id] ?? 0
						return tsA > tsB
							? 1
							: tsA < tsB
								? -1
								: 0
					})
				: sessions.sort((a, b) => {
						const tsA = ts[a.id] ?? 0
						const tsB = ts[b.id] ?? 0
						return tsA < tsB
							? 1
							: tsA > tsB
								? -1
								: 0
					})
		},

		filterEnabled() {
			return this.settings.applyfilters === 'true'
		},
	},

	watch: {
	},

	mounted() {
		const navToggleButton = this.$refs.nav.$el.querySelector('button.app-navigation-toggle')
		navToggleButton.addEventListener('click', (e) => {
			emit('nav-toggled')
		})
	},

	methods: {
		showSettings() {
			emit('show-settings')
		},

		updateAddMenuOpen(open) {
			if (!open) {
				this.addMenuOpen = false
			}
		},

		onImportSessionClick() {
			const picker = getFilePickerBuilder(t('phonetrack', 'Import gpx/kml/json session file'))
				.setMultiSelect(false)
				.addMimeTypeFilter('application/gpx+xml')
				.startAt(this.lastBrowsePath)
				.addButton({
					label: t('phonetrack', 'Import'),
					variant: 'primary',
					callback: (nodes) => {
						// useless callback, pick's promise resolves on button click
					},
				})
				.build()
			picker.pick()
				.then(async (path) => {
					emit('import-session', path)
					this.lastBrowsePath = dirname(path)
				})
		},

		onToggleFilter(value) {
			emit('save-settings', { applyfilters: value ? 'true' : 'false' })
			emit('filter-changed')
		},

		onClickFiltersItem() {
			// this.showFilters = true
			emit('show-filters')
		},

		onUpdateFilterMenuOpen(isOpen) {
			this.filterMenuOpen = isOpen
		},

		onCloseFilterModal() {
			this.showFilters = false
			emit('filter-changed')
		},
	},
}
</script>

<style scoped lang="scss">
// nothing yet
</style>
