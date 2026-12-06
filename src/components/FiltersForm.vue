<!--
  - SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="filters-form">
		<NcFormBoxSwitch :modelValue="settings.applyfilters === 'true'"
			@update:modelValue="onCheckboxChanged($event, 'applyfilters')">
			<div class="checkbox-inner">
				<FilterIcon :size="20" class="inline-icon" />
				{{ t('phonetrack', 'Use filters') }}
			</div>
		</NcFormBoxSwitch>
		<div class="field-group date">
			<label>
				{{ t('phonetrack', 'Last day:hour:min') }}
			</label>
			<div class="line">
				<NcInputField
					v-model="filters.lastdays"
					type="number"
					min="0"
					step="1"
					:label="t('phonetrack', 'Days')"
					:disabled="!filtersEnabled"
					@update:modelValue="onUpdateLastDuration()" />
				<NcInputField
					v-model="filters.lasthours"
					type="number"
					min="0"
					step="1"
					:label="t('phonetrack', 'Hours')"
					:disabled="!filtersEnabled"
					@update:modelValue="onUpdateLastDuration()" />
				<NcInputField
					v-model="filters.lastmins"
					type="number"
					min="0"
					step="1"
					:label="t('phonetrack', 'Minutes')"
					:disabled="!filtersEnabled"
					@update:modelValue="onUpdateLastDuration()" />
			</div>
		</div>
		<div class="field-group date">
			<label>
				{{ t('phonetrack', 'Minimum date') }}
			</label>
			<NcDateTimePicker
				v-model="filters.timestampmin"
				class="datetime-picker"
				type="datetime"
				confirm
				clearable
				:disabled="!filtersEnabled"
				@update:modelValue="onUpdateDate('min')" />
			<div class="line">
				<NcButton
					:disabled="!filtersEnabled"
					@click="onAddTimestamp('min', -60 * 60 * 24)">
					{{ t('phonetrack', '- 1 day') }}
					<template #icon>
						<CalendarMinusOutlineIcon :size="20" />
					</template>
				</NcButton>
				<NcButton
					:disabled="!filtersEnabled"
					@click="filters.timestampmin = new Date(); onUpdateDate('min')">
					{{ t('phonetrack', 'Now') }}
					<template #icon>
						<CalendarTodayOutlineIcon :size="20" />
					</template>
				</NcButton>
				<NcButton
					:disabled="!filtersEnabled"
					@click="onAddTimestamp('min', 60 * 60 * 24)">
					{{ t('phonetrack', '+ 1 day') }}
					<template #icon>
						<CalendarPlusOutlineIcon :size="20" />
					</template>
				</NcButton>
			</div>
		</div>
		<div class="field-group date">
			<label>
				{{ t('phonetrack', 'Maximum date') }}
			</label>
			<NcDateTimePicker
				v-model="filters.timestampmax"
				class="datetime-picker"
				type="datetime"
				confirm
				clearable
				:disabled="!filtersEnabled"
				@update:modelValue="onUpdateDate('max')" />
			<div class="line">
				<NcButton
					:disabled="!filtersEnabled"
					@click="onAddTimestamp('max', -60 * 60 * 24)">
					{{ t('phonetrack', '- 1 day') }}
					<template #icon>
						<CalendarMinusOutlineIcon :size="20" />
					</template>
				</NcButton>
				<NcButton
					:disabled="!filtersEnabled"
					@click="filters.timestampmax = new Date(); onUpdateDate('max')">
					{{ t('phonetrack', 'Now') }}
					<template #icon>
						<CalendarTodayOutlineIcon :size="20" />
					</template>
				</NcButton>
				<NcButton
					:disabled="!filtersEnabled"
					@click="onAddTimestamp('max', 60 * 60 * 24)">
					{{ t('phonetrack', '+ 1 day') }}
					<template #icon>
						<CalendarPlusOutlineIcon :size="20" />
					</template>
				</NcButton>
			</div>
		</div>
		<div class="field-group date">
			<label>
				{{ t('phonetrack', 'Both dates') }}
			</label>
			<div class="line">
				<NcButton
					:disabled="!filtersEnabled"
					@click="onAddTimestamp('min', -60 * 60 * 24); onAddTimestamp('max', -60 * 60 * 24)">
					{{ t('phonetrack', '- 1 day') }}
					<template #icon>
						<CalendarMinusOutlineIcon :size="20" />
					</template>
				</NcButton>
				<NcButton
					:disabled="!filtersEnabled"
					@click="filters.timestampmin = new Date(); onUpdateDate('min'); filters.timestampmax = new Date(); onUpdateDate('max')">
					{{ t('phonetrack', 'Now') }}
					<template #icon>
						<CalendarTodayOutlineIcon :size="20" />
					</template>
				</NcButton>
				<NcButton
					:disabled="!filtersEnabled"
					@click="onAddTimestamp('min', 60 * 60 * 24); onAddTimestamp('max', 60 * 60 * 24)">
					{{ t('phonetrack', '+ 1 day') }}
					<template #icon>
						<CalendarPlusOutlineIcon :size="20" />
					</template>
				</NcButton>
			</div>
		</div>
		<div v-for="f in floatFields"
			:key="f.key"
			class="field-group">
			<NcInputField
				v-model="filters[f.key + 'min']"
				type="number"
				:label="t('phonetrack', 'Minimum {filterLabel}', { filterLabel: f.label }) + (f.labelUnit ? ' (' + f.labelUnit(distanceUnit) + ')' : '')"
				:min="f.min"
				:step="f.step"
				:max="f.max"
				:disabled="!filtersEnabled"
				:showTrailingButton="!!filters[f.key + 'min']"
				@update:modelValue="onUpdateFloat($event, f, 'min')"
				@trailingButtonClick="filters[f.key + 'min'] = ''; onClearField(f.key, 'min')">
				<template #icon>
					<component :is="f.iconComponent" :size="20" />
				</template>
				<template #trailing-button-icon>
					<CloseIcon :size="20" />
				</template>
			</NcInputField>
			<NcInputField
				v-model="filters[f.key + 'max']"
				type="number"
				:label="t('phonetrack', 'Maximum {filterLabel}', { filterLabel: f.label }) + (f.labelUnit ? ' (' + f.labelUnit(distanceUnit) + ')' : '')"
				:min="f.min"
				:step="f.step"
				:max="f.max"
				:disabled="!filtersEnabled"
				:showTrailingButton="!!filters[f.key + 'max']"
				@update:modelValue="onUpdateFloat($event, f, 'max')"
				@trailingButtonClick="filters[f.key + 'max'] = ''; onClearField(f.key, 'max')">
				<template #icon>
					<component :is="f.iconComponent" :size="20" />
				</template>
				<template #trailing-button-icon>
					<CloseIcon :size="20" />
				</template>
			</NcInputField>
		</div>
		<NcInputField
			v-model="filters.satellitesmin"
			type="number"
			:label="t('phonetrack', 'Minimum satellites')"
			min="0"
			step="1"
			:disabled="!filtersEnabled"
			:showTrailingButton="!!filters.satellitesmin"
			@update:modelValue="saveInt('satellites', 'min')"
			@trailingButtonClick="filters.satellitesmin = ''; onClearField('satellites', 'min')">
			<template #icon>
				<SatelliteVariantIcon :size="20" />
			</template>
			<template #trailing-button-icon>
				<CloseIcon :size="20" />
			</template>
		</NcInputField>
		<NcInputField
			v-model="filters.satellitesmax"
			type="number"
			:label="t('phonetrack', 'Maximum satellites')"
			min="0"
			step="1"
			:disabled="!filtersEnabled"
			:showTrailingButton="!!filters.satellitesmax"
			@update:modelValue="saveInt('satellites', 'max')"
			@trailingButtonClick="filters.satellitesmax = ''; onClearField('satellites', 'max')">
			<template #icon>
				<SatelliteVariantIcon :size="20" />
			</template>
			<template #trailing-button-icon>
				<CloseIcon :size="20" />
			</template>
		</NcInputField>
	</div>
