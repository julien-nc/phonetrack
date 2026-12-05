<!--
  - SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div id="phonetrack_prefs" class="section">
		<h2>
			<PhonetrackIcon />
			<span>PhoneTrack</span>
		</h2>
		<div id="phonetrack-content">
			<div class="line">
				<NcInputField
					id="phonetrack-quota"
					v-model="state.pointQuota"
					class="input"
					type="number"
					:label="t('phonetrack', 'Point number quota')"
					:showTrailingButton="!!state.pointQuota"
					@update:modelValue="onQuotaUpdate()"
					@trailingButtonClick="state.pointQuota = '' ; onQuotaUpdate()">
					<template #icon>
						<TimerAlertOutlineIcon :size="20" />
					</template>
					<template #trailing-button-icon>
						<CloseIcon :size="20" />
					</template>
				</NcInputField>
				<NcButton variant="tertiary"
					:title="t('phonetrack', 'The maximum number of points each user can store/log.')
						+ '\n' + t('phonetrack', 'Each user can choose what happens when the quota is reached : block logging or delete oldest point.')
						+ '\n' + t('phonetrack', 'An empty value means no limit.')">
					<template #icon>
						<HelpCircleOutlineIcon />
					</template>
				</NcButton>
			</div>
			<div>
				<NcNoteCard v-if="state.maptiler_api_key === ''" type="warning">
					<span v-html="mainHintHtml" />
				</NcNoteCard>
				<NcNoteCard type="info">
					{{ t('phonetrack', 'The API key defined here will be used by all users. Each user can set a personal API key to override this global one.') }}
				</NcNoteCard>
			</div>
			<NcTextField
				v-model="state.maptiler_api_key"
				:label="t('phonetrack', 'Maptiler API key')"
				type="password"
				class="input"
				:placeholder="t('phonetrack', 'my-api-key')"
				:showTrailingButton="!!state.maptiler_api_key"
				@update:modelValue="onInput"
				@trailingButtonClick="state.maptiler_api_key = ''; onInput()">
				<template #icon>
					<KeyIcon :size="20" />
				</template>
			</NcTextField>
			<NcNoteCard type="info">
				{{ t('phonetrack', 'Terrain elevation source. If the current map style already provides elevation tiles, they are used. Otherwise, you can define a custom terrain tile server below. It can be a URL template for terrarium-encoded tiles or a tiles.json URL (its encoding will be honored). When no API key and no custom server are defined, public Mapzen Terrarium tiles are used.') }}
			</NcNoteCard>
			<NcTextField
				v-model="state.terrain_tile_server"
				:label="t('phonetrack', 'Custom terrain tile server URL')"
				:placeholder="t('phonetrack', 'For example: {example}',
					{ example: 'https://elevation-tiles-prod.s3.amazonaws.com/terrarium/{z}/{x}/{y}.png' })"
				:showTrailingButton="!!state.terrain_tile_server"
				@update:modelValue="onTerrainTileServerInput"
				@trailingButtonClick="state.terrain_tile_server = ''; onTerrainTileServerInput()">
				<template #icon>
					<ImageFilterHdrOutlineIcon :size="20" />
				</template>
				<template #trailing-button-icon>
					<CloseIcon :size="20" />
				</template>
			</NcTextField>
			<NcNoteCard type="info">
				{{ t('phonetrack', 'The URL can be a tile template like {terrariumExample} or a tiles.json URL like {jsonExample}.', {
					terrariumExample: 'https://elevation-tiles-prod.s3.amazonaws.com/terrarium/{z}/{x}/{y}.png',
					jsonExample: 'https://api.maptiler.com/tiles/terrain-rgb-v2/tiles.json?key=YOUR_KEY',
				}) }}
			</NcNoteCard>
			<NcFormBox>
				<NcFormBoxSwitch :modelValue="state.proxy_osm"
					@update:modelValue="onCheckboxChanged($event, 'proxy_osm')">
					<div class="checkbox-inner">
						<ArrowDecisionOutlineIcon :size="20" class="inline-icon" />
						{{ t('phonetrack', 'Proxy map tiles/vectors requests via Nextcloud') }}
					</div>
				</NcFormBoxSwitch>
			</NcFormBox>
			<TileServerList
				class="admin-tile-server-list"
				:tileServers="state.extra_tile_servers"
				:isAdmin="true" />
		</div>
	</div>
</template>

<script lang="ts">
import KeyIcon from 'vue-material-design-icons/Key.vue'
import CloseIcon from 'vue-material-design-icons/Close.vue'
import HelpCircleOutlineIcon from 'vue-material-design-icons/HelpCircleOutline.vue'
import TimerAlertOutlineIcon from 'vue-material-design-icons/TimerAlertOutline.vue'
import ArrowDecisionOutlineIcon from 'vue-material-design-icons/ArrowDecisionOutline.vue'
import ImageFilterHdrOutlineIcon from 'vue-material-design-icons/ImageFilterHdrOutline.vue'

import PhonetrackIcon from './icons/PhonetrackIcon.vue'

import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcInputField from '@nextcloud/vue/components/NcInputField'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'

import TileServerList from './tileservers/TileServerList.vue'

import { loadState } from '@nextcloud/initial-state'
import { generateUrl } from '@nextcloud/router'
import axios from '@nextcloud/axios'
import { delay } from '../utils.js'
import type { TileServer, AdminConfig } from '../types.ts'
import { subscribe, unsubscribe } from '@nextcloud/event-bus'
import { confirmPassword } from '@nextcloud/password-confirmation'
import { showError, showSuccess } from '@nextcloud/dialogs'
import debounce from 'debounce'

