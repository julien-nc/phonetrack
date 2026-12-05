<!--
  - SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="device.enabled && device.points?.length > 0"
		class="charts-container">
		<NcNoteCard type="info">
			{{ zoomHint }}
		</NcNoteCard>
		<DeviceChart
			:device="device"
			:filters="filters"
			:xAxis="settings.chart_x_axis ?? 'time'"
			:chartYScale="settings.chart_y_scale ?? 'none'"
			:displayedDatasets="displayedDatasets"
			:settings="settings" />
		<NcButton @click="onResetZoom">
			{{ t('phonetrack', 'Reset zoom') }}
		</NcButton>
		<hr>
		<div class="field">
			<label for="prefChartType">
				<AxisXArrowIcon
					class="icon"
					:size="20" />
				{{ t('phonetrack', 'Chart X axis') }}
			</label>
			<select
				id="prefXAxis"
				:value="settings.chart_x_axis ?? 'time'"
				@change="onXAxisChange">
				<option value="time">
					{{ t('phonetrack', 'Elapsed time') }}
				</option>
				<option value="date">
					{{ t('phonetrack', 'Date') }}
				</option>
				<option value="distance">
					{{ t('phonetrack', 'Traveled distance') }}
				</option>
			</select>
		</div>
		<div class="field">
			<label for="chartYScale">
				<RulerIcon
					class="icon"
					:size="20" />
				{{ t('phonetrack', 'Show Y axis scale for') }}
			</label>
			<select
				id="chartYScale"
				:value="settings.chart_y_scale ?? 'none'"
				@change="onYScaleChange($event.target.value)">
				<option value="none">
					{{ t('phonetrack', 'None') }}
				</option>
				<option value="elevation">
					{{ t('phonetrack', 'Elevation') }}
				</option>
				<option value="speed">
					{{ t('phonetrack', 'Speed') }}
				</option>
				<option value="accuracy">
					{{ t('phonetrack', 'Accuracy') }}
				</option>
				<option value="batterylevel">
					{{ t('phonetrack', 'Battery level') }}
				</option>
			</select>
		</div>
		<NcCheckboxRadioSwitch
			:modelValue="settings.follow_chart_hover === '1'"
			@update:modelValue="onCheckboxChanged($event, 'follow_chart_hover')">
			{{ t('phonetrack', 'Center map on chart hovered point') }}
		</NcCheckboxRadioSwitch>
		<NcCheckboxRadioSwitch
			:modelValue="settings.chart_hover_show_detailed_popup === '1'"
			@update:modelValue="onCheckboxChanged($event, 'chart_hover_show_detailed_popup')">
			{{ t('phonetrack', 'Show details of hovered point on the map') }}
		</NcCheckboxRadioSwitch>
	</div>
	<div v-else>
		<NcEmptyContent
			:name="t('phonetrack', 'No data to display')"
			:title="t('phonetrack', 'No data to display')">
			<template #icon>
				<DatabaseOffOutlineIcon />
			</template>
		</NcEmptyContent>
	</div>
</template>

<script>
import AxisXArrowIcon from 'vue-material-design-icons/AxisXArrow.vue'
import DatabaseOffOutlineIcon from 'vue-material-design-icons/DatabaseOffOutline.vue'
import RulerIcon from 'vue-material-design-icons/Ruler.vue'

import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcButton from '@nextcloud/vue/components/NcButton'

import DeviceChart from './DeviceChart.vue'

import { emit } from '@nextcloud/event-bus'

export default {
	name: 'DeviceChartsSidebarTab',

	components: {
		DeviceChart,
		AxisXArrowIcon,
		DatabaseOffOutlineIcon,
		RulerIcon,
		NcEmptyContent,
		NcCheckboxRadioSwitch,
		NcNoteCard,
		NcButton,
	},

	props: {
		device: {
			type: Object,
			required: true,
		},

		filters: {
			type: Object,
			default: null,
		},

		displayedDatasets: {
			type: Array,
			default: null,
		},

		active: {
			type: Boolean,
			required: true,
		},

		settings: {
			type: Object,
			required: true,
		},
	},

	data() {
		return {
		}
	},

	computed: {
		zoomHint() {
			if ((this.settings.chart_zoom_shift_required ?? '1') === '1') {
				return t('phonetrack', 'You can zoom on the chart by holding the SHIFT key and using the mouse wheel. You can then pan the chart by dragging it with the mouse.')
			}
			return t('phonetrack', 'You can zoom on the chart by using the mouse wheel. You can then pan the chart by dragging it with the mouse.')
		},
	},

	watch: {
	},

	methods: {
		onXAxisChange(e) {
			emit('save-settings', { chart_x_axis: e.target.value })
		},

		onYScaleChange(value) {
			emit('save-settings', { chart_y_scale: value })
		},

		onCheckboxChanged(newValue, key) {
			emit('save-settings', { [key]: newValue ? '1' : '0' })
		},

		onResetZoom() {
			emit('chart-zoom-reset')
		},
	},
}
</script>

<style scoped lang="scss">
.charts-container {
	width: 100%;
	padding: 4px;
	display: flex;
	flex-direction: column;
	align-items: start;

	.field {
		width: 100%;
		display: flex;
		flex-direction: column;
		justify-content: center;

		label {
			margin-top: 8px;
			display: flex;
			align-items: center;

			> *:first-child {
				margin-right: 4px;
			}
		}
	}
}
</style>