</template>

<script>
import CloseIcon from 'vue-material-design-icons/Close.vue'
import FilterIcon from 'vue-material-design-icons/Filter.vue'
import SatelliteVariantIcon from 'vue-material-design-icons/SatelliteVariant.vue'
import CalendarTodayOutlineIcon from 'vue-material-design-icons/CalendarTodayOutline.vue'
import CalendarMinusOutlineIcon from 'vue-material-design-icons/CalendarMinusOutline.vue'
import CalendarPlusOutlineIcon from 'vue-material-design-icons/CalendarPlusOutline.vue'

import NcInputField from '@nextcloud/vue/components/NcInputField'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcDateTimePicker from '@nextcloud/vue/components/NcDateTimePicker'
import NcButton from '@nextcloud/vue/components/NcButton'

import { emit } from '@nextcloud/event-bus'
import moment from '@nextcloud/moment'

import { floatFields } from '../utils.js'

export default {
	name: 'FiltersForm',
	components: {
		NcInputField,
		NcFormBox,
		NcFormBoxSwitch,
		NcDateTimePickerNative,
		NcDateTimePicker,
		NcButton,
		CloseIcon,
		FilterIcon,
		SatelliteVariantIcon,
		CalendarTodayOutlineIcon,
		CalendarMinusOutlineIcon,
		CalendarPlusOutlineIcon,
	},

	props: {
		settings: {
			type: Object,
			default: () => ({}),
		},
	},

	data() {
		return {
			floatFields,
			filters: {
				...this.getFloatFiltersFromSettings(),
			},
		}
	},

	computed: {
		distanceUnit() {
			return this.settings.distance_unit ?? 'metric'
		},

		filtersEnabled() {
			return this.settings.applyfilters === 'true'
		},
	},

	beforeMount() {
	},

	mounted() {
		console.debug('SETTINGS', { ...this.settings })
		console.debug('FILTER', { ...this.filters })
	},

	methods: {
		getFloatFiltersFromSettings() {
			// settings are stored as raw strings and can be empty or not numeric,
			// in that case the filter falls back to '' (no filter) instead of NaN
			const parseIntOrEmpty = (value) => {
				const parsed = parseInt(value)
				return isNaN(parsed) ? '' : parsed
			}
			const parseFloatOrEmpty = (value) => {
				const parsed = parseFloat(value)
				return isNaN(parsed) ? '' : parsed
			}
			return {
				timestampmin: this.settings.timestampmin ? moment.unix(this.settings.timestampmin).toDate() : null,
				timestampmax: this.settings.timestampmax ? moment.unix(this.settings.timestampmax).toDate() : null,
				lastdays: this.settings.lastdays ?? '',
				lasthours: this.settings.lasthours ?? '',
				lastmins: this.settings.lastmins ?? '',
				...['satellites'].reduce((acc, key) => {
					acc[key + 'min'] = this.settings[key + 'min']
						? parseIntOrEmpty(this.settings[key + 'min'])
						: ''
					acc[key + 'max'] = this.settings[key + 'max']
						? parseIntOrEmpty(this.settings[key + 'max'])
						: ''
					return acc
				}, {}),

				...floatFields.reduce((acc, f) => {
					const parseField = (minMax) => {
						const stored = this.settings[f.key + minMax]
						if (!stored) {
							return ''
						}
						return parseFloatOrEmpty(f.formatter
							? f.formatter(stored, this.settings.distance_unit ?? 'metric')
							: stored)
					}
					acc[f.key + 'min'] = parseField('min')
					acc[f.key + 'max'] = parseField('max')
					return acc
				}, {}),
			}
		},

		onUpdateFloat(val, f, minMax) {
			const rawVal = isNaN(val) || val === ''
				? ''
				: parseFloat(val)
			const convertedVal = (f.parser && rawVal)
				? f.parser(rawVal, this.distanceUnit)
				: rawVal
			console.debug('onUpdateFloat', minMax, val, rawVal, convertedVal)
			emit('save-settings', {
				[f.key + minMax]: convertedVal,
			})
		},

		onClearField(key, minMax) {
			emit('save-settings', {
				[key + minMax]: '',
			})
		},

		saveInt(key, minMax) {
			emit('save-settings', {
				[key + minMax]: this.filters[key + minMax],
			})
		},

		onCheckboxChanged(value, key) {
			emit('save-settings', { [key]: value ? 'true' : 'false' })
			if (key === 'applyfilters') {
				emit('filter-changed')
			}
		},

		onUpdateDate(minMax) {
			const key = 'timestamp' + minMax
			const savedValue = this.filters[key]
				? moment(this.filters[key]).unix()
				: ''
			emit('save-settings', { [key]: savedValue })
			// emit('filter-changed')
		},

		onAddTimestamp(minMax, seconds) {
			if (this.settings['timestamp' + minMax] === null || this.settings['timestamp' + minMax] === '') {
				const now = moment().unix()
				this.filters['timestamp' + minMax] = moment.unix(now + seconds).toDate()
			} else {
				this.filters['timestamp' + minMax] = moment.unix(this.settings['timestamp' + minMax] + seconds).toDate()
			}
			this.onUpdateDate(minMax)
		},

		// save the last day/hour/min values, they are not dates nor fixed durations,
		// the corresponding timestamp is computed from a fresh "now" each time the filters are applied
		onUpdateLastDuration() {
			const parse = (v) => {
				const val = parseInt(v)
				return isNaN(val) || val < 0 ? '' : val
			}
			emit('save-settings', {
				lastdays: parse(this.filters.lastdays),
				lasthours: parse(this.filters.lasthours),
				lastmins: parse(this.filters.lastmins),
			})
			emit('filter-changed')
		},
	},
}
</script>

<style scoped lang="scss">
.filters-form {
	display: flex;
	flex-direction: column;
	gap: 8px;

	h2 {
		margin-top: 0;
	}

	.checkbox-inner {
		display: flex;
	}

	:deep(.datetime-picker button svg) {
		fill: var(--color-primary-element-light-text);
	}

	.field-group {
		margin-bottom: 16px;
		display: flex;
		flex-direction: column;
		gap: 4px;

		&.date {
			border: 2px solid var(--color-border);
			border-radius: var(--border-radius-large);
			padding: 6px;
		}
		.wide {
			width: 100%;
		}
		.line {
			display: flex;
			align-items: center;
			justify-content: space-between;
		}
	}
}
</style>
