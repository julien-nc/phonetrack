<!--
  - SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcListItem
		:name="formattedName"
		:title="formattedName"
		:active="device.enabled"
		:bold="device.enabled"
		class="deviceItem"
		:draggable="true"
		:counterNumber="deleteCounter"
		:forceDisplayActions="true"
		:forceMenu="false"
		@mouseenter="onHoverIn"
		@mouseleave="onHoverOut"
		@update:menuOpen="onUpdateMenuOpen"
		@dragstart="onDragStart"
		@dragend="onDragEnd"
		@click="onItemClick">
		<template #name>
			{{ formattedName }}
		</template>
		<template #subname>
			{{ subtitle }}
		</template>
		<template #indicator>
			<div class="line">
				<div v-if="device.enabled && device.lineEnabled"
					:title="t('phonetrack', 'Show line')">
					<ChartTimelineVariantIcon :size="20" />
				</div>
				<div v-if="device.enabled && device.autoZoom"
					:title="t('phonetrack', 'Auto-zoom')">
					<CrosshairsIcon :size="20" />
				</div>
				<CursorMoveIcon v-if="isDragged" :size="20" class="icon-move" />
			</div>
		</template>
		<template #icon>
			<NcLoadingIcon v-if="device.loading" />
			<NcColorPicker v-else-if="device.enabled"
				class="app-navigation-entry-bullet-wrapper"
				:modelValue="device.color"
				@update:modelValue="updateColor">
				<template #default="{ attrs }">
					<ColoredDot
						v-bind="attrs"
						class="color-dot"
						:color="device.color || '#0693e3'"
						:border="true"
						:letter="device.alias ? device.alias[0] : device.name[0]"
						:size="24" />
				</template>
			</NcColorPicker>
		</template>
		<template #actions>
			<template v-if="timerOn">
				<NcActionButton v-if="!isPublicPage"
					:closeAfterClick="true"
					@click="onDeleteClick">
					<template #icon>
						<UndoIcon :size="20" />
					</template>
					{{ t('phonetrack', 'Cancel deletion') }}
				</NcActionButton>
			</template>
			<template v-else-if="!criteriaActionsOpen">
				<NcActionButton
					:closeAfterClick="true"
					@click="onDetailsClick">
					<template #icon>
						<InformationOutlineIcon :size="20" />
					</template>
					{{ t('phonetrack', 'Details') }}
				</NcActionButton>
				<NcActionButton
					:closeAfterClick="true"
					@click="onZoomClick">
					<template #icon>
						<MagnifyExpandIcon :size="20" />
					</template>
					{{ t('phonetrack', 'Zoom to bounds') }}
				</NcActionButton>
				<!--NcActionButton
					:close-after-click="true"
					@click="onMenuColorClick">
					<template #icon>
						<SaveIcon :size="20" />
					</template>
					{{ t('phonetrack', 'Export') }}
				</NcActionButton-->
				<NcActionCheckbox
					:modelValue="device.lineEnabled"
					@update:modelValue="onChangeLineEnabled">
					{{ t('phonetrack', 'Show line') }}
				</NcActionCheckbox>
				<NcActionCheckbox
					:modelValue="device.autoZoom"
					@update:modelValue="onChangeAutoZoom">
					{{ t('phonetrack', 'Auto-zoom') }}
				</NcActionCheckbox>
				<NcActionButton
					v-if="device.lineEnabled && device.points?.length > 0"
					:closeAfterClick="true"
					@click="onDisplayChartClick">
					<template #icon>
						<ChartLineIcon :size="20" />
					</template>
					{{ t('phonetrack', 'Display chart below the map') }}
				</NcActionButton>
				<NcActionButton
					:closeAfterClick="true"
					@click="onMenuColorClick">
					<template #icon>
						<PaletteIcon :size="20" />
					</template>
					{{ t('phonetrack', 'Change color') }}
				</NcActionButton>
				<NcActionButton
					:closeAfterClick="false"
					:isMenu="true"
					@click="criteriaActionsOpen = true">
					<template #icon>
						<BrushIcon :size="20" />
					</template>
					{{ t('phonetrack', 'Change color criteria') }}
				</NcActionButton>
				<NcActionButton v-if="!isPublicPage"
					:closeAfterClick="true"
					@click="onDeleteClick">
					<template #icon>
						<DeleteIcon :size="20" />
					</template>
					{{ t('phonetrack', 'Delete') }}
				</NcActionButton>
			</template>
			<template v-else>
				<NcActionButton :closeAfterClick="false"
					@click="criteriaActionsOpen = false">
					<template #icon>
						<ChevronLeftIcon :size="20" />
					</template>
					{{ t('phonetrack', 'Back') }}
				</NcActionButton>
				<NcActionRadio v-for="(c, ckey) in COLOR_CRITERIAS"
					:key="ckey"
					name="criteria"
					:modelValue="device.colorExtensionCriteria"
					:value="c.id"
					@change="onCriteriaChange(c.id)">
					{{ c.label }}
				</NcActionRadio>
			</template>
		</template>
		<template #extra>
			<div v-if="false" class="icon-selector">
				<CheckboxMarkedIcon v-if="false" class="selected" :size="20" />
				<CheckboxBlankOutlineIcon v-else :size="20" />
			</div>
		</template>
	</NcListItem>
