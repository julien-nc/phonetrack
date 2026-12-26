<!--
  - SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppSidebar v-show="show"
		:name="device.name"
		:title="subtitle"
		:compact="true"
		:subtitle="subtitle"
		:active="activeTab"
		class="device-sidebar"
		@update:active="$emit('update:active', $event)"
		@close="$emit('close')">
		<template #header>
			<CellphoneIcon :size="60" />
		</template>
		<template #subname>
			<div class="line">
				{{ subtitle }}
			</div>
		</template>
		<!--template #description /-->
		<NcAppSidebarTab v-if="!isPublicPage"
			id="device-details"
			:name="t('phonetrack', 'Details')"
			:order="1">
			<template #icon>
				<InformationOutlineIcon :size="20" />
			</template>
			<!-- NcAppSidebarTab keeps every tab mounted, only apply the heavy ones when they are active -->
			<DeviceDetailsSidebarTab
				v-if="activeTab === 'device-details'"
				:device="device"
				:session="session"
				:addingPoint="addingPoint" />
		</NcAppSidebarTab>
		<NcAppSidebarTab
			id="device-stats"
			:name="t('phonetrack', 'Stats')"
			:order="2">
			<template #icon>
				<TableLargeIcon :size="20" />
			</template>
			<!-- NcAppSidebarTab keeps every tab mounted, only apply the heavy ones when they are active -->
			<DeviceStatsSidebarTab
				v-if="activeTab === 'device-stats'"
				:device="device"
				:filters="filters"
				:settings="settings" />
		</NcAppSidebarTab>
		<NcAppSidebarTab
			id="device-charts"
			:name="t('phonetrack', 'Charts')"
			:order="3">
			<template #icon>
				<ChartLineIcon :size="20" />
			</template>
			<DeviceChartsSidebarTab
				v-if="activeTab === 'device-charts'"
				:device="device"
				:filters="filters"
				:session="session"
				:displayedDatasets="displayedDatasets"
				:settings="settings" />
		</NcAppSidebarTab>
		<NcAppSidebarTab v-if="!isPublicPage"
			id="device-geofences"
			:name="t('phonetrack', 'Geofences')"
			:order="4">
			<template #icon>
				<MapMarkerRadiusOutlineIcon :size="20" />
			</template>
			<DeviceGeofencesSidebarTab
				v-if="activeTab === 'device-geofences'"
				:device="device"
				:session="session"
				:settings="settings" />
		</NcAppSidebarTab>
		<NcAppSidebarTab v-if="!isPublicPage"
			id="device-proxims"
			:name="t('phonetrack', 'Proximity alerts')"
			:order="5">
			<template #icon>
				<MapMarkerDistanceIcon :size="20" />
			</template>
			<DeviceProximsSidebarTab
				v-if="activeTab === 'device-proxims'"
				:device="device"
				:session="session"
				:distanceUnit="settings.distance_unit ?? 'metric'"
				:settings="settings" />
		</NcAppSidebarTab>
	</NcAppSidebar>
</template>

<script>
import ChartLineIcon from 'vue-material-design-icons/ChartLine.vue'
import TableLargeIcon from 'vue-material-design-icons/TableLarge.vue'
import InformationOutlineIcon from 'vue-material-design-icons/InformationOutline.vue'
import MapMarkerDistanceIcon from 'vue-material-design-icons/MapMarkerDistance.vue'
import MapMarkerRadiusOutlineIcon from 'vue-material-design-icons/MapMarkerRadiusOutline.vue'
import CellphoneIcon from 'vue-material-design-icons/Cellphone.vue'

import NcAppSidebar from '@nextcloud/vue/components/NcAppSidebar'
import NcAppSidebarTab from '@nextcloud/vue/components/NcAppSidebarTab'

import DeviceDetailsSidebarTab from './DeviceDetailsSidebarTab.vue'
import DeviceStatsSidebarTab from './DeviceStatsSidebarTab.vue'
import DeviceChartsSidebarTab from './DeviceChartsSidebarTab.vue'
import DeviceGeofencesSidebarTab from './DeviceGeofencesSidebarTab.vue'
import DeviceProximsSidebarTab from './DeviceProximsSidebarTab.vue'

export default {
	name: 'DeviceSidebar',
	components: {
		DeviceProximsSidebarTab,
		DeviceGeofencesSidebarTab,
		DeviceStatsSidebarTab,
		DeviceDetailsSidebarTab,
		DeviceChartsSidebarTab,
		NcAppSidebar,
		NcAppSidebarTab,
		InformationOutlineIcon,
		TableLargeIcon,
		// TableLargeIcon,
		ChartLineIcon,
		MapMarkerDistanceIcon,
		MapMarkerRadiusOutlineIcon,
		CellphoneIcon,
	},

	inject: ['isPublicPage'],
	props: {
		show: {
			type: Boolean,
			required: true,
		},

		activeTab: {
			type: String,
			required: true,
		},

		device: {
			type: Object,
			default: null,
		},

		filters: {
			type: Object,
			default: null,
		},

		displayedDatasets: {
			type: Array,
			default: null,
		},

		session: {
			type: Object,
			default: null,
		},

		settings: {
			type: Object,
			required: true,
		},

		addingPoint: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		'update:active',
		'close',
	],

	data() {
		return {
		}
	},

	computed: {
		pageIsPublic() {
			return false
		},

		subtitle() {
			return t('phonetrack', 'Device {deviceName} of session {sessionName}', { deviceName: this.device.name, sessionName: this.session.name })
		},
	},

	methods: {
	},
}
</script>

<style lang="scss" scoped>
.line {
	display: flex;
	gap: 4px;
}
</style>
