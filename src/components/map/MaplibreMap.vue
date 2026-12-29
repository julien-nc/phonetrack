<!--
  - SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="map-wrapper"
		:class="{ withTopLeftButton, withBottomChart: showBottomChart }"
		:style="{ '--tooltip-opacity': tooltipOpacity, '--bottom-chart-height': bottomChartHeight + 'px' }">
		<div id="phonetrack-map" />
		<div v-if="showBottomChart"
			class="map-bottom-chart">
			<NcButton
				class="map-bottom-chart-close"
				variant="tertiary"
				:aria-label="t('phonetrack', 'Hide chart')"
				:title="t('phonetrack', 'Hide chart')"
				@click="$emit('chart-dismissed')">
				<template #icon>
					<CloseIcon :size="20" />
				</template>
			</NcButton>
			<DeviceChart
				:device="chartDevice"
				:filters="chartFilters"
				:xAxis="settings.chart_x_axis ?? 'time'"
				:chartYScale="settings.chart_y_scale ?? 'none'"
				:displayedDatasets="chartDisplayedDatasets"
				:height="bottomChartHeight"
				:compact="true"
				:settings="settings" />
		</div>
		<NcEmptyContent v-if="!webglSupported"
			class="webgl-fallback"
			:name="t('phonetrack', 'WebGL is not available')">
			<template #icon>
				<WebOffIcon />
			</template>
			<template #description>
				<p>{{ t('phonetrack', 'The map needs WebGL to be rendered but it is disabled in your browser or not supported by your hardware.') }}</p>
				<p>{{ t('phonetrack', 'Enable WebGL (hardware acceleration) or allow it for this website to display the map.') }}</p>
			</template>
		</NcEmptyContent>
		<div v-if="map"
			class="map-content">
			<VMarker v-if="positionMarkerEnabled && positionMarkerLngLat"
				:map="map"
				:lngLat="positionMarkerLngLat" />
			<!-- some stuff go away when changing the style -->
			<div v-if="mapLoaded">
				<slot name="default" :map="map" />
			</div>
		</div>
	</div>
</template>

<script>
import * as maplibregl from 'maplibre-gl'
import {
	FullscreenControl,
	GeolocateControl,
	Map,
	NavigationControl,
	ScaleControl,
	setWorkerUrl,
} from 'maplibre-gl'
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?worker&url'
import MaplibreGeocoder from '@maplibre/maplibre-gl-geocoder'
import '@maplibre/maplibre-gl-geocoder/dist/maplibre-gl-geocoder.css'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import WebOffIcon from 'vue-material-design-icons/WebOff.vue'
import CloseIcon from 'vue-material-design-icons/Close.vue'

import { subscribe, unsubscribe } from '@nextcloud/event-bus'
import { generateUrl, imagePath } from '@nextcloud/router'
import debounce from 'debounce'
import { markRaw } from 'vue'

import {
	getExtraTileServers,
	getOpenFreeMapStyles,
	getRasterTileServers,
	getTerrainSource,
	getVectorStyles,
} from '../../tileServers.js'
import { mapImages, mapVectorImages, webglSupported } from '../../mapUtils.js'
import { GlobeControl, ImageControl, MousePositionControl, TerrainControl, TileControl } from '../../mapControls.js'
import { maplibreForwardGeocode } from '../../nominatimGeocoder.js'
import { getNumericSetting } from '../../utils.js'

import VMarker from './VMarker.vue'
import DeviceChart from '../DeviceChart.vue'

import { COLOR_CRITERIAS } from '../../constants.js'

const DEFAULT_MAP_MAX_ZOOM = 22
const BOTTOM_CHART_HEIGHT = 200
const maptilerVectorStyles = ['streets', 'satellite', 'outdoor', 'osm', 'dark']

