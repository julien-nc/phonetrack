<!--
  - SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script>
import { Marker, Popup } from 'maplibre-gl'
import { subscribe, unsubscribe } from '@nextcloud/event-bus'

import { escapeHtml, getPointDataHtml, metersToDistance } from '../../utils.js'

export default {
	name: 'ChartPopups',

	components: {
	},

	props: {
		map: {
			type: Object,
			required: true,
		},

		settings: {
			type: Object,
			required: true,
		},
	},

	data() {
		return {
			persistentPopups: [],
			nonPersistentPopup: null,
			nonPersistentMarker: null,
		}
	},

	computed: {
	},

	watch: {
	},

	mounted() {
		subscribe('chart-point-hover', this.onChartPointHover)
		subscribe('chart-mouseout', this.clearChartPopups)
		subscribe('nav-toggled', this.onNavToggled)
	},

	unmounted() {
		unsubscribe('chart-point-hover', this.onChartPointHover)
		unsubscribe('chart-mouseout', this.clearChartPopups)
		unsubscribe('nav-toggled', this.onNavToggled)
	},

	methods: {
		onChartPointHover({ point, persist }) {
			// center on hovered point
			if (this.settings.follow_chart_hover === '1') {
				// TODO prevent saving map state when doing this
				this.map.setCenter([point.lon, point.lat])
				// flyTo movement is still ongoing when showing non-persistent popups so they disapear...
				// this.map.flyTo({ center: [lng, lat] })
			}

			// if this is a hover (and not a click) and we don't wanna show popups: show a marker
			if (!persist && this.settings.chart_hover_show_detailed_popup !== '1') {
				this.addMarker(point)
			} else {
				this.addPopup(point, persist)
			}
		},

		addPopup(point, persist) {
			if (this.nonPersistentPopup) {
				this.nonPersistentPopup.remove()
			}
			const traveledDistance = point.extraData.traveledDistance
			const containerClass = persist ? 'class="with-button"' : ''
			const dataHtml = (point.timestamp === null && point.altitude === null)
				? t('phonetrack', 'No data')
				: getPointDataHtml(point, this.settings.distance_unit)
					+ (traveledDistance
						? ('<strong>' + t('phonetrack', 'Traveled distance') + '</strong>: ' + metersToDistance(traveledDistance, this.distanceUnit) + '<br>')
						: '')
			const html = '<div ' + containerClass + ' style="border-color: ' + escapeHtml(point.extraData.color ?? '') + ';">'
				+ dataHtml
				+ '</div>'
			const popup = new Popup({
				className: persist ? 'transparent less-transparent' : 'transparent',
				anchor: persist ? 'bottom' : 'right',
				closeButton: persist,
				closeOnClick: !persist,
				closeOnMove: !persist,
			})
				.setLngLat([point.lon, point.lat])
				.setHTML(html)
				.addTo(this.map)
			if (persist) {
				this.persistentPopups.push(popup)
			} else {
				this.nonPersistentPopup = popup
			}
		},

		clearChartPopups({ keepPersistent }) {
			if (this.nonPersistentMarker) {
				this.nonPersistentMarker.remove()
			}
			if (this.nonPersistentPopup) {
				this.nonPersistentPopup.remove()
			}
			if (!keepPersistent) {
				this.persistentPopups.forEach(p => {
					p.remove()
				})
				this.persistentPopups = []
			}
		},

		addMarker(point) {
			if (this.nonPersistentMarker) {
				this.nonPersistentMarker.remove()
			}
			this.nonPersistentMarker = new Marker()
				.setLngLat([point.lon, point.lat])
				.addTo(this.map)
		},

		onNavToggled() {
			this.clearChartPopups({ keepPersistent: false })
		},
	},

	render(h) {
		return null
	},
}
</script>
