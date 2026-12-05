<!--
  - SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppNavigationItem
		:name="formattedName"
		:loading="device.loading"
		:class="{
			deviceActive: device.enabled,
		}"
		:editable="false"
		:draggable="true"
		:forceDisplayActions="true"
		:forceMenu="false"
		:menuOpen="menuOpen"
		@update:menuOpen="onUpdateMenuOpen"
		@mouseenter="onHoverIn"
		@mouseleave="onHoverOut"
		@contextmenu.stop.prevent="menuOpen = true"
		@dragstart="onDragStart"
		@dragend="onDragEnd"
		@click="onClick">
		<template #icon>
			<NcColorPicker
				v-if="device.enabled"
				class="app-navigation-entry-bullet-wrapper"
				:modelValue="device.color"
				@update:modelValue="updateColor">
				<template #default="{ attrs }">
					<ColoredDot
						v-bind="attrs"
						:color="device.color || '#0693e3'"
						:border="true"
						:letter="device.alias ? device.alias[0] : device.name[0]"
						:size="21" />
				</template>
			</NcColorPicker>
		</template>
		<template #counter>
			<div v-if="device.enabled || timerOn" class="counter">
				<div v-if="device.enabled && device.lineEnabled" :title="t('phonetrack', 'Show line')">
					<ChartTimelineVariantIcon
						class="status-icon"
						:size="20" />
				</div>
				<div v-if="device.enabled && device.autoZoom" :title="t('phonetrack', 'Auto-zoom')">
					<CrosshairsIcon
						class="status-icon"
						:size="20" />
				</div>
				<div v-if="timerOn"
					class="timer">
					<strong>{{ deleteCounter }}</strong>
				</div>
				<CursorMoveIcon v-if="isDragged" :size="20" class="icon-move" />
			</div>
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
					:disabled="!device.enabled"
					@click="onZoomClick">
					<template #icon>
						<MagnifyExpandIcon :size="20" />
					</template>
					{{ t('phonetrack', 'Zoom to bounds') }}
				</NcActionButton>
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
						<TrashCanOutlineIcon :size="20" />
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
					:modelValue="device.colorCriteria"
					:value="c.id"
					@change="onCriteriaChange(c.id)">
					{{ c.label }}
				</NcActionRadio>
			</template>
		</template>
	</NcAppNavigationItem>
</template>

<script>
import ChartTimelineVariantIcon from 'vue-material-design-icons/ChartTimelineVariant.vue'
import CrosshairsIcon from 'vue-material-design-icons/Crosshairs.vue'
import MagnifyExpandIcon from 'vue-material-design-icons/MagnifyExpand.vue'
import InformationOutlineIcon from 'vue-material-design-icons/InformationOutline.vue'
import ChartLineIcon from 'vue-material-design-icons/ChartLine.vue'
import PaletteIcon from 'vue-material-design-icons/Palette.vue'
import BrushIcon from 'vue-material-design-icons/Brush.vue'
import TrashCanOutlineIcon from 'vue-material-design-icons/TrashCanOutline.vue'
import ChevronLeftIcon from 'vue-material-design-icons/ChevronLeft.vue'
import UndoIcon from 'vue-material-design-icons/Undo.vue'
import CursorMoveIcon from 'vue-material-design-icons/CursorMove.vue'

import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActionRadio from '@nextcloud/vue/components/NcActionRadio'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcColorPicker from '@nextcloud/vue/components/NcColorPicker'

import ColoredDot from './ColoredDot.vue'
import DeviceItem from '../mixins/DeviceItem.js'

import { COLOR_CRITERIAS } from '../constants.js'
import { emit } from '@nextcloud/event-bus'

export default {
	name: 'NavigationDeviceItem',
	components: {
		ColoredDot,
		NcAppNavigationItem,
		NcActionButton,
		NcActionRadio,
		NcActionCheckbox,
		NcColorPicker,
		PaletteIcon,
		TrashCanOutlineIcon,
		InformationOutlineIcon,
		ChartLineIcon,
		ChevronLeftIcon,
		BrushIcon,
		MagnifyExpandIcon,
		ChartTimelineVariantIcon,
		CrosshairsIcon,
		UndoIcon,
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

		session: {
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
	},

	methods: {
		onClick(e) {
			if (e.target.tagName !== 'DIV') {
				emit('device-clicked', { deviceId: this.device.id, sessionId: this.session.id })
			}
		},

		onDragStart(e) {
			e.dataTransfer.setData('sessionId', this.session.id)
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
:deep(.app-navigation-entry-link) {
	padding: 0 !important;
}

:deep(.app-navigation-entry-icon) {
	flex: 0 0 38px !important;
	width: 38px !important;
}

:deep(.app-navigation-entry .status-icon) {
	color: var(--color-main-text) !important;
}

:deep(.app-navigation-entry.active .status-icon) {
	color: var(--color-primary-element-text) !important;
}

.deviceActive {
	font-weight: bold;
}

.icon-move {
	color: var(--color-element-success);
}

.counter {
	display: flex;
	align-items: center;
	gap: 4px;
	.timer {
		margin-left: 4px;
	}
}
</style>