export default {
	name: 'MaplibreMap',

	components: {
		VMarker,
		DeviceChart,
		NcEmptyContent,
		NcButton,
		WebOffIcon,
		CloseIcon,
	},

	inject: ['isPublicPage'],

	props: {
		settings: {
			type: Object,
			default: () => ({}),
		},

		useTerrain: {
			type: Boolean,
			default: false,
		},

		terrainScale: {
			type: Number,
			default: 1,
		},

		useGlobe: {
			type: Boolean,
			default: false,
		},

		useSky: {
			type: Boolean,
			default: false,
		},

		showMousePositionControl: {
			type: Boolean,
			default: false,
		},

		hoveredDirectoryBounds: {
			type: Object,
			default: null,
		},

		unit: {
			type: String,
			default: 'metric',
		},

		/*
		comparisonGeojsons: {
			type: Array,
			default: () => [],
		},
		*/

		/*
		comparisonCriteria: {
			type: String,
			default: '',
		},
		*/

		withTopLeftButton: {
			type: Boolean,
			default: false,
		},

		cursor: {
			type: String,
			default: null,
		},

		// device whose chart is displayed below the map: the one explicitly
		// requested with the "Display chart below the map" action
		chartDevice: {
			type: Object,
			default: null,
		},

		chartFilters: {
			type: Object,
			default: null,
		},

		// ids of the chart datasets to display, null means all
		chartDisplayedDatasets: {
			type: Array,
			default: null,
		},
	},

	emits: [
		'map-clicked',
		'map-state-change',
		'map-bounds-change',
		'chart-dismissed',
	],

	data() {
		return {
			webglSupported: true,
			bottomChartHeight: BOTTOM_CHART_HEIGHT,
			map: null,
			styles: {},
			mapLoaded: false,
			defaultStyleKey: 'openfreemapLiberty',
			COLOR_CRITERIAS,
			mousePositionControl: null,
			scaleControl: null,
			fullscreenControl: null,
			myUseTerrain: this.useTerrain,
			terrainControl: null,
			myUseGlobe: this.useGlobe,
			globeControl: null,
			maptilerImageControl: null,
			logoUrl: this.isPublicPage
				? 'https://api.maptiler.com/resources/logo.svg'
				: generateUrl('/apps/phonetrack/maptiler/resources/logo.svg'),
		}
	},

	computed: {
		tooltipOpacity() {
			return getNumericSetting(this.settings, 'tooltip_opacity', 0.6)
		},

		showBottomChart() {
			return this.chartDevice !== null
		},
		lineBorderColor() {
			// for testing reactivity in <Tracks*> because layers are actually re-rendered when the map style changes
			// return this.showMousePositionControl
			return ['dark', 'satellite'].includes(this.settings.mapStyle)
				? 'white'
				: 'black'
		},

		hoveredDirectoryLatLngs() {
			if (this.hoveredDirectoryBounds === null) {
				return null
			}
			const b = this.hoveredDirectoryBounds
			return [
				[[b.west, b.north], [b.east, b.north], [b.east, b.south], [b.west, b.south]],
			]
		},
	},

	watch: {
		// keep the map viewport above the bottom chart so centered hovered points stay visible
		showBottomChart(enabled) {
			if (!this.map) {
				return
			}
			this.map.setPadding({ bottom: enabled ? BOTTOM_CHART_HEIGHT : 0 })
		},

		showMousePositionControl(newValue) {
			if (!this.map) {
				return
			}
			if (newValue) {
				this.map.addControl(this.mousePositionControl, 'bottom-left')
			} else {
				this.map.removeControl(this.mousePositionControl)
			}
		},

		unit(newValue) {
			this.scaleControl?.setUnit(newValue)
		},

		useTerrain(newValue) {
			if (!this.map) {
				return
			}
			// ignore if the internal state is already the same as the changing prop
			if (this.myUseTerrain === newValue) {
				return
			}
			this.toggleTerrain()
		},

		terrainScale(newValue) {
			console.debug('phonetrack updating terrain scale', newValue)
			if (this.map && this.myUseTerrain) {
				this.enableTerrain()
			}
		},

		useGlobe(newValue) {
			if (!this.map) {
				return
			}
			// ignore if the internal state is already the same as the changing prop
			if (this.myUseGlobe === newValue) {
				return
			}
			this.toggleGlobe()
		},

		useSky(newValue) {
			if (!this.map) {
				return
			}
			if (newValue) {
				this.setSky()
			} else {
				this.removeSky()
			}
		},
	},

	mounted() {
		if (!webglSupported()) {
			this.webglSupported = false
			return
		}
		this.initMap()
	},

	unmounted() {
		this.map?.remove()
		unsubscribe('get-map-bounds', this.onGetMapBounds)
		unsubscribe('zoom-on-bounds', this.onZoomOnBounds)
	},

	methods: {
		numericSetting(key, defaultValue) {
			return getNumericSetting(this.settings, key, defaultValue)
		},

		onGetMapBounds(e) {
			const bounds = this.map.getBounds()
			e.north = bounds.getNorth()
			e.east = bounds.getEast()
			e.south = bounds.getSouth()
			e.west = bounds.getWest()
		},

		initMap() {
			const apiKey = this.settings.maptiler_api_key
			// the admin key is resolved server-side by the proxy routes when
			// tiles are proxied, the browser only needs to know that it exists
			const isApiKeySet = (apiKey && !apiKey.startsWith('get_your_own'))
				|| this.settings.has_maptiler_api_key === true
			// default vector style, available without any API key
			this.defaultStyleKey = isApiKeySet ? 'streets' : 'openfreemapLiberty'
			// tile servers and styles
			this.styles = {
				// always available, no API key required
				...getOpenFreeMapStyles(!this.isPublicPage && this.settings.proxy_osm),
				// skip the other vector servers if no API key is set
				...(isApiKeySet && getVectorStyles(apiKey, !this.isPublicPage && this.settings.proxy_osm)),
				...getRasterTileServers(apiKey, !this.isPublicPage && this.settings.proxy_osm),
				...getExtraTileServers(this.settings.extra_tile_servers ?? [], apiKey, !this.isPublicPage && this.settings.proxy_osm),
			}
			const restoredStyleKey = Object.keys(this.styles).includes(this.settings.mapStyle)
				? this.settings.mapStyle
				: this.defaultStyleKey
			const restoredStyleObj = this.styles[restoredStyleKey]

			// values that are saved in private page
			// an empty or malformed stored value falls back to the default,
			// maplibre fails to render the map with a NaN zoom/center (refs #128)
			const centerLngLat = [this.numericSetting('centerLng', 0), this.numericSetting('centerLat', 0)]
			const mapOptions = {
				container: 'phonetrack-map',
				style: restoredStyleObj.uri ? restoredStyleObj.uri : restoredStyleObj,
				center: centerLngLat,
				zoom: this.numericSetting('zoom', 1),
				pitch: this.numericSetting('pitch', 0),
				bearing: this.numericSetting('bearing', 0),
				maxPitch: 75,
				maxZoom: restoredStyleObj.maxzoom ? (restoredStyleObj.maxzoom - 0.01) : DEFAULT_MAP_MAX_ZOOM,
				transformRequest: (url, resourceType) => {
					return {
						url,
						referrerPolicy: 'origin-when-cross-origin',
					}
				},
			}
			setWorkerUrl(workerUrl)
			this.map = markRaw(new Map(mapOptions))

			// this is set when loading public pages
			if (this.settings.initialBounds) {
				const nsew = this.settings.initialBounds
				this.map.fitBounds([[nsew.west, nsew.north], [nsew.east, nsew.south]], {
					padding: 50,
					maxZoom: 18,
					animate: false,
				})
			}
			const navigationControl = new NavigationControl({ visualizePitch: true })
			this.scaleControl = new ScaleControl({ unit: this.unit })

			// search
			this.map.addControl(
				new MaplibreGeocoder({ forwardGeocode: maplibreForwardGeocode }, {
					maplibregl,
					placeholder: t('phonetrack', 'Search a location'),
					minLength: 4,
					debounceSearch: 400,
					popup: true,
					showResultsWhileTyping: true,
					flyTo: { pitch: 0 },
				}),
				'top-left',
			)

			const geolocateControl = new GeolocateControl({
				trackUserLocation: true,
				positionOptions: {
					enableHighAccuracy: true,
					timeout: 10000,
				},
			})
			this.map.addControl(navigationControl, 'bottom-right')
			this.map.addControl(this.scaleControl, 'top-left')
			this.map.addControl(geolocateControl, 'top-left')

			// mouse position
			this.mousePositionControl = new MousePositionControl()
			if (this.showMousePositionControl) {
				this.map.addControl(this.mousePositionControl, 'bottom-left')
			}

			// custom tile control
			const tileControl = new TileControl({ styles: this.styles, selectedKey: restoredStyleKey })
			tileControl.on('changeStyle', (key) => {
				this.$emit('map-state-change', { mapStyle: key })
				if (maptilerVectorStyles.includes(key) && !this.map.hasControl(this.maptilerImageControl)) {
					this.map.addControl(this.maptilerImageControl, 'bottom-left')
					// this.maptilerImageControl.moveBefore(this.fullscreenControl._controlContainer)
				} else if (!maptilerVectorStyles.includes(key) && this.map.hasControl(this.maptilerImageControl)) {
					this.map.removeControl(this.maptilerImageControl)
				}
			})
			this.map.addControl(tileControl, 'top-right')

			this.maptilerImageControl = new ImageControl({
				imgUrl: this.logoUrl,
				imgAlt: 'MapTiler logo',
				linkTarget: 'https://www.maptiler.com',
			})
			if (maptilerVectorStyles.includes(restoredStyleKey)) {
				this.map.addControl(this.maptilerImageControl, 'bottom-left')
			}

			this.fullscreenControl = new FullscreenControl()
			this.map.addControl(this.fullscreenControl, 'top-right')

			this.terrainControl = new TerrainControl()
			this.terrainControl.on('toggleTerrain', this.toggleTerrain)
			this.map.addControl(this.terrainControl, 'top-right')

			this.globeControl = new GlobeControl()
			this.globeControl.on('toggleGlobe', this.toggleGlobe)
			this.map.addControl(this.globeControl, 'top-right')

			// when the map style changes
			this.map.on('style.load', () => {
				console.debug('style.load', this.settings.mapStyle)
				// max zoom
				const styleKey = Object.keys(this.styles).includes(this.settings.mapStyle) ? this.settings.mapStyle : this.defaultStyleKey
				const mapStyleObj = this.styles[styleKey]
				const maxZoom = mapStyleObj.maxzoom ? (mapStyleObj.maxzoom - 0.01) : DEFAULT_MAP_MAX_ZOOM
				console.debug('apply max ZOOM', maxZoom, mapStyleObj)
				this.map.setMaxZoom(maxZoom)

				if (this.myUseGlobe) {
					this.map.setProjection({
						type: 'globe',
					})
				}
				if (this.useSky) {
					this.setSky()
				}
				this.reRenderLayersAndTerrain()
			})

			this.handleMapEvents()

			this.map.once('load', () => {
				this.loadImages()

				this.terrainControl.updateTerrainIcon(this.myUseTerrain)
				this.globeControl.updateGlobeIcon(this.myUseGlobe)

				const bounds = this.map.getBounds()
				this.$emit('map-bounds-change', {
					north: bounds.getNorth(),
					east: bounds.getEast(),
					south: bounds.getSouth(),
					west: bounds.getWest(),
				})
			})

			subscribe('get-map-bounds', this.onGetMapBounds)
			subscribe('zoom-on-bounds', this.onZoomOnBounds)
		},

		loadImages() {
			// this is needed when switching between vector and raster tile servers, the image is sometimes not removed
			for (const imgKey in mapImages) {
				if (this.map.hasImage(imgKey)) {
					this.map.removeImage(imgKey)
				}
			}
			for (const imgKey in mapVectorImages) {
				if (this.map.hasImage(imgKey)) {
					this.map.removeImage(imgKey)
				}
			}
			const loadImagePromises = Object.keys(mapImages).map((k) => {
				return this.loadImage(k)
			})
			loadImagePromises.push(...Object.keys(mapVectorImages).map((k) => {
				return this.loadVectorImage(k)
			}))
			return Promise.allSettled(loadImagePromises)
				.then((promises) => {
					// tracks are waiting for that to load
					this.mapLoaded = true
					promises.forEach(p => {
						if (p.status === 'rejected') {
							console.error(p.reason?.message)
						}
					})
				})
		},

		loadImage(imgKey) {
			return this.map.loadImage(imagePath('phonetrack', mapImages[imgKey]))
				.then(response => {
					this.map.addImage(imgKey, response.data)
				})
		},

		loadVectorImage(imgKey) {
			return new Promise((resolve, reject) => {
				const svgIcon = new Image(41, 41)
				svgIcon.onload = () => {
					this.map.addImage(imgKey, svgIcon)
					resolve()
				}
				svgIcon.onerror = () => {
					reject(new Error('Failed to load ' + imgKey))
				}
				svgIcon.src = imagePath('phonetrack', mapVectorImages[imgKey])
			})
		},

		reRenderLayersAndTerrain() {
			this.mapLoaded = false

			this.loadImages()
			if (this.myUseTerrain) {
				this.enableTerrain()
			}
		},

		onMapClick(e) {
			console.debug('MAP::onMapClick', e)
			this.$emit('map-clicked', e.lngLat)
		},

		removeSky() {
			this.map.setSky(undefined)
		},

		setSky() {
			// https://maplibre.org/maplibre-gl-js/docs/examples/sky-with-fog-and-terrain/
			// https://maplibre.org/maplibre-style-spec/sky/
			this.map.setSky({
				'sky-color': '#199EF3',
				'sky-horizon-blend': 0.7,
				'horizon-color': '#ffffff',
				'horizon-fog-blend': 0.7,
				'fog-color': '#aaaaff',
				'fog-ground-blend': 0.7,
				'atmosphere-blend': 0,
				/*
				'atmosphere-blend': [
					'interpolate',
					['linear'],
					['zoom'],
					0,
					1,
					10,
					1,
					12,
					0,
				],
				*/
			})
		},

		toggleGlobe() {
			this.myUseGlobe = !this.myUseGlobe
			this.$emit('map-state-change', { use_globe: this.myUseGlobe ? '1' : '0' })
			this.map.setProjection({
				type: this.myUseGlobe ? 'globe' : 'mercator',
			})
			this.globeControl.updateGlobeIcon(this.myUseGlobe)
		},

		toggleTerrain() {
			this.myUseTerrain = !this.myUseTerrain
			this.$emit('map-state-change', { use_terrain: this.myUseTerrain })
			if (this.myUseTerrain) {
				this.enableTerrain()
			} else {
				this.disableTerrain()
			}
			this.terrainControl.updateTerrainIcon(this.myUseTerrain)
		},

		enableTerrain() {
			this.addTerrainSource()
			this.map.setTerrain({
				source: 'terrain',
				exaggeration: this.terrainScale,
			})
		},

		disableTerrain() {
			this.map.setTerrain()
		},

		addTerrainSource() {
			// only add terrain source if needed
			if (this.map.getSource('terrain')) {
				return
			}
			this.map.addSource('terrain', getTerrainSource(this.settings, this.map))
		},

		handleMapEvents() {
			this.map.on('moveend', this.debouncedSaveMapState)
			this.map.on('click', this.onMapClick)
		},

		debouncedSaveMapState: debounce(function() {
			this.saveMapState()
		}, 1000),

		saveMapState() {
			const { lng, lat } = this.map.getCenter()
			this.$emit('map-state-change', {
				centerLng: lng,
				centerLat: lat,
				zoom: this.map.getZoom(),
				pitch: this.map.getPitch(),
				bearing: this.map.getBearing(),
			})
			const bounds = this.map.getBounds()
			this.$emit('map-bounds-change', {
				north: bounds.getNorth(),
				east: bounds.getEast(),
				south: bounds.getSouth(),
				west: bounds.getWest(),
			})
		},

		onZoomOnBounds({ nsew, animate = true }) {
			if (this.map) {
				this.map.fitBounds([[nsew.west, nsew.north], [nsew.east, nsew.south]], {
					padding: 50,
					maxZoom: 18,
					animate,
				})
			}
		},
	},
}
</script>