</template>

<script>
import CheckboxMarkedIcon from 'vue-material-design-icons/CheckboxMarked.vue'
import CheckboxBlankOutlineIcon from 'vue-material-design-icons/CheckboxBlankOutline.vue'
import UndoIcon from 'vue-material-design-icons/Undo.vue'
import DeleteIcon from 'vue-material-design-icons/Delete.vue'
import InformationOutlineIcon from 'vue-material-design-icons/InformationOutline.vue'
import MagnifyExpandIcon from 'vue-material-design-icons/MagnifyExpand.vue'
import PaletteIcon from 'vue-material-design-icons/Palette.vue'
import BrushIcon from 'vue-material-design-icons/Brush.vue'
import ChartLineIcon from 'vue-material-design-icons/ChartLine.vue'
import ChevronLeftIcon from 'vue-material-design-icons/ChevronLeft.vue'
import ChartTimelineVariantIcon from 'vue-material-design-icons/ChartTimelineVariant.vue'
import CrosshairsIcon from 'vue-material-design-icons/Crosshairs.vue'
import CursorMoveIcon from 'vue-material-design-icons/CursorMove.vue'

import ColoredDot from './ColoredDot.vue'

import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcColorPicker from '@nextcloud/vue/components/NcColorPicker'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionRadio from '@nextcloud/vue/components/NcActionRadio'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'

import { emit } from '@nextcloud/event-bus'
import { formatTimeOfDay } from '../utils/dateFormat.js'

import { COLOR_CRITERIAS } from '../constants.js'
import DeviceItem from '../mixins/DeviceItem.js'

export default {
	name: 'DeviceListItem',

	components: {
		ColoredDot,
		NcListItem,
		CheckboxBlankOutlineIcon,
		CheckboxMarkedIcon,
		NcColorPicker,
		NcLoadingIcon,
		NcActionButton,
		NcActionRadio,
		NcActionCheckbox,
		InformationOutlineIcon,
		MagnifyExpandIcon,
		PaletteIcon,
		BrushIcon,
		ChartLineIcon,
		DeleteIcon,
		UndoIcon,
		ChevronLeftIcon,
		ChartTimelineVariantIcon,
		CrosshairsIcon,
		CursorMoveIcon,
	},

	mixins: [
		DeviceItem,
	],

	inject: ['isPublicPage'],

	props: {
		device: {
			type: Object,
			required: true,
		},

		/*
		selected: {
			type: Boolean,
			default: false,
		},
		*/

		settings: {
			type: Object,
			required: true,
		},
	},

	data() {
		return {
			menuOpen: false,
			criteriaActionsOpen: false,
			COLOR_CRITERIAS,
			isDragged: false,
		}
	},

	computed: {
		formattedName() {
			if (this.device.alias) {
				return this.device.alias + ` (${this.device.name})`
			}
			return this.device.name
		},

		subtitle() {
			if (this.device.points.length === 0) {
				return t('phonetrack', 'No points yet')
			}
			const lastPoint = this.device.points[this.device.points.length - 1]
			return formatTimeOfDay(lastPoint.timestamp)
		},
	},

	mounted() {
	},

	methods: {
		onItemClick(e) {
			if (!e.target.classList.contains('color-dot')) {
				emit('device-clicked', { deviceId: this.device.id, sessionId: this.device.session_id })
			}
		},

		onDragStart(e) {
			e.dataTransfer.setData('sessionId', this.device.session_id)
			e.dataTransfer.setData('deviceId', this.device.id)
			this.isDragged = true
		},

		onDragEnd(e) {
			this.isDragged = false
		},
	},
}
</script>

<style scoped lang="scss">
.deviceItem {
	.icon-selector {
		display: flex;
		justify-content: right;
		padding-right: 8px;
		position: absolute;
		right: 14px;
		bottom: 12px;
	}
	.line {
		display: flex;
		align-items: center;
		gap: 4px;
	}

	.icon-move {
		color: var(--color-element-success);
	}
}
</style>
