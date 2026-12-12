<!--
  - SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script>
import WatchLineBorderColor from '../../mixins/WatchLineBorderColor.js'
import PointInfoPopup from '../../mixins/PointInfoPopup.js'
import BringTrackToTop from '../../mixins/BringTrackToTop.js'
import LineDirectionArrows from '../../mixins/LineDirectionArrows.js'

import { getCutPointSegments, getFilteredPoints, getGhostPointFeatures } from '../../utils.js'
import { setPaintPropertyAndRepaint } from '../../mapUtils.js'

export default {
	name: 'DeviceSingleColor',

	components: {
	},

	mixins: [
		WatchLineBorderColor,
		PointInfoPopup,
		BringTrackToTop,
		LineDirectionArrows,
	],

	props: {
		device: {
			type: Object,
			required: true,
		},

		layerId: {
			type: String,
			required: true,
		},

		map: {
			type: Object,
			required: true,
		},

		filters: {
			type: [Object, null],
			default: null,
		},

		lineWidth: {
			type: Number,
			default: 5,
		},

		color: {
			type: String,
			default: '#0693e3',
		},

		borderColor: {
			type: String,
			default: 'black',
		},

		border: {
			type: Boolean,
			default: true,
		},

		arrows: {
			type: Boolean,
			default: true,
		},

		arrowsSpacing: {
			type: Number,
			default: 10,
		},

		arrowsScaleFactor: {
			type: Number,
			default: 1,
		},

		opacity: {
			type: Number,
			default: 1,
		},

		distanceUnit: {
			type: String,
			default: 'metric',
		},

		cutDistance: {
			type: Number,
			default: null,
		},

		cutTime: {
			type: Number,
			default: null,
		},

		draggablePoints: {
			type: Boolean,
			default: true,
		},
	},

	data() {
		return {
			ready: false,
		}
	},

	computed: {
		borderLayerId() {
			return this.layerId + '-border'
		},

		onTop() {
			return this.device.onTop
		},

		lineSegments() {
			return getCutPointSegments(this.filteredPoints, this.cutDistance, this.cutTime)
		},

		deviceGeojsonData() {
			return {
				type: 'FeatureCollection',
				features: [
					...this.lineSegments.map(segment => ({
						type: 'Feature',
						geometry: {
							coordinates: segment.map(p => [p.lon, p.lat]),
							type: 'LineString',
						},
					})),
					...getGhostPointFeatures(this.filteredPoints, this.cutDistance, this.cutTime),
				],
			}
		},

		filteredPoints() {
			if (this.filters === null) {
				return this.device.points
			}
			return getFilteredPoints(this.device.points, this.filters)
		},
	},

	watch: {
		color(newVal) {
			if (this.map.getLayer(this.layerId)) {
				setPaintPropertyAndRepaint(this.map, this.layerId, 'line-color', newVal)
			}
		},

		onTop(newVal) {
			if (newVal) {
				this.bringToTop()
			}
		},

		deviceGeojsonData() {
			console.debug('[phonetrack] deviceGeojsonData has changed')
			this.map.getSource(this.layerId)?.setData(this.deviceGeojsonData)
		},

		border(newVal) {
			if (newVal) {
				this.drawBorder()
				// fix border being drawn on top of the line
				this.bringToTop()
			} else {
				this.removeBorder()
			}
		},

		opacity() {
			if (this.map.getLayer(this.layerId)) {
				setPaintPropertyAndRepaint(this.map, this.layerId, 'line-opacity', this.opacity)
			}
			if (this.map.getLayer(this.borderLayerId)) {
				setPaintPropertyAndRepaint(this.map, this.borderLayerId, 'line-opacity', this.opacity)
			}
		},

		lineWidth() {
			this.setNormalLineWidth()
		},

		'device.lineEnabled': function(newValue) {
			if (newValue) {
				this.drawLines()
				if (this.arrows) {
					// cannot be done in the mixin as it will happen before so arrows will be behind the line
					this.bringArrowsToTop()
				}
			} else {
				this.removeLines()
			}
		},
	},

	mounted() {
		console.debug('[phonetrack] device mounted!!!!!', String(this.device.id), this.device)
		this.init()
	},

	unmounted() {
		console.debug('[phonetrack] destroy device', String(this.device.id))
		this.remove()
	},

	methods: {
		bringToTop() {
			console.debug('[phonetrack] bring device to top', String(this.device.id))
			if (this.map.getLayer(this.borderLayerId)) {
				this.map.moveLayer(this.borderLayerId)
			}
			if (this.map.getLayer(this.layerId)) {
				this.map.moveLayer(this.layerId)
			}
			if (this.arrows) {
				// cannot be done in the mixin as it will happen before so arrows will be behind the line
				this.bringArrowsToTop()
			}
		},

		setNormalLineWidth() {
			if (this.map.getLayer(this.layerId)) {
				setPaintPropertyAndRepaint(this.map, this.layerId, 'line-width', this.lineWidth)
			}
			if (this.map.getLayer(this.borderLayerId)) {
				setPaintPropertyAndRepaint(this.map, this.borderLayerId, 'line-width', this.lineWidth * 0.3)
				setPaintPropertyAndRepaint(this.map, this.borderLayerId, 'line-gap-width', this.lineWidth)
			}
			this.setGhostRadius()
		},

		remove() {
			this.removeLines()
			if (this.map.getSource(this.layerId)) {
				this.map.removeSource(this.layerId)
			}
		},

		removeLines() {
			this.removeGhostPoints()
			this.removeBorder()
			this.removeLine()
		},

		removeLine() {
			if (this.map.getLayer(this.layerId)) {
				this.map.removeLayer(this.layerId)
			}
		},

		removeGhostPoints() {
			if (this.map.getLayer(this.ghostPointsLayerId)) {
				this.map.removeLayer(this.ghostPointsLayerId)
			}
		},

		removeBorder() {
			if (this.map.getLayer(this.borderLayerId)) {
				this.map.removeLayer(this.borderLayerId)
			}
		},

		drawGhostPoints() {
			this.map.addLayer({
				type: 'circle',
				source: this.layerId,
				id: this.ghostPointsLayerId,
				filter: ['==', '$type', 'Point'],
				paint: {
					'circle-opacity': 0,
					'circle-radius': this.getGhostRadius(),
				},
			})
		},

		drawBorder() {
			this.map.addLayer({
				type: 'line',
				source: this.layerId,
				id: this.borderLayerId,
				paint: {
					'line-color': this.borderColor,
					'line-width': this.lineWidth * 0.3,
					'line-opacity': this.opacity,
					'line-gap-width': this.lineWidth,
				},
				layout: {
					'line-cap': 'round',
					'line-join': 'round',
				},
				filter: ['!=', '$type', 'Point'],
			})
		},

		drawMainLine() {
			this.map.addLayer({
				type: 'line',
				source: this.layerId,
				id: this.layerId,
				paint: {
					// 'line-color': ['get', 'color'],
					'line-color': this.color,
					'line-width': this.lineWidth,
					'line-opacity': this.opacity,
				},
				layout: {
					'line-cap': 'round',
					'line-join': 'round',
				},
				filter: ['!=', '$type', 'Point'],
			})
		},

		drawLines() {
			this.drawGhostPoints()
			if (this.border) {
				this.drawBorder()
			}
			this.drawMainLine()
		},

		init() {
			this.map.addSource(this.layerId, {
				type: 'geojson',
				lineMetrics: true,
				data: this.deviceGeojsonData,
			})
			if (this.device.lineEnabled) {
				this.drawLines()
			}

			this.ready = true
		},
	},

	render(h) {
		return null
	},
}
</script>
