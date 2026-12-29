<!--
  - SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcContent appName="phonetrack"
		:class="{ 'app-phonetrack-embedded': isEmbedded }">
		<PhonetrackNavigation
			:sessions="sessionList"
			:compact="isCompactMode"
			:selectedSessionId="selectedSessionId"
			:loadingDevicePoints="loadingDevicePoints"
			:settings="state?.settings" />
		<NcAppContent
			class="phonetrack-app-content"
			:class="{ mapWithTopLeftButton }"
			:listMaxWidth="50"
			:listMinWidth="20"
			:listSize="20"
			:showDetails="showDetails"
			@update:showDetails="onUpdateShowDetails">
			<template v-if="!isCompactMode" #list>
				<NcEmptyContent v-if="selectedSession === null"
					:name="t('phonetrack', 'No selected session')"
					:title="t('phonetrack', 'No selected session')"
					class="list-empty-content">
					<template #icon>
						<PhonetrackIcon />
					</template>
				</NcEmptyContent>
				<DeviceList v-else
					:session="selectedSession"
					:settings="state.settings"
					:isMobile="isMobile" />
			</template>
			<MaplibreMap
				:settings="state?.settings"
				:useTerrain="state?.settings?.use_terrain === '1'"
				:terrainScale="parseFloat(state?.settings?.terrainExaggeration) || undefined"
				:useGlobe="state?.settings?.use_globe === '1'"
				:useSky="state?.settings?.use_sky === '1'"
				:showMousePositionControl="(state?.settings.show_mouse_position_control ?? '1') === '1'"
				:tracksToDraw="enabledDevices"
				:unit="distanceUnit"
				:withTopLeftButton="mapWithTopLeftButton"
				:cursor="mapCursor"
				:chartDevice="chartDevice"
				:chartFilters="filters"
				:chartDisplayedDatasets="chartDisplayedDatasets"
				@chartDismissed="mapChartDevice = null"
				@mapClicked="onMapClicked"
				@mapBoundsChange="storeBounds"
				@mapStateChange="saveOptions">
				<template #default="{ map }">
					<div v-for="d in enabledDevices"
						:key="d.id">
						<DeviceSingleColor v-if="d.colorCriteria === COLOR_CRITERIAS.none.id"
							:device="d"
							:map="map"
							:layerId="'device-' + d.id"
							:filters="filters"
							:lineWidth="numericSetting('line_width', 6)"
							:color="d.color ?? undefined"
							:borderColor="deviceBorderColor"
							:border="(state.settings.line_border ?? '1') === '1'"
							:arrows="state.settings.direction_arrows === '1'"
							:arrowsSpacing="numericSetting('arrows_spacing', 200)"
							:arrowsScaleFactor="numericSetting('arrows_scale_factor', 1)"
							:draggablePoints="(state.settings.draggable_points ?? '1') === '1'"
							:opacity="numericSetting('line_opacity', 1)"
							:cutDistance="parseFloat(state.settings.cutdistance) || null"
							:cutTime="parseFloat(state.settings.cuttime) || null"
							:distanceUnit="state.settings.distance_unit ?? 'metric'" />
						<DeviceGradientColorSegments v-else
							:device="d"
							:map="map"
							:layerId="'device-' + d.id"
							:colorCriteria="d.colorCriteria"
							:filters="filters"
							:lineWidth="numericSetting('line_width', 6)"
							:color="d.color ?? undefined"
							:borderColor="deviceBorderColor"
							:border="(state.settings.line_border ?? '1') === '1'"
							:arrows="state.settings.direction_arrows === '1'"
							:arrowsSpacing="numericSetting('arrows_spacing', 200)"
							:arrowsScaleFactor="numericSetting('arrows_scale_factor', 1)"
							:draggablePoints="(state.settings.draggable_points ?? '1') === '1'"
							:opacity="numericSetting('line_opacity', 1)"
							:cutDistance="parseFloat(state.settings.cutdistance) || null"
							:cutTime="parseFloat(state.settings.cuttime) || null"
							:distanceUnit="state.settings.distance_unit ?? 'metric'" />
					</div>
					<PolygonFill v-if="geofenceLngLats !== null"
						:map="map" :lngLatsList="geofenceLngLats" layerId="geofence" />
					<PolygonFill v-if="hoveredSessionBoundsLngLats !== null"
						:map="map" :lngLatsList="hoveredSessionBoundsLngLats" layerId="session-bounds" />
					<ChartPopups
						:settings="state?.settings"
						:map="map" />
				</template>
			</MaplibreMap>
		</NcAppContent>
		<SessionSidebar v-if="sidebarSessionId !== null && sidebarDeviceId === null"
			:show="showSidebar"
			:activeTab="activeSidebarTab"
			:session="sidebarSession"
			:settings="state.settings"
			@update:active="onUpdateActiveTab"
			@close="showSidebar = false" />
		<DeviceSidebar v-else-if="sidebarSessionId !== null && sidebarDeviceId !== null"
			:show="showSidebar"
			:activeTab="activeSidebarTab"
			:device="sidebarDevice"
			:filters="filters"
			:displayedDatasets="chartDisplayedDatasets"
			:session="sidebarSession"
			:settings="state.settings"
			:addingPoint="addingPoint"
			@update:active="onUpdateActiveTab"
			@close="showSidebar = false" />
		<FiltersSidebar v-else-if="showFiltersSidebar"
			:show="showSidebar"
			:settings="state.settings"
			@close="showSidebar = false" />
		<PhonetrackSettingsDialog
			:settings="state.settings" />
		<PointEditModal v-if="editingPoint"
			:point="pointToEdit"
			:distanceUnit="distanceUnit"
			@close="editingPoint = false" />
	</NcContent>
</template>

<script>
import PhonetrackIcon from './components/icons/PhonetrackIcon.vue'

import { generateUrl } from '@nextcloud/router'
import { loadState } from '@nextcloud/initial-state'
import axios from '@nextcloud/axios'
import { showError, showSuccess, showUndo, showWarning, getDialogBuilder } from '@nextcloud/dialogs'
import { emit, subscribe, unsubscribe } from '@nextcloud/event-bus'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import debounce from 'debounce'

import { COLOR_CRITERIAS } from './constants.js'

import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'

import PhonetrackNavigation from './components/PhonetrackNavigation.vue'

import { getFiltersFromSettings, getDisplayedChartDatasets, getFilteredPoints, getNumericSetting } from './utils.js'
import { nowUnix } from './utils/dateFormat.js'
import { getCurrentUser } from '@nextcloud/auth'

import { defineAsyncComponent } from 'vue'