export default {
	name: 'AdminSettings',

	components: {
		PhonetrackIcon,
		TileServerList,
		KeyIcon,
		CloseIcon,
		HelpCircleOutlineIcon,
		TimerAlertOutlineIcon,
		ArrowDecisionOutlineIcon,
		ImageFilterHdrOutlineIcon,
		NcNoteCard,
		NcInputField,
		NcTextField,
		NcButton,
		NcFormBoxSwitch,
		NcFormBox,
	},

	props: [],

	data() {
		return {
			state: loadState<AdminConfig>('phonetrack', 'admin-config', {
				pointQuota: 0,
				maptiler_api_key: '',
				terrain_tile_server: '',
				proxy_osm: false,
				extra_tile_servers: [],
			}),
			mainHintHtml: t(
				'phonetrack',
				'You can create an API key on {maptilerLink}',
				{
					maptilerLink: '<a href="https://cloud.maptiler.com/account/keys/" class="external" target="blank">https://cloud.maptiler.com/account/keys/</a>',
				},
				undefined,
				{ escape: false, sanitize: false },
			),
		}
	},

	watch: {
	},

	mounted() {
		subscribe('tile-server-deleted', this.onTileServerDeleted)
		subscribe('tile-server-added', this.onTileServerAdded)
		subscribe('tile-server-edited', this.onTileServerEdited)
		console.debug('phonetrack state', this.state)
	},

	unmounted() {
		unsubscribe('tile-server-deleted', this.onTileServerDeleted)
		unsubscribe('tile-server-added', this.onTileServerAdded)
		unsubscribe('tile-server-edited', this.onTileServerEdited)
	},

	methods: {
		onCheckboxChanged(newValue: boolean, key: 'proxy_osm'): void {
			this.state[key] = newValue
			this.saveOptions({ [key]: this.state[key] ? '1' : '0' }, false)
		},

		onQuotaUpdate: debounce(function(this: any) {
			this.saveOptions({
				pointQuota: parseInt(this.state.pointQuota) || 0,
			}, false)
		}, 2000),

		onInput(): void {
			delay(() => {
				if (this.state.maptiler_api_key === 'dummyApiKey') {
					return
				}
				this.saveOptions({
					maptiler_api_key: this.state.maptiler_api_key,
				}, true)
			}, 2000)()
		},

		onTerrainTileServerInput(): void {
			delay(() => {
				this.saveOptions({
					terrain_tile_server: this.state.terrain_tile_server,
				}, false)
			}, 2000)()
		},

		async saveOptions(values: object, sensitive: boolean = true) {
			if (sensitive) {
				await confirmPassword()
			}

			const req = {
				values,
			}
			const url = sensitive
				? generateUrl('/apps/phonetrack/admin-config/sensitive')
				: generateUrl('/apps/phonetrack/admin-config')
			axios.put(url, req).then((response) => {
				showSuccess(t('phonetrack', 'PhoneTrack admin settings saved'))
			}).catch((error) => {
				showError(t('phonetrack', 'Failed to save phonetrack admin settings'))
				console.debug(error)
			})
		},

		onTileServerDeleted(id: number): void {
			const url = generateUrl('/apps/phonetrack/admin/tileservers/{id}', { id })
			axios.delete(url)
				.then((response) => {
					const index = this.state.extra_tile_servers.findIndex(ts => ts.id === id)
					if (index !== -1) {
						this.state.extra_tile_servers.splice(index, 1)
					}
				}).catch((error) => {
					showError(t('phonetrack', 'Failed to delete the tile server'))
					console.debug(error)
				})
		},

		onTileServerAdded(ts: TileServer): void {
			const req = {
				...ts,
			}
			const url = generateUrl('/apps/phonetrack/admin/tileservers')
			axios.post(url, req)
				.then((response) => {
					this.state.extra_tile_servers.push(response.data)
				}).catch((error) => {
					showError(t('phonetrack', 'Failed to add the tile server'))
					console.debug(error)
				})
		},

		onTileServerEdited({ ts, isAdminTileServer }: { ts: TileServer, isAdminTileServer: boolean }): void {
			console.debug('tile server edited', isAdminTileServer, ts)
			const { id: _, ...values } = ts
			const req = {
				...values,
			}
			const url = generateUrl('/apps/phonetrack/admin/tileservers/{id}', { id: ts.id })
			axios.put(url, req)
				.then((response) => {
					const index = this.state.extra_tile_servers.findIndex(item => item.id === ts.id)
					if (index !== -1) {
						Object.assign(this.state.extra_tile_servers[index], values)
					}
				}).catch((error) => {
					showError(t('phonetrack', 'Failed to update the tile server'))
					console.debug(error)
				})
		},
	},
}
</script>

<style scoped lang="scss">
#phonetrack_prefs {
	h2 {
		display: flex;
		justify-content: start;
		gap: 12px;
	}

	#phonetrack-content {
		margin-left: 30px;
		max-width: 800px;
		display: flex;
		flex-direction: column;
		gap: 8px;

		.line {
			display: flex;
			gap: 4px;
			align-items: end;
		}

		.admin-tile-server-list {
			margin-top: 12px;
		}

		.checkbox-inner {
			display: flex;
			gap: 8px;
		}
	}
}
</style>