<style lang="scss">
@import 'maplibre-gl/dist/maplibre-gl.css';

.maplibregl-canvas {
	cursor: v-bind(cursor);
}

// when the bottom chart is displayed, move the map controls above it
.map-wrapper.withBottomChart {
	.maplibregl-ctrl-bottom-right,
	.maplibregl-ctrl-bottom-left {
		bottom: var(--bottom-chart-height, 200px);
	}
}
</style>

<style scoped lang="scss">
.map-wrapper {
	position: relative;
	width: 100%;
	height: 100%;
	//height: calc(100vh - 77px); /* calculate height of the screen minus the heading */

	#phonetrack-map {
		width: 100%;
		height: 100%;
	}

	.webgl-fallback {
		position: absolute;
		top: 0;
		left: 0;
		width: 100%;
		height: 100%;
	}

	.map-bottom-chart {
		position: absolute;
		bottom: 0;
		left: 0;
		right: 0;
		z-index: 5;
		height: var(--bottom-chart-height, 200px);
		// slightly translucent so the map shows through a bit
		background-color: rgba(var(--color-main-background-rgb), 0.8);
		box-shadow: 0 -2px 6px rgba(0, 0, 0, 0.2);

		.map-bottom-chart-close {
			position: absolute;
			bottom: 2px;
			right: 2px;
			z-index: 6;
			background-color: rgba(var(--color-main-background-rgb), 0.7);
		}
	}
}
</style>