export default {
	name: 'App',

	components: {
		PhonetrackIcon,
		ChartPopups: defineAsyncComponent(() => import('./components/map/ChartPopups.vue')),
		DeviceGradientColorSegments: defineAsyncComponent(() => import('./components/map/DeviceGradientColorSegments.vue')),
		PolygonFill: defineAsyncComponent(() => import('./components/map/PolygonFill.vue')),
		DeviceSingleColor: defineAsyncComponent(() => import('./components/map/DeviceSingleColor.vue')),
		MaplibreMap: defineAsyncComponent(() => import('./components/map/MaplibreMap.vue')),
		DeviceSidebar: defineAsyncComponent(() => import('./components/DeviceSidebar.vue')),
		SessionSidebar: defineAsyncComponent(() => import('./components/SessionSidebar.vue')),
		FiltersSidebar: defineAsyncComponent(() => import('./components/FiltersSidebar.vue')),
		PhonetrackNavigation,
		DeviceList: defineAsyncComponent(() => import('./components/DeviceList.vue')),
		PhonetrackSettingsDialog: defineAsyncComponent(() => import('./components/PhonetrackSettingsDialog.vue')),
		PointEditModal: defineAsyncComponent(() => import('./components/PointEditModal.vue')),
		NcAppContent,
		NcContent,
		NcEmptyContent,
	},

	provide() {
		return {
			sessions: () => this.state.sessions,
			isPublicPage: loadState('phonetrack', 'phonetrack-state', {}).isPublicPage ?? false,
		}
	},

	props: {
	},

	data() {
		return {
			isMobile: useIsMobile(),
			state: loadState('phonetrack', 'phonetrack-state', {}),
			mapNorth: null,
			mapEast: null,
			mapSouth: null,
			mapWest: null,
			COLOR_CRITERIAS,
			showSidebar: false,
			activeSidebarTab: '',
			sidebarSessionId: null,
			sidebarDeviceId: null,
			// device explicitly displayed below the map with the
			// "Display chart below the map" device action
			mapChartDevice: null,
			showFiltersSidebar: false,
			isEmbedded: false,
			showDetails: true,
			geofenceLngLats: null,
			geofenceCleanupTimeout: null,
			hoveredSessionBoundsLngLats: null,
			addingPointToast: null,
			addingPoint: false,
			addingPointRequestLoading: false,
			movingPointToast: null,
			movingPoint: null,
			movingPointRequestLoading: false,
			loadingDevicePoints: false,
			editingPoint: null,
			editingPointPath: null,
			// timestamp filter bounds of the last points fetch, so that
			// 'filter-changed' only refetches when the fetch window changes
			lastRefetchTimeBounds: null,
			// updated each time the points are refreshed so a rolling
			// timestamp filter moves with the refresh time
			nowTs: nowUnix(),
		}
	},

	computed: {
		isPublicPage() {
			return this.state.isPublicPage ?? false
		},

		mapWithTopLeftButton() {
			return this.isCompactMode || this.isMobile
		},

		distanceUnit() {
			return this.state?.settings?.distance_unit ?? 'metric'
		},

		isCompactMode() {
			return (this.state?.settings?.compact_mode ?? '1') === '1'
		},

		sessionList() {
			return Object.values(this.state.sessions)
		},

		selectedSessionId() {
			if (this.state.settings.selected_session_id === '') {
				return 0
			}
			const parsedValue = parseInt(this.state.settings.selected_session_id)
			return isNaN(parsedValue) ? this.state.settings.selected_session_id : parsedValue
		},

		selectedSession() {
			return this.state.sessions[this.selectedSessionId] ?? null
		},

		sidebarSession() {
			if (this.sidebarSessionId === null) {
				return null
			}
			return this.state.sessions[this.sidebarSessionId] ?? null
		},

		sidebarDevice() {
			if (this.sidebarSessionId === null || this.sidebarDeviceId === null) {
				return null
			}
			return this.state.sessions[this.sidebarSessionId]?.devices[this.sidebarDeviceId] ?? null
		},

		chartDisplayedDatasets() {
			return getDisplayedChartDatasets(this.state?.settings)
		},

		// device whose chart is displayed below the map: the device explicitly
		// requested with the "Display chart below the map" action, which the
		// chart follows while it is still selected in the sidebar, has points
		// and is enabled on the map
		chartDevice() {
			return (this.mapChartDevice !== null
				&& this.sidebarDevice?.lineEnabled
				&& this.sidebarDevice?.points?.length > 0)
				? this.sidebarDevice
				: null
		},

		enabledDevices() {
			const dd = Object.values(this.state.sessions)
				.filter(session => session.enabled)
				.reduce((acc, session) => {
					acc.push(...Object.values(session.devices).filter(device => device.enabled))
					return acc
				}, [])
			console.debug('enabledDevices')
			return dd
		},

		mapCursor() {
			return this.addingPointRequestLoading || this.updatingPointRequestLoading
				? 'progress'
				: this.addingPoint || this.movingPoint
					? 'crosshair'
					: undefined
		},

		pointToEdit() {
			if (this.editingPoint && this.editingPointPath) {
				const { sessionId, deviceId, pointId } = this.editingPointPath
				return this.state.sessions[sessionId].devices[deviceId].points.find(p => p.id === pointId)
			}
			return null
		},

		deviceBorderColor() {
			return ['satellite', 'dark'].includes(this.state.settings.mapStyle)
				? 'white'
				: 'black'
		},

		filters() {
			return getFiltersFromSettings(this.state.settings, this.nowTs)
		},
	},

	watch: {
		showSidebar() {
			emit('sidebar-toggled')
		},

		sidebarDevice(device) {
			// the map chart goes away (like a manual dismissal) when
			// something else than a device is selected in the sidebar
			if (this.mapChartDevice !== null && device === null) {
				this.mapChartDevice = null
			}
		},
	},

	beforeMount() {
		// handle GET params
		const paramString = window.location.search.slice(1)

		const urlParams = new URLSearchParams(paramString)
		this.isEmbedded = urlParams.get('embedded') === '1'

		console.debug('phonetrack state', this.state)
	},

	mounted() {
		/*
		if (this.isPublicPage) {
			setTimeout(() => {
				emit('toggle-navigation', { open: false })
			}, 2000)
		}
		*/

		subscribe('save-settings', this.saveOptions)
		subscribe('save-settings-debounced', this.saveOptionsDebounced)
		subscribe('tile-server-deleted', this.onTileServerDeleted)
		subscribe('tile-server-added', this.onTileServerAdded)
		subscribe('tile-server-edited', this.onTileServerEdited)
		subscribe('create-session', this.onCreateSession)
		subscribe('delete-session', this.onDeleteSession)
		subscribe('update-session', this.onUpdateSession)
		subscribe('rotate-session-token', this.onRotateSessionToken)
		subscribe('rotate-public-view-token', this.onRotatePublicViewToken)
		subscribe('rotate-name-token', this.onRotateNameToken)
		subscribe('rotate-public-share-token', this.onRotatePublicShareToken)
		subscribe('rotate-share-token', this.onRotateShareToken)
		subscribe('import-session', this.onImportSession)
		subscribe('session-click', this.onSessionClick)
		subscribe('session-details-click', this.onSessionDetailsClicked)
		subscribe('session-share-click', this.onSessionShareClicked)
		subscribe('session-link-click', this.onSessionLinkClicked)
		subscribe('session-toggle-all-device-lines', this.onSessionToggleAllDeviceLines)
		subscribe('zoom-on-session', this.onZoomOnSession)
		subscribe('session-hover-in', this.onSessionHoverIn)
		subscribe('session-hover-out', this.onSessionHoverOut)
		subscribe('update-device', this.onUpdateDevice)
		subscribe('delete-device', this.onDeleteDevice)
		subscribe('new-name-reservation', this.onNewNameReservation)
		subscribe('device-clicked', this.onDeviceClicked)
		subscribe('device-details-click', this.onDeviceDetailsClicked)
		subscribe('device-display-chart-click', this.onDeviceDisplayChartClicked)
		subscribe('add-point-device', this.onAddDevicePoint)
		subscribe('device-point-deleted', this.onDevicePointDeleted)
		subscribe('device-point-move', this.onMoveDevicePoint)
		subscribe('device-point-moved', this.movePoint)
		subscribe('device-point-edit', this.onEditDevicePoint)
		subscribe('device-point-save', this.onSaveDevicePoint)
		subscribe('zoom-on-device', this.onZoomOnDevice)
		subscribe('stop-add-point-device', this.onStopAddDevicePoint)
		subscribe('add-public-share', this.onAddPublicShare)
		subscribe('update-public-share', this.onUpdatePublicShare)
		subscribe('delete-public-share', this.onDeletePublicShare)
		subscribe('add-share', this.onAddShare)
		subscribe('delete-share', this.onDeleteShare)
		subscribe('show-geofence', this.onShowGeofence)
		subscribe('create-geofence', this.onCreateGeofence)
		subscribe('save-geofence', this.onSaveGeofence)
		subscribe('delete-geofence', this.onDeleteGeofence)
		subscribe('create-proxim', this.onCreateProxim)
		subscribe('save-proxim', this.onSaveProxim)
		subscribe('delete-proxim', this.onDeleteProxim)
		subscribe('refresh-clicked', this.onRefreshClicked)
		subscribe('refresh-countdown-end', this.onRefreshClicked)
		subscribe('filter-changed', this.onFilterChanged)
		// the points were initially fetched within the current timestamp filter bounds
		this.lastRefetchTimeBounds = this.getRefetchTimeBounds()
		subscribe('show-filters', this.onShowFilters)
		subscribe('device-list-show-map', this.onDeviceListShowDetailsClicked)
		emit('nav-toggled')

		this.loadAllSessions()
			.then(() => {
				if (this.isPublicPage) {
					const sessionId = Object.keys(this.state.sessions)[0]
					this.onZoomOnSession({ sessionId, animate: false })
				}
			})
	},

	beforeUnmount() {
		unsubscribe('save-settings', this.saveOptions)
		unsubscribe('save-settings-debounced', this.saveOptionsDebounced)
		unsubscribe('tile-server-deleted', this.onTileServerDeleted)
		unsubscribe('tile-server-added', this.onTileServerAdded)
		unsubscribe('tile-server-edited', this.onTileServerEdited)
		unsubscribe('create-session', this.onCreateSession)
		unsubscribe('delete-session', this.onDeleteSession)
		unsubscribe('update-session', this.onUpdateSession)
		unsubscribe('rotate-session-token', this.onRotateSessionToken)
		unsubscribe('rotate-public-view-token', this.onRotatePublicViewToken)
		unsubscribe('rotate-name-token', this.onRotateNameToken)
		unsubscribe('rotate-public-share-token', this.onRotatePublicShareToken)
		unsubscribe('rotate-share-token', this.onRotateShareToken)
		unsubscribe('import-session', this.onImportSession)
		unsubscribe('session-click', this.onSessionClick)
		unsubscribe('session-details-click', this.onSessionDetailsClicked)
		unsubscribe('session-share-click', this.onSessionShareClicked)
		unsubscribe('session-link-click', this.onSessionLinkClicked)
		unsubscribe('session-toggle-all-device-lines', this.onSessionToggleAllDeviceLines)
		unsubscribe('zoom-on-session', this.onZoomOnSession)
		unsubscribe('session-hover-in', this.onSessionHoverIn)
		unsubscribe('session-hover-out', this.onSessionHoverOut)
		unsubscribe('update-device', this.onUpdateDevice)
		unsubscribe('delete-device', this.onDeleteDevice)
		unsubscribe('new-name-reservation', this.onNewNameReservation)
		unsubscribe('device-clicked', this.onDeviceClicked)
		unsubscribe('device-display-chart-click', this.onDeviceDisplayChartClicked)
		unsubscribe('add-point-device', this.onAddDevicePoint)
		unsubscribe('device-point-deleted', this.onDevicePointDeleted)
		unsubscribe('device-point-move', this.onMoveDevicePoint)
		unsubscribe('device-point-moved', this.movePoint)
		unsubscribe('device-point-edit', this.onEditDevicePoint)
		unsubscribe('device-point-save', this.onSaveDevicePoint)
		unsubscribe('zoom-on-device', this.onZoomOnDevice)
		unsubscribe('stop-add-point-device', this.onStopAddDevicePoint)
		unsubscribe('add-public-share', this.onAddPublicShare)
		unsubscribe('update-public-share', this.onUpdatePublicShare)
		unsubscribe('delete-public-share', this.onDeletePublicShare)
		unsubscribe('add-share', this.onAddShare)
		unsubscribe('delete-share', this.onDeleteShare)
		unsubscribe('show-geofence', this.onShowGeofence)
		unsubscribe('create-geofence', this.onCreateGeofence)
		unsubscribe('save-geofence', this.onSaveGeofence)
		unsubscribe('delete-geofence', this.onDeleteGeofence)
		unsubscribe('create-proxim', this.onCreateProxim)
		unsubscribe('save-proxim', this.onSaveProxim)
		unsubscribe('delete-proxim', this.onDeleteProxim)
		unsubscribe('refresh-clicked', this.onRefreshClicked)
		unsubscribe('refresh-countdown-end', this.onRefreshClicked)
		unsubscribe('filter-changed', this.onFilterChanged)
		unsubscribe('show-filters', this.onShowFilters)
		unsubscribe('device-list-show-map', this.onDeviceListShowDetailsClicked)
	},

	methods: {
		numericSetting(key, defaultValue) {
			return getNumericSetting(this.state.settings, key, defaultValue)
		},

		storeBounds({ north, east, south, west }) {
			this.mapNorth = north
			this.mapEast = east
			this.mapSouth = south
			this.mapWest = west
		},

		saveOptionsDebounced(values) {
			Object.assign(this.state.settings, values)
			this.debouncedStoreOptions(values)
		},

		debouncedStoreOptions: debounce(function(values) {
			this.storeSettings(values)
		}, 1000),

		saveOptions(values) {
			Object.assign(this.state.settings, values)
			this.storeSettings(values)
		},

		storeSettings(values) {
			console.debug('[phonetrack] settings saved', this.state.settings)
			if (this.isPublicPage) {
				return
			}
			const req = {
				values,
			}
			const url = generateUrl('/apps/phonetrack/saveOptionValues')
			axios.put(url, req).then(() => {
			}).catch((error) => {
				showError(t('phonetrack', 'Failed to save the settings'))
				console.debug(error)
			})
		},

		onShowFilters() {
			// toggle: close the sidebar if the filters are already displayed in it
			if (this.showSidebar && this.showFiltersSidebar) {
				this.showSidebar = false
				return
			}
			this.sidebarDeviceId = null
			this.sidebarSessionId = null
			this.showSidebar = true
			this.showFiltersSidebar = true
		},

		onUpdateActiveTab(tabId) {
			console.debug('active tab change', tabId)
			this.activeSidebarTab = tabId
		},

		onDeviceDetailsClicked({ deviceId, sessionId }) {
			this.showFiltersSidebar = false
			this.sidebarDeviceId = deviceId
			this.sidebarSessionId = sessionId
			this.showSidebar = true
			this.activeSidebarTab = 'device-details'
			console.debug('[phonetrack] device details click', sessionId, deviceId)
		},

		onDeviceDisplayChartClicked({ deviceId, sessionId }) {
			this.mapChartDevice = { sessionId, deviceId }
			// select the device for the sidebar without opening it
			this.showFiltersSidebar = false
			this.sidebarDeviceId = deviceId
			this.sidebarSessionId = sessionId
			console.debug('[phonetrack] display chart click', sessionId, deviceId)
		},

		onSessionDetailsClicked(sessionId) {
			this.showFiltersSidebar = false
			this.sidebarDeviceId = null
			this.sidebarSessionId = sessionId
			this.showSidebar = true
			this.activeSidebarTab = 'session-settings'
			console.debug('[phonetrack] session details click', sessionId)
		},

		onSessionShareClicked(sessionId) {
			this.showFiltersSidebar = false
			this.sidebarDeviceId = null
			this.sidebarSessionId = sessionId
			this.showSidebar = true
			this.activeSidebarTab = 'session-share'
			console.debug('[phonetrack] share click', sessionId)
		},

		onSessionLinkClicked(sessionId) {
			this.showFiltersSidebar = false
			this.sidebarDeviceId = null
			this.sidebarSessionId = sessionId
			this.showSidebar = true
			this.activeSidebarTab = 'session-links'
			console.debug('[phonetrack] links click', sessionId)
		},

		onSessionToggleAllDeviceLines({ sessionId }) {
			const session = this.state.sessions[sessionId]
			const allLinesEnabled = Object.values(session.devices).every(d => d.lineEnabled)
			Object.values(session.devices).forEach(device => {
				if (allLinesEnabled) {
					this.onUpdateDevice({ sessionId, deviceId: device.id, values: { lineEnabled: false } })
				} else {
					this.onUpdateDevice({ sessionId, deviceId: device.id, values: { lineEnabled: true } })
				}
			})
		},

		onImportSession(path) {
			const req = {
				path,
			}
			const url = generateUrl('/apps/phonetrack/import-session')
			axios.post(url, req).then((response) => {
				const session = response.data
				this.state.sessions[session.id] = session
			}).catch((error) => {
				console.error(error)
				showError(t('phonetrack', 'Failed to import the session'))
			})
		},

		onCreateSession(name) {
			if (!name) {
				showError(t('phonetrack', 'Invalid session name'))
				return
			}
			const req = {
				name,
			}
			const url = generateUrl('/apps/phonetrack/session')
			axios.post(url, req).then((response) => {
				const session = response.data
				this.state.sessions[session.id] = session
			}).catch((error) => {
				console.error(error)
				if (error.response.data.error === 'already_exists') {
					showError(t('phonetrack', 'This session name already used'))
				} else {
					showError(t('phonetrack', 'Failed to create the session'))
				}
			})
		},

		onDeleteSession({ sessionId, sessionName }) {
			const dialog = getDialogBuilder(t('phonetrack', 'Confirm session deletion'))
				.setText(t('phonetrack', 'Are you sure you want to delete the session {sessionName} ?', { sessionName }))
				.setSeverity('warning')
				.addButton({
					label: t('phonetrack', 'Delete'),
					variant: 'warning',
					callback: () => this.deleteSession(sessionId),
				})
				.addButton({
					label: t('phonetrack', 'Cancel'),
					callback: () => {},
				})
				.build()
				.show()
		},

		deleteSession(sessionId) {
			const url = generateUrl('/apps/phonetrack/session/' + sessionId)
			axios.delete(url).then(() => {
				if (this.state.sessions[sessionId]) {
					if (this.showSidebar && this.sidebarSessionId === sessionId) {
						this.showSidebar = false
						this.sidebarSessionId = null
					}
					delete this.state.sessions[sessionId]
				}
			}).catch((error) => {
				console.error(error)
				showError(t('phonetrack', 'Failed to delete the session'))
			})
		},

		async updateSession(sessionId, values) {
			// only update the session if it's owned by the current user
			const session = this.state.sessions[sessionId]
			if (this.isPublicPage || session.user !== getCurrentUser()?.uid) {
				return
			}
			const req = {
				...values,
			}
			const url = generateUrl('/apps/phonetrack/session/' + sessionId)
			try {
				const response = await axios.put(url, req)
				return response
			} catch (error) {
				console.error(error)
				showError(t('phonetrack', 'Failed to save the session'))
				throw error
			}
		},

		onSessionClick(sessionId) {
			const session = this.state.sessions[sessionId]
			if (this.isCompactMode) {
				if (session.enabled) {
					this.onDisableSession(sessionId)
				} else {
					this.onEnableSession(sessionId)
				}
			} else {
				if (sessionId === this.selectedSessionId) {
					if (session.enabled) {
						this.onDisableSession(sessionId)
						this.saveOptions({ selected_session_id: '' })
					} else {
						this.onEnableSession(sessionId)
						this.saveOptions({ selected_session_id: sessionId })
					}
				} else {
					if (!session.enabled) {
						this.onEnableSession(sessionId)
					}
					this.saveOptions({ selected_session_id: sessionId })
				}
			}
		},

		onEnableSession(sessionId) {
			this.loadSession(sessionId)
			this.state.sessions[sessionId].enabled = true
			if (!this.isPublicPage) {
				this.updateSession(sessionId, { enabled: true })
			}
		},

		onDisableSession(sessionId) {
			this.state.sessions[sessionId].enabled = false
			if (!this.isPublicPage) {
				this.updateSession(sessionId, { enabled: false })
			}
		},

		onUpdateSession(data) {
			this.updateSession(data.sessionId, data.values).then(() => {
				const session = this.state.sessions[data.sessionId]
				Object.assign(session, data.values)
			})
		},

		onRotateSessionToken({ sessionId }) {
			this.confirmTokenRegeneration(
				t('phonetrack', 'Regenerating the session token will invalidate all logging links of this session.'),
				() => this.rotateSessionToken(sessionId),
			)
		},

		onRotatePublicViewToken({ sessionId }) {
			this.confirmTokenRegeneration(
				t('phonetrack', 'Regenerating the public view token will invalidate the public watch link and the public API URLs.'),
				() => this.rotatePublicViewToken(sessionId),
			)
		},

		onRotateNameToken({ sessionId, deviceId }) {
			this.confirmTokenRegeneration(
				t('phonetrack', 'Regenerating the name token will invalidate the logging links that use this name token.'),
				() => this.rotateNameToken(sessionId, deviceId),
			)
		},

		onRotatePublicShareToken({ sessionId, publicShareId }) {
			this.confirmTokenRegeneration(
				t('phonetrack', 'Regenerating the share token will invalidate this share link.'),
				() => this.rotatePublicShareToken(sessionId, publicShareId),
			)
		},

		onRotateShareToken({ sessionId, shareId }) {
			this.confirmTokenRegeneration(
				t('phonetrack', 'Regenerating the share token will invalidate the logging links of the user this session is shared with.'),
				() => this.rotateShareToken(sessionId, shareId),
			)
		},

		confirmTokenRegeneration(text, onConfirm) {
			getDialogBuilder(t('phonetrack', 'Confirm token regeneration'))
				.setText(text)
				.setSeverity('warning')
				.addButton({
					label: t('phonetrack', 'Regenerate'),
					variant: 'warning',
					callback: onConfirm,
				})
				.addButton({
					label: t('phonetrack', 'Cancel'),
					callback: () => {},
				})
				.build()
				.show()
		},

		async rotateSessionToken(sessionId) {
			const url = generateUrl('/apps/phonetrack/session/{sessionId}/rotate-token', { sessionId })
			try {
				const response = await axios.post(url, { type: 'token' })
				this.state.sessions[sessionId].token = response.data.token
			} catch (error) {
				console.error(error)
				showError(t('phonetrack', 'Failed to regenerate the session token'))
			}
		},

		async rotatePublicViewToken(sessionId) {
			const url = generateUrl('/apps/phonetrack/session/{sessionId}/rotate-token', { sessionId })
			try {
				const response = await axios.post(url, { type: 'publicviewtoken' })
				this.state.sessions[sessionId].publicviewtoken = response.data.publicviewtoken
			} catch (error) {
				console.error(error)
				showError(t('phonetrack', 'Failed to regenerate the public view token'))
			}
		},

		async rotateNameToken(sessionId, deviceId) {
			const url = generateUrl('/apps/phonetrack/session/{sessionId}/device/{deviceId}/rotate-token', { sessionId, deviceId })
			try {
				const response = await axios.post(url)
				this.state.sessions[sessionId].devices[deviceId].nametoken = response.data.nametoken
			} catch (error) {
				console.error(error)
				showError(t('phonetrack', 'Failed to regenerate the name token'))
			}
		},

		async rotatePublicShareToken(sessionId, publicShareId) {
			const url = generateUrl('/apps/phonetrack/session/{sessionId}/pub-share/{pubShareId}/rotate-token', { sessionId, pubShareId: publicShareId })
			try {
				const response = await axios.post(url)
				const publicShare = this.state.sessions[sessionId].public_shares.find(pubShare => pubShare.id === publicShareId)
				if (publicShare) {
					publicShare.sharetoken = response.data.sharetoken
				}
			} catch (error) {
				console.error(error)
				showError(t('phonetrack', 'Failed to regenerate the share token'))
			}
		},

		async rotateShareToken(sessionId, shareId) {
			const url = generateUrl('/apps/phonetrack/session/{sessionId}/share/{shareId}/rotate-token', { sessionId, shareId })
			try {
				const response = await axios.post(url)
				const share = this.state.sessions[sessionId].shares.find(sh => sh.id === shareId)
				if (share) {
					share.sharetoken = response.data.sharetoken
				}
			} catch (error) {
				console.error(error)
				showError(t('phonetrack', 'Failed to regenerate the share token'))
			}
		},

		onUpdateDevice(data) {
			this.updateDevice(data.sessionId, data.deviceId, data.values).then(() => {
				const device = this.state.sessions[data.sessionId].devices[data.deviceId]
				Object.assign(device, data.values)
				if (data.values.session_id && data.values.session_id !== data.sessionId) {
					// move device
					delete this.state.sessions[data.sessionId].devices[data.deviceId]
					this.state.sessions[data.values.session_id].devices[data.deviceId] = device
					// deal with sidebar stuff
					if (this.sidebarSessionId) {
						this.sidebarSessionId = data.values.session_id
					}
				} else if ([true, false].includes(data.values.lineEnabled)) {
					this.loadDevice(data.sessionId, data.deviceId)
				}
			})
		},

		onDeleteDevice({ sessionId, deviceId }) {
			const url = generateUrl('/apps/phonetrack/session/{sessionId}/device/{deviceId}', { sessionId, deviceId })
			axios.delete(url).then(() => {
				if (this.state.sessions[sessionId]?.devices[deviceId]) {
					if (this.showSidebar && this.sidebarSessionId === sessionId && this.sidebarDeviceId === deviceId) {
						this.showSidebar = false
						this.sidebarSessionId = null
						this.sidebarDeviceId = null
					}
					if (this.mapChartDevice?.sessionId === sessionId && this.mapChartDevice?.deviceId === deviceId) {
						this.mapChartDevice = null
					}
					delete this.state.sessions[sessionId].devices[deviceId]
				}
			}).catch((error) => {
				console.error(error)
				showError(t('phonetrack', 'Failed to delete the device'))
			})
		},

		onDeviceClicked({
			sessionId,
			deviceId,
			// saveEnable = true,
		}) {
			const device = this.state.sessions[sessionId].devices[deviceId]
			device.enabled = !device.enabled
			if (device.enabled) {
				this.loadDevice(sessionId, deviceId)
			}
			this.updateDevice(sessionId, deviceId, { enabled: device.enabled })
		},

		onDevicePointDeleted({ sessionId, deviceId, pointId }) {
			console.debug('onDevicePointDeleted', { sessionId, deviceId, pointId })
			const device = this.state.sessions[sessionId].devices[deviceId]
			const index = device.points.findIndex(p => p.id === pointId)
			if (index === -1) {
				return
			}
			const point = device.points[index]
			const { id: _, ...pointValues } = point
			device.points.splice(index, 1)
			showUndo(
				t('phonetrack', 'The point has been deleted'),
				(e) => {
					this.addPoint(sessionId, deviceId, pointValues, false)
				},
				{ timeout: 5 },
			)
		},

		cancelCustomClick() {
			this.addingPoint = false
			this.addingPointToast?.hideToast()
			this.movingPoint = null
			this.movingPointToast?.hideToast()
		},

		onAddDevicePoint() {
			this.cancelCustomClick()
			this.addingPointToast = showUndo(
				t('phonetrack', 'Click on the map to add a point'),
				(e) => {
					this.addingPoint = null
				},
				{ timeout: -1, close: false },
			)
			this.addingPoint = true
		},

		onStopAddDevicePoint(data) {
			this.cancelCustomClick()
		},

		onMapClicked(lngLat) {
			console.debug('onMapClicked', lngLat, this.addingPoint)
			if (this.addingPoint) {
				this.addPointOnMapClick(lngLat)
			} else if (this.movingPoint) {
				this.mapClickMovePoint(lngLat)
			}
			emit('map-clicked', lngLat)
		},

		onEditDevicePoint({ sessionId, deviceId, pointId }) {
			this.editingPointPath = { sessionId, deviceId, pointId }
			this.editingPoint = true
		},

		onSaveDevicePoint(newPoint) {
			console.debug('onSaveDevicePoint', newPoint)
			const { sessionId, deviceId, pointId } = this.editingPointPath
			const oldPoint = this.state.sessions[sessionId]?.devices[deviceId]?.points?.find(p => p.id === pointId)
			const { id: __, deviceid: ____, ...oldValues } = oldPoint
			const { id: _, deviceid: ___, ...values } = newPoint
			this.updatePoint({ sessionId, deviceId, pointId, values, oldValues })
			this.editingPointPath = null
		},

		onMoveDevicePoint({ sessionId, deviceId, pointId }) {
			this.cancelCustomClick()
			this.movingPointToast = showUndo(
				t('phonetrack', 'Click on the map to move the point'),
				(e) => {
					this.movingPoint = null
				},
				{ timeout: -1, close: false },
			)
			console.debug('moving toast', this.movingPointToast)
			this.movingPoint = { sessionId, deviceId, pointId }
		},

		/**
		 * the map was clicked in move mode, actually move the point
		 */
		mapClickMovePoint(lngLat) {
			if (this.movingPoint === null) {
				return
			}
			const { sessionId, deviceId, pointId } = this.movingPoint
			this.movingPoint = null
			this.movingPointToast?.hideToast()
			console.debug('move point', lngLat, this.movingPoint)
			this.movePoint({ lngLat, sessionId, deviceId, pointId })
		},

		movePoint({ lngLat, sessionId, deviceId, pointId }) {
			const point = this.state.sessions[sessionId]?.devices[deviceId]?.points?.find(p => p.id === pointId)
			const oldValues = {
				lat: point.lat,
				lon: point.lon,
			}
			const values = {
				lat: lngLat.lat,
				lon: lngLat.lng,
			}
			this.updatePoint({ sessionId, deviceId, pointId, values, oldValues })
		},

		updatePoint({ sessionId, deviceId, pointId, values, oldValues }) {
			this.updatingPointRequestLoading = true
			// replace null values with empty strings so it's saved as null
			const req = Object.keys(values).reduce((acc, key) => {
				acc[key] = values[key] === null ? '' : values[key]
				return acc
			}, {})
			const url = generateUrl('/apps/phonetrack/session/{sessionId}/device/{deviceId}/point/{pointId}', { sessionId, deviceId, pointId })
			return axios.put(url, req).then((response) => {
				console.debug('[phonetrack] update point response', response.data)
				const points = this.state.sessions[sessionId].devices[deviceId].points
				const currentPointIndex = points.findIndex(p => p.id === pointId)
				const point = points[currentPointIndex]
				// only check if we should move the point if a timestamp value is set in the request
				// and if the new timestamp is different than the old one
				// and if we have more than one point
				if (values.timestamp && values.timestamp !== point.timestamp && points.length > 1) {
					// do we need to move the point?
					// does it belong before or after its current position?
					if (
						(
							currentPointIndex > 0
							&& values.timestamp < point.timestamp
							&& values.timestamp < points[currentPointIndex - 1].timestamp
						)
						|| (
							currentPointIndex < points.length - 1
							&& values.timestamp > point.timestamp
							&& values.timestamp > points[currentPointIndex + 1].timestamp
						)
					) {
						// remove it from its current position
						points.splice(currentPointIndex, 1)
						// and find where to put it now
						if (values.timestamp < points[0].timestamp) {
							points.splice(0, 0, point)
							console.debug('MOVED TO FIRST', currentPointIndex, 0)
						} else if (values.timestamp > points[points.length - 1].timestamp) {
							points.push(point)
							console.debug('APPENED AS LAST', currentPointIndex, points.length - 1)
						} else {
							const newPointIndex = points.findIndex(p => p.timestamp >= values.timestamp)
							if (newPointIndex === -1) {
								// the new value is higher than all, this should not happen because it's taken care of before
								points.push(point)
							} else {
								// insert it in the new position
								points.splice(newPointIndex, 0, point)
							}
							console.debug('MOVED', currentPointIndex, newPointIndex)
						}
					} else {
						console.debug('DID NOT MOVE', currentPointIndex)
					}
				}
				Object.assign(point, response.data)
				emit('point-values-updated', pointId)
				// undo only if old values are provided
				if (oldValues) {
					showUndo(
						t('phonetrack', 'The point has been saved'),
						(e) => {
							this.updatePoint({ sessionId, deviceId, pointId, values: oldValues })
						},
						{ timeout: 5 },
					)
				}
			}).catch((error) => {
				console.error(error)
				showError(t('phonetrack', 'Failed to update the point'))
			}).then(() => {
				this.updatingPointRequestLoading = false
			})
		},

		addPointOnMapClick(lngLat) {
			const sessionId = this.sidebarSessionId
			const deviceId = this.sidebarDeviceId
			this.addingPoint = false
			this.addingPointToast?.hideToast()
			const values = {
				timestamp: nowUnix(),
				lat: lngLat.lat,
				lon: lngLat.lng,
				useragent: t('phonetrack', 'Manually added'),
			}
			this.addPoint(sessionId, deviceId, values)
				.then((point) => {
					if (this.state.settings.applyfilters === 'true'
						&& getFilteredPoints([point], this.filters).length === 0) {
						showWarning(t('phonetrack', 'The point you just added is not visible because it does not satisfy the current filters'))
					}
				})
		},

		addPoint(sessionId, deviceId, values, append = true) {
			this.addingPointRequestLoading = true
			const req = {
				...values,
			}
			const url = generateUrl('/apps/phonetrack/session/' + sessionId + '/device/' + deviceId + '/point')
			return axios.post(url, req).then((response) => {
				const point = response.data
				console.debug('point added', point)
				if (append) {
					this.state.sessions[sessionId].devices[deviceId].points.push(point)
				} else {
					const index = this.state.sessions[sessionId].devices[deviceId].points.findIndex(p => p.timestamp >= values.timestamp)
					this.state.sessions[sessionId].devices[deviceId].points.splice(index, 0, point)
				}
				return point
			}).catch((error) => {
				console.error(error)
				console.error(error.response?.data?.error)
				if (error.response?.data?.error === 'session_locked') {
					showError(t('phonetrack', 'The session is locked. Impossible to add the point'))
				} else if (error.response?.data?.error === 'quota_reached') {
					showError(t('phonetrack', 'Your point quota has been reached. Impossible to add the point'))
				} else {
					showError(t('phonetrack', 'Error while adding the point'))
				}
			}).then((point) => {
				this.addingPointRequestLoading = false
				return point
			})
		},

		async updateDevice(sessionId, deviceId, values) {
			// only update the device if it's in a session owned by the current user
			const session = this.state.sessions[sessionId]
			if (this.isPublicPage || session.user !== getCurrentUser()?.uid) {
				return
			}
			const req = {
				...values,
			}
			const url = generateUrl('/apps/phonetrack/session/' + sessionId + '/device/' + deviceId)
			try {
				const response = await axios.put(url, req)
				return response
			} catch (error) {
				console.error(error)
				showError(t('phonetrack', 'Failed to save the device'))
				throw error
			}
		},

		onNewNameReservation({ sessionId, device }) {
			if (this.state.sessions[sessionId].devices[device.id]) {
				this.state.sessions[sessionId].devices[device.id].nametoken = device.nametoken
			} else {
				device.points = []
				this.state.sessions[sessionId].devices[device.id] = device
			}
		},

		onTileServerDeleted(id) {
			const url = generateUrl('/apps/phonetrack/tileservers/{id}', { id })
			axios.delete(url)
				.then((response) => {
					const index = this.state.settings.extra_tile_servers.findIndex(ts => ts.id === id)
					if (index !== -1) {
						this.state.settings.extra_tile_servers.splice(index, 1)
					}
				}).catch((error) => {
					showError(t('phonetrack', 'Failed to delete the tile server'))
					console.debug(error)
				})
		},

		onTileServerAdded(ts) {
			const req = {
				...ts,
			}
			const url = generateUrl('/apps/phonetrack/tileservers')
			axios.post(url, req)
				.then((response) => {
					this.state.settings.extra_tile_servers.push(response.data)
				}).catch((error) => {
					showError(t('phonetrack', 'Failed to add the tile server'))
					console.debug(error)
				})
		},

		onTileServerEdited({ ts, isAdminTileServer }) {
			console.debug('tile server edited', isAdminTileServer, ts)
			const { id: _, ...values } = ts
			const req = {
				...values,
			}
			const url = generateUrl('/apps/phonetrack/tileservers/{id}', { id: ts.id })
			axios.put(url, req)
				.then((response) => {
					const index = this.state.settings.extra_tile_servers.findIndex(item => item.id === ts.id)
					if (index !== -1) {
						Object.assign(this.state.settings.extra_tile_servers[index], values)
					}
				}).catch((error) => {
					showError(t('phonetrack', 'Failed to update the tile server'))
					console.debug(error)
				})
		},

		onAddPublicShare({ sessionId, publicShare }) {
			console.debug('onAddPublicShare', sessionId, publicShare)
			this.state.sessions[sessionId].public_shares.push(publicShare)
		},

		onUpdatePublicShare({ sessionId, publicShareId, values }) {
			const publicShare = this.state.sessions[sessionId].public_shares.find(pubShare => pubShare.id === publicShareId)
			if (publicShare) {
				Object.assign(publicShare, values)
			}
		},

		onDeletePublicShare({ sessionId, publicShareId }) {
			console.debug('onDeletePublicShare', sessionId, publicShareId)
			const publicShareIndex = this.state.sessions[sessionId].public_shares.findIndex(pubShare => pubShare.id === publicShareId)
			if (publicShareIndex !== -1) {
				this.state.sessions[sessionId].public_shares.splice(publicShareIndex, 1)
			}
		},

		onAddShare({ sessionId, share }) {
			console.debug('onAddShare', sessionId, share)
			this.state.sessions[sessionId].shares.push(share)
		},

		onDeleteShare({ sessionId, shareId }) {
			console.debug('onDeleteShare', sessionId, shareId)
			const shareIndex = this.state.sessions[sessionId].shares.findIndex(share => share.id === shareId)
			if (shareIndex !== -1) {
				this.state.sessions[sessionId].shares.splice(shareIndex, 1)
			}
		},

		onUpdateShowDetails(val) {
			this.showDetails = val
		},

		onDeviceListShowDetailsClicked() {
			this.showDetails = true
		},

		onShowGeofence(geofence) {
			console.debug('onShowGeofence', geofence.minlon, geofence.maxlat, geofence.maxlon, geofence.minlat)
			console.debug('onShowGeofence', this.mapWest, this.mapNorth, this.mapEast, this.mapSouth)
			this.geofenceLngLats = [
				[
					[geofence.lonmin, geofence.latmax],
					[geofence.lonmax, geofence.latmax],
					[geofence.lonmax, geofence.latmin],
					[geofence.lonmin, geofence.latmin],
				],
			]
			emit('zoom-on-bounds', {
				nsew: {
					west: geofence.lonmin,
					north: geofence.latmax,
					east: geofence.lonmax,
					south: geofence.latmin,
				},
			})
			clearTimeout(this.geofenceCleanupTimeout)
			this.geofenceCleanupTimeout = setTimeout(() => {
				this.geofenceLngLats = null
			}, 5000)
		},

		onCreateGeofence(data) {
			const req = {
				...data.geofence,
			}
			const url = generateUrl('/apps/phonetrack/session/{sessionId}/device/{deviceId}/geofence', { sessionId: data.sessionId, deviceId: data.deviceId })
			axios.post(url, req).then((response) => {
				this.state.sessions[data.sessionId].devices[data.deviceId].geofences[response.data.id] = response.data
				console.debug('[phonetrack] new geofence list', this.state.sessions[data.sessionId].devices[data.deviceId].geofences)
			}).catch((error) => {
				showError(t('phonetrack', 'Failed to create the geofence'))
				console.debug(error)
			})
		},

		onSaveGeofence(data) {
			const req = {
				...data.geofence,
			}
			const url = generateUrl('/apps/phonetrack/session/{sessionId}/device/{deviceId}/geofence/{geofenceId}', {
				sessionId: data.sessionId,
				deviceId: data.deviceId,
				geofenceId: data.geofence.id,
			})
			axios.put(url, req).then((response) => {
				this.state.sessions[data.sessionId].devices[data.deviceId].geofences[data.geofence.id] = response.data
			}).catch((error) => {
				showError(t('phonetrack', 'Failed to save the geofence'))
				console.debug(error)
			})
		},

		onDeleteGeofence(data) {
			const url = generateUrl('/apps/phonetrack/session/{sessionId}/device/{deviceId}/geofence/{geofenceId}', {
				sessionId: data.sessionId,
				deviceId: data.deviceId,
				geofenceId: data.geofence.id,
			})
			axios.delete(url).then((response) => {
				delete this.state.sessions[data.sessionId].devices[data.deviceId].geofences[data.geofence.id]
				showSuccess(t('phonetrack', 'Geofence {name} has been deleted', { name: data.geofence.name }))
			}).catch((error) => {
				showError(t('phonetrack', 'Failed to delete the geofence'))
				console.debug(error)
			})
		},

		onCreateProxim(data) {
			const req = {
				...data.proxim,
			}
			const url = generateUrl('/apps/phonetrack/session/{sessionId}/device/{deviceId}/proxim', { sessionId: data.sessionId, deviceId: data.deviceId })
			axios.post(url, req).then((response) => {
				this.state.sessions[data.sessionId].devices[data.deviceId].proxims[response.data.id] = response.data
				console.debug('[phonetrack] new proxim list', this.state.sessions[data.sessionId].devices[data.deviceId].proxims)
			}).catch((error) => {
				showError(t('phonetrack', 'Failed to create the proximity alert'))
				console.debug(error)
			})
		},

		onSaveProxim(data) {
			console.debug('onSaveProxim', data)
			const req = {
				...data.proxim,
			}
			const url = generateUrl('/apps/phonetrack/session/{sessionId}/device/{deviceId}/proxim/{proximId}', {
				sessionId: data.sessionId,
				deviceId: data.deviceId,
				proximId: data.proxim.id,
			})
			axios.put(url, req).then((response) => {
				this.state.sessions[data.sessionId].devices[data.deviceId].proxims[data.proxim.id] = response.data
			}).catch((error) => {
				showError(t('phonetrack', 'Failed to save the proximity alert'))
				console.debug(error)
			})
		},

		onDeleteProxim(data) {
			const url = generateUrl('/apps/phonetrack/session/{sessionId}/device/{deviceId}/proxim/{proximId}', {
				sessionId: data.sessionId,
				deviceId: data.deviceId,
				proximId: data.proxim.id,
			})
			axios.delete(url).then((response) => {
				delete this.state.sessions[data.sessionId].devices[data.deviceId].proxims[data.proxim.id]
				showSuccess(t('phonetrack', 'Proximity alert {id} has been deleted', { id: data.proxim.id }))
			}).catch((error) => {
				showError(t('phonetrack', 'Failed to delete the proximity alert'))
				console.debug(error)
			})
		},

		loadAllSessions() {
			const loadSessionPromises = []
			Object.values(this.state.sessions).forEach((session) => {
				if (session.enabled) {
					loadSessionPromises.push(this.loadSession(session.id))
				}
			})
			return Promise.all(loadSessionPromises)
		},

		loadSession(sessionId) {
			// load all enabled devices
			const session = this.state.sessions[sessionId]
			const loadDevicePromises = []
			Object.values(session.devices).forEach((device) => {
				if (device.enabled) {
					loadDevicePromises.push(this.loadDevice(sessionId, device.id))
				}
			})
			return Promise.all(loadDevicePromises)
		},

		loadDevice(sessionId, deviceId) {
			const device = this.state.sessions[sessionId].devices[deviceId]
			// if we have points, just get more of'em
			if (device.points.length > 0) {
				return this.getMoreDevicePoints(sessionId, deviceId)
			}
			// first load: get the last points
			const reqParams = {
				params: {
					maxPoints: device.lineEnabled
						? this.numericSetting('nbpointsload', 1000)
						: 1,

					combine: false,
				},
			}
			// take filters into account
			// on first load it's easy, we wanna get everything between min and max filter timestamps
			if (this.filters) {
				if (this.filters.timestampmax) {
					console.debug('[phonetrack] first device refresh, use max ts filter')
					reqParams.params.maxTimestamp = parseInt(this.filters.timestampmax)
				}
				if (this.filters.timestampmin) {
					console.debug('[phonetrack] first device refresh, use min ts filter')
					reqParams.params.minTimestamp = parseInt(this.filters.timestampmin)
				}
			}
			const url = this.isPublicPage
				? generateUrl('/apps/phonetrack/s/{sessionId}/device/{deviceId}/points', {
						sessionId,
						deviceId,
					})
				: generateUrl('/apps/phonetrack/session/{sessionId}/device/{deviceId}/points', {
						sessionId,
						deviceId,
					})

			return axios.get(url, reqParams)
				.then(response => {
					device.points = response.data
					return response
				})
				.catch(error => {
					console.error('Failed to get the device points', error)
				})
		},

		getMoreDevicePoints(sessionId, deviceId) {
			const device = this.state.sessions[sessionId].devices[deviceId]
			const firstPoint = device.points[0]
			const lastPoint = device.points[device.points.length - 1]
			const reqParams = {
				params: {
					maxPoints: device.lineEnabled
						? this.numericSetting('nbpointsload', 1000)
						: 1,

					// we will always get the most recent points in priority
					minTimestamp: lastPoint.timestamp,
					maxTimestamp: firstPoint.timestamp,
					combine: true,
				},
			}
			// take filters into account
			// if the filter max ts is lower, use it
			// if the filter min ts is higher, use it
			if (this.filters) {
				if (this.filters.timestampmax && parseInt(this.filters.timestampmax) < firstPoint.timestamp) {
					console.debug('[phonetrack] refresh: using filter max ts filter because it\'s lower than the first point one')
					reqParams.params.maxTimestamp = parseInt(this.filters.timestampmax)
					// reset point list to avoid having holes in the point history
					device.points = []
				}
				if (this.filters.timestampmin && parseInt(this.filters.timestampmin) > lastPoint.timestamp) {
					console.debug('[phonetrack] refresh: using filter min ts filter because it\'s higher than the last point one')
					reqParams.params.minTimestamp = parseInt(this.filters.timestampmin)
					// reset point list to avoid having holes in the point history
					device.points = []
				}
			}
			const url = this.isPublicPage
				? generateUrl('/apps/phonetrack/s/{sessionId}/device/{deviceId}/points', {
						sessionId,
						deviceId,
					})
				: generateUrl('/apps/phonetrack/session/{sessionId}/device/{deviceId}/points', {
						sessionId,
						deviceId,
					})

			return axios.get(url, reqParams)
				.then(response => {
					if (response.data.before.length > 0) {
						device.points.unshift(...response.data.before)
					}
					if (response.data.after.length > 0) {
						device.points.push(...response.data.after)
					}
					return response
				})
				.catch(error => {
					console.error('Failed to get the device points', error)
				})
		},

		onRefreshClicked() {
			this.refreshAllDevicePoints()
				.then(() => {
					this.autoZoom()
				})
		},

		// the server fetch window of the points only depends on the timestamp filters:
		// the other filters are applied client-side on the loaded points
		getRefetchTimeBounds() {
			return this.filters === null
				? ''
				: (this.filters.timestampmin ?? '') + '@' + (this.filters.timestampmax ?? '')
		},

		onFilterChanged() {
			const bounds = this.getRefetchTimeBounds()
			if (bounds === this.lastRefetchTimeBounds) {
				return
			}
			this.lastRefetchTimeBounds = bounds
			this.debouncedRefreshAllDevicePoints()
		},

		debouncedRefreshAllDevicePoints: debounce(function() {
			this.refreshAllDevicePoints()
		}, 500),

		refreshAllDevicePoints() {
			this.nowTs = nowUnix()
			this.loadingDevicePoints = true
			const loadingPromises = this.enabledDevices.map(device => this.loadDevice(device.session_id, device.id))
			return Promise.all(loadingPromises)
				.then(results => {
					if (results.some(result => result?.code === 'ERR_CANCELED')) {
						console.debug('At least one request has been canceled, do nothing')
					}
				})
				.catch(error => {
					console.error(error)
				})
				.then(() => {
					if (this.isPublicPage) {
						this.loadingDevicePoints = false
						return
					}
					this.refreshSessions().then((newDevicesPromises) => {
						Promise.all(newDevicesPromises)
							.then(results => {
							})
							.catch(error => {
								console.error(error)
							})
							.then(() => {
								this.loadingDevicePoints = false
							})
					})
				})
		},

		// get the sessions again
		// add missing sessions
		// add missing devices
		// refresh freshly added device's points (for enabled devices in enabled sessions, not very likely)
		refreshSessions() {
			const url = generateUrl('/apps/phonetrack/sessions')
			return axios.get(url)
				.then(response => {
					const loadPromises = []
					const sessionsById = response.data
					Object.keys(response.data).forEach(sessionId => {
						const session = sessionsById[sessionId]
						// add missing sessions
						if (!(sessionId in this.state.sessions)) {
							this.state.sessions[sessionId] = sessionsById[sessionId]
							if (session.enabled) {
								// load enabled (freshly added) devices
								loadPromises.push(...Object.values(session.devices)
									.filter(device => device.enabled)
									.map(device => this.loadDevice(device.session_id, device.id)))
							}
						} else {
							// session is already there
							// -> add missing devices
							Object.keys(session.devices).forEach(deviceId => {
								const device = session.devices[deviceId]
								if (!(deviceId in this.state.sessions[sessionId].devices)) {
									this.state.sessions[sessionId].devices[deviceId] = device
									loadPromises.push(this.loadDevice(device.session_id, device.id))
								}
							})
						}
					})
					return loadPromises
				})
		},

		autoZoom() {
			console.debug('[phonetrack] autozoom')
			if (this.state.settings.autozoom !== '1') {
				return
			}
			// get enabled sessions
			const enabledSessions = Object.values(this.state.sessions).filter(s => s.enabled)
			if (enabledSessions.length === 0) {
				console.debug('no enabled sessions, autozoom skipped')
				return
			}
			// get devices with autozoom enabled
			const listOfDeviceBounds = enabledSessions
				.reduce((acc, session) => {
					Object.values(session.devices)
						.filter(d => d.enabled && d.autoZoom)
						.forEach(d => {
							acc.push(this.getDeviceBounds(session.id, d.id))
						})
					return acc
				}, [])
				.filter(bounds => bounds !== null)
			if (listOfDeviceBounds.length === 0) {
				console.debug('no autozoom bounds, autozoom skipped')
				return
			}
			// get their bounds
			const autoZoomBounds = {
				north: listOfDeviceBounds.map(b => b.north).reduce((acc, val) => Math.max(acc, val)),
				south: listOfDeviceBounds.map(b => b.south).reduce((acc, val) => Math.min(acc, val)),
				east: listOfDeviceBounds.map(b => b.east).reduce((acc, val) => Math.max(acc, val)),
				west: listOfDeviceBounds.map(b => b.west).reduce((acc, val) => Math.min(acc, val)),
			}
			emit('zoom-on-bounds', { nsew: autoZoomBounds })
		},

		onZoomOnSession({ sessionId, animate = true }) {
			const session = this.state.sessions[sessionId]
			if (!session.enabled) {
				return
			}
			const nsew = this.getSessionBounds(sessionId)
			if (nsew === null) {
				return
			}
			emit('zoom-on-bounds', { nsew, animate })
		},

		getSessionBounds(sessionId) {
			const session = this.state.sessions[sessionId]
			const deviceBounds = Object.values(session.devices)
				.filter(d => d.enabled)
				.map(d => this.getDeviceBounds(sessionId, d.id))
				.filter(bounds => bounds !== null)
			if (deviceBounds.length === 0) {
				return null
			}
			return {
				north: deviceBounds.map(b => b.north).reduce((acc, val) => Math.max(acc, val)),
				south: deviceBounds.map(b => b.south).reduce((acc, val) => Math.min(acc, val)),
				east: deviceBounds.map(b => b.east).reduce((acc, val) => Math.max(acc, val)),
				west: deviceBounds.map(b => b.west).reduce((acc, val) => Math.min(acc, val)),
			}
		},

		onSessionHoverIn(sessionId) {
			if (this.state.settings.nav_show_hovered_session_bounds !== '1') {
				return
			}
			const session = this.state.sessions[sessionId]
			if (!session?.enabled) {
				return
			}
			const bounds = this.getSessionBounds(sessionId)
			if (bounds === null) {
				return
			}
			this.hoveredSessionBoundsLngLats = [[
				[bounds.west, bounds.north],
				[bounds.east, bounds.north],
				[bounds.east, bounds.south],
				[bounds.west, bounds.south],
			]]
		},

		onSessionHoverOut() {
			this.hoveredSessionBoundsLngLats = null
		},

		onZoomOnDevice({ sessionId, deviceId }) {
			const device = this.state.sessions[sessionId]?.devices[deviceId]
			if (!device.enabled) {
				return
			}
			const bounds = this.getDeviceBounds(sessionId, deviceId)
			if (bounds !== null) {
				emit('zoom-on-bounds', { nsew: bounds })
			}
		},

		getDeviceBounds(sessionId, deviceId) {
			const device = this.state.sessions[sessionId]?.devices[deviceId]
			const points = this.filters === null
				? device.points
				: getFilteredPoints(device.points, this.filters)
			if (points.length === 0) {
				return null
			}
			if (!device.lineEnabled) {
				const lastPoint = points[points.length - 1]
				return {
					north: lastPoint.lat,
					south: lastPoint.lat,
					east: lastPoint.lon,
					west: lastPoint.lon,
				}
			}
			const lats = points.map(p => p.lat)
			const lons = points.map(p => p.lon)
			return {
				north: lats.reduce((acc, val) => Math.max(acc, val)),
				south: lats.reduce((acc, val) => Math.min(acc, val)),
				east: lons.reduce((acc, val) => Math.max(acc, val)),
				west: lons.reduce((acc, val) => Math.min(acc, val)),
			}
		},
	},
}
</script>

<style scoped lang="scss">
body {
	//@media screen and (min-width: 1024px) {
	.app-phonetrack-embedded {
		width: 100%;
		height: 100%;
		margin: 0;
		border-radius: 0;
	}
}

.phonetrack-app-content {
	font-size: var(--font-size) !important;

	:deep(.app-details-toggle) {
		position: absolute;
	}

	&.mapWithTopLeftButton :deep(.app-details-toggle) {
		top: 6px !important;
		left: 12px !important;
	}
	.list-empty-content {
		margin-top: 24px;
	}
}
</style>
