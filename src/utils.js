/*!
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { DEVICE_SORT_ORDER } from './constants.js'

import moment from '@nextcloud/moment'

import Battery50Icon from 'vue-material-design-icons/Battery50.vue'
import CircleDoubleIcon from 'vue-material-design-icons/CircleDouble.vue'
import CompassOutlineIcon from 'vue-material-design-icons/CompassOutline.vue'
import ElevationRiseIcon from 'vue-material-design-icons/ElevationRise.vue'
import SpeedometerIcon from 'vue-material-design-icons/Speedometer.vue'

export const METERSTOMILES = 0.0006213711
export const METERSTOFOOT = 3.28084
export const METERSTONAUTICALMILES = 0.000539957

/**
 * Get a numeric setting value.
 * Settings are stored as raw strings, the value can be missing, empty or
 * otherwise not numeric. In that case the default value is used so that
 * consumers never receive NaN (refs #128).
 *
 * @param {object|null} settings the app settings
 * @param {string} key the setting key
 * @param {number} defaultValue the value to use when the setting is not numeric
 * @return {number} the setting value
 */
export function getNumericSetting(settings, key, defaultValue) {
	const value = parseFloat(settings?.[key])
	return isNaN(value) ? defaultValue : value
}

export const floatFields = [
	{
		key: 'altitude',
		label: t('phonetrack', 'Altitude'),
		labelUnit: (unit) => getAltitudeUnitLabel(unit),
		iconComponent: ElevationRiseIcon,
		min: -200,
		step: 0.01,
		max: 9000,
		formatter: (value, unit) => metersToElevationNoUnit(value, unit),
		parser: (value, unit) => elevationToMeters(value, unit),
	},
	{
		key: 'accuracy',
		label: t('phonetrack', 'Precision'),
		labelUnit: (unit) => getAltitudeUnitLabel(unit),
		iconComponent: CircleDoubleIcon,
		min: 0,
		step: 0.01,
		max: undefined,
		formatter: (value, unit) => metersToElevationNoUnit(value, unit),
		parser: (value, unit) => elevationToMeters(value, unit),
	},
	{
		// TODO show point coordinates in 2 formats like in old UI
		key: 'speed',
		label: t('phonetrack', 'Speed'),
		labelUnit: (unit) => getSpeedUnitLabel(unit),
		iconComponent: SpeedometerIcon,
		min: 0,
		step: 0.01,
		max: 1000,
		formatter: (value, unit) => kmphToSpeedNoUnit(value * 3.6, unit),
		parser: (value, unit) => speedToMps(value, unit),
	},
	{
		key: 'bearing',
		label: t('phonetrack', 'Bearing') + ' (°)',
		iconComponent: CompassOutlineIcon,
		min: 0,
		step: 0.01,
		max: 360,
	},
	{
		key: 'batterylevel',
		label: t('phonetrack', 'Battery level') + ' (%)',
		iconComponent: Battery50Icon,
		min: 0,
		step: 0.01,
		max: 100,
	},
]

export function basename(str) {
	let base = String(str).substring(str.lastIndexOf('/') + 1)
	if (base.lastIndexOf('.') !== -1) {
		base = base.substring(0, base.lastIndexOf('.'))
	}
	return base
}

export function hexToRgb(hex) {
	const result = /^#?([a-f\d]{2})([a-f\d]{2})([a-f\d]{2})$/i.exec(hex)
	return result
		? {
				r: parseInt(result[1], 16),
				g: parseInt(result[2], 16),
				b: parseInt(result[3], 16),
			}
		: null
}

function rgbToHex(r, g, b) {
	return '#' + componentToHex(parseInt(r)) + componentToHex(parseInt(g)) + componentToHex(parseInt(b))
}

function componentToHex(c) {
	const hex = c.toString(16)
	return hex.length === 1 ? '0' + hex : hex
}

export function hexToDarkerHex(hex, lowerTo = 100) {
	const rgb = hexToRgb(hex)
	while (getColorBrightness(rgb) > lowerTo) {
		if (rgb.r > 0) {
			rgb.r--
		}
		if (rgb.g > 0) {
			rgb.g--
		}
		if (rgb.b > 0) {
			rgb.b--
		}
	}
	return rgbToHex(rgb.r, rgb.g, rgb.b)
}

export function getColorBrightness(rgb) {
	return 0.2126 * rgb.r + 0.7152 * rgb.g + 0.0722 * rgb.b
}

export function isColorDark(hex) {
	const rgbc = hexToRgb(hex)
	return (rgbc.r + rgbc.g + rgbc.b < 3 * 100)
}

export function getComplementaryColor(hex) {
	const rgb = hexToRgb(hex)
	return rgbToHex(255 - rgb.r, 255 - rgb.g, 255 - rgb.b)
}

export function brify(str, linesize) {
	let res = ''
	const words = str.split(' ')
	let cpt = 0
	let toAdd = ''
	for (let i = 0; i < words.length; i++) {
		if ((cpt + words[i].length) < linesize) {
			toAdd += words[i] + ' '
			cpt += words[i].length + 1
		} else {
			res += toAdd + '<br/>'
			toAdd = words[i] + ' '
			cpt = words[i].length + 1
		}
	}
	res += toAdd
	return res
}

export function metersToDistanceNoAdaptNoUnit(m, unit) {
	const n = parseFloat(m)
	if (unit === 'metric') {
		return (n / 1000).toFixed(2)
	} else if (unit === 'english' || unit === 'imperial') {
		return (n * METERSTOMILES).toFixed(2)
	} else if (unit === 'nautical') {
		return (n * METERSTONAUTICALMILES).toFixed(2)
	}
}

export function metersToDistance(m, unit = 'metric') {
	const n = parseFloat(m)
	if (unit === 'metric') {
		if (n > 1000) {
			return (n / 1000).toFixed(2) + ' km'
		} else {
			return n.toFixed(2) + ' m'
		}
	} else if (unit === 'english' || unit === 'imperial') {
		const mi = n * METERSTOMILES
		if (mi < 1) {
			return (n * METERSTOFOOT).toFixed(2) + ' ft'
		} else {
			return mi.toFixed(2) + ' mi'
		}
	} else if (unit === 'nautical') {
		const nmi = n * METERSTONAUTICALMILES
		return nmi.toFixed(2) + ' nmi'
	}
}

export function metersToElevation(m, unit = 'metric') {
	if (m === null) {
		return t('phonetrack', 'No elevation data')
	}
	const n = parseFloat(m)
	if (unit === 'metric' || unit === 'nautical') {
		return n.toFixed(2) + ' m'
	} else {
		return (n * METERSTOFOOT).toFixed(2) + ' ft'
	}
}

export function elevationToMeters(ele, unit = 'metric') {
	if (unit === 'metric' || unit === 'nautical') {
		return ele
	} else {
		return ele / METERSTOFOOT
	}
}

export function metersToElevationNoUnit(m, unit) {
	const n = parseFloat(m)
	if (unit === 'metric' || unit === 'nautical') {
		return n.toFixed(2)
	} else {
		return (n * METERSTOFOOT).toFixed(2)
	}
}

export function metersToElevationRaw(m, unit) {
	const n = parseFloat(m)
	if (unit === 'metric' || unit === 'nautical') {
		return n
	} else {
		return (n * METERSTOFOOT)
	}
}

export function getAltitudeUnitLabel(unit) {
	return ['metric', 'nautical'].includes(unit)
		? 'm'
		: 'ft'
}

export function getSpeedUnitLabel(unit) {
	if (unit === 'english' || unit === 'imperial') {
		return 'mi/h'
	} else if (unit === 'nautical') {
		return 'kt'
	}
	return 'km/h'
}

export function getDistanceUnitLabel(unit) {
	if (unit === 'english' || unit === 'imperial') {
		return 'mi'
	} else if (unit === 'nautical') {
		return 'nmi'
	}
	return 'km'
}

export function distanceToMeters(distance, unit = 'metric') {
	const n = parseFloat(distance)
	if (unit === 'english' || unit === 'imperial') {
		return n / METERSTOMILES
	} else if (unit === 'nautical') {
		return n / METERSTONAUTICALMILES
	}
	return n * 1000
}

export function mpsToSpeed(mps, unit = 'metric') {
	if (mps === null) {
		return t('phonetrack', 'No speed data')
	}
	const nmps = parseFloat(mps)
	if (unit === 'metric') {
		return (nmps * 3.6).toFixed(2) + ' km/h'
	} else if (unit === 'english' || unit === 'imperial') {
		return (nmps * 3.6 * 1000 * METERSTOMILES).toFixed(2) + ' mi/h'
	} else if (unit === 'nautical') {
		return (nmps * 3.6 * 1000 * METERSTONAUTICALMILES).toFixed(2) + ' kt'
	}
}

export function kmphToSpeed(kmph, unit = 'metric') {
	if (kmph === null) {
		return t('phonetrack', 'No speed data')
	}
	const nkmph = parseFloat(kmph)
	if (unit === 'metric') {
		return nkmph.toFixed(2) + ' km/h'
	} else if (unit === 'english' || unit === 'imperial') {
		return (nkmph * 1000 * METERSTOMILES).toFixed(2) + ' mi/h'
	} else if (unit === 'nautical') {
		return (nkmph * 1000 * METERSTONAUTICALMILES).toFixed(2) + ' kt'
	}
}

export function speedToMps(speed, unit = 'metric') {
	if (unit === 'metric') {
		// we get kmph -> m/s
		return speed / 3.6
	} else if (unit === 'english' || unit === 'imperial') {
		// we get mi/h -> m/s
		return speed / METERSTOMILES
	} else if (unit === 'nautical') {
		// we get kt -> m/s
		return speed / METERSTONAUTICALMILES
	}
}

export function kmphToSpeedNoUnit(kmph, unit) {
	const nkmph = parseFloat(kmph)
	if (unit === 'metric') {
		return nkmph.toFixed(2)
	} else if (unit === 'english' || unit === 'imperial') {
		return (nkmph * 1000 * METERSTOMILES).toFixed(2)
	} else if (unit === 'nautical') {
		return (nkmph * 1000 * METERSTONAUTICALMILES).toFixed(2)
	}
}

export function kmphToSpeedRaw(kmph, unit) {
	const nkmph = parseFloat(kmph)
	if (unit === 'metric') {
		return nkmph
	} else if (unit === 'english' || unit === 'imperial') {
		return (nkmph * 1000 * METERSTOMILES)
	} else if (unit === 'nautical') {
		return (nkmph * 1000 * METERSTONAUTICALMILES)
	}
}

export function minPerKmToPace(minPerKm, unit = 'metric') {
	const nMinPerKm = parseFloat(minPerKm)
	if (unit === 'metric') {
		return nMinPerKm.toFixed(2) + ' min/km'
	} else if (unit === 'english' || unit === 'imperial') {
		return (nMinPerKm / 1000 / METERSTOMILES).toFixed(2) + ' min/mi'
	} else if (unit === 'nautical') {
		return (nMinPerKm / 1000 / METERSTONAUTICALMILES).toFixed(2) + ' min/nmi'
	}
}

Number.prototype.pad = function(size) {
	let s = String(this)
	while (s.length < (size || 2)) {
		s = '0' + s
	}
	return s
}

export function formatDuration(seconds) {
	if (seconds === 0 || seconds === null) {
		return 0
	}
	return parseInt(seconds / 3600).pad(2) + ':' + parseInt((seconds % 3600) / 60).pad(2) + ':' + (seconds % 60).pad(2)
}

export function escapeHtml(text) {
	const map = {
		'&': '&amp;',
		'<': '&lt;',
		'>': '&gt;',
		'"': '&quot;',
		"'": '&#039;',
	}
	return text.replace(/[&<>"']/g, function(m) {
		return map[m]
	})
}

export function Timer(callback, mydelay) {
	let timerId
	let start
	let remaining = mydelay

	this.pause = function() {
		window.clearTimeout(timerId)
		remaining -= new Date() - start
	}

	this.resume = function() {
		start = new Date()
		window.clearTimeout(timerId)
		timerId = window.setTimeout(callback, remaining)
	}

	this.resume()
}

let mytimer = 0
export function delay(callback, ms) {
	return function() {
		const context = this
		const args = arguments
		clearTimeout(mytimer)
		mytimer = setTimeout(function() {
			callback.apply(context, args)
		}, ms || 0)
	}
}

const timers = {}
export function keyDelay(key, callback, ms) {
	return function() {
		const context = this
		const args = arguments
		clearTimeout(timers[key])
		timers[key] = setTimeout(function() {
			callback.apply(context, args)
		}, ms || 0)
	}
}

export function strcmp(a, b) {
	const la = a.toLowerCase()
	const lb = b.toLowerCase()
	return la > lb
		? 1
		: la < lb
			? -1
			: 0
}

export function randomString(length = 8) {
	const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-.,_'
	let str = ''
	for (let i = 0; i < length; i++) {
		str += chars.charAt(Math.floor(Math.random() * chars.length))
	}
	return str
}

export function getPointExtensions(geojson) {
	const nbPointsPerExtension = {
		trackpoint: {},
		unsupported: {},
	}

	geojson.features.forEach((feature) => {
		if (feature.geometry.type === 'LineString') {
			feature.geometry.coordinates.forEach(c => {
				if (c[4]) {
					if (c[4].trackpoint) {
						Object.keys(c[4].trackpoint).forEach(extKey => {
							if (c[4].trackpoint[extKey] !== null) {
								nbPointsPerExtension.trackpoint[extKey] = (nbPointsPerExtension.trackpoint[extKey] ?? 0) + 1
							}
						})
					}
					if (c[4].unsupported) {
						Object.keys(c[4].unsupported).forEach(extKey => {
							if (c[4].unsupported[extKey] !== null) {
								nbPointsPerExtension.unsupported[extKey] = (nbPointsPerExtension.unsupported[extKey] ?? 0) + 1
							}
						})
					}
				}
			})
		} else if (feature.geometry.type === 'MultiLineString') {
			feature.geometry.coordinates.forEach((coords) => {
				coords.forEach(c => {
					if (c[4]) {
						if (c[4].trackpoint) {
							Object.keys(c[4].trackpoint).forEach(extKey => {
								if (c[4].trackpoint[extKey] !== null) {
									nbPointsPerExtension.trackpoint[extKey] = (nbPointsPerExtension.trackpoint[extKey] ?? 0) + 1
								}
							})
						}
						if (c[4].unsupported) {
							Object.keys(c[4].unsupported).forEach(extKey => {
								if (c[4].unsupported[extKey] !== null) {
									nbPointsPerExtension.unsupported[extKey] = (nbPointsPerExtension.unsupported[extKey] ?? 0) + 1
								}
							})
						}
					}
				})
			})
		}
	})

	return {
		trackpoint: Object.keys(nbPointsPerExtension.trackpoint),
		unsupported: Object.keys(nbPointsPerExtension.unsupported),
	}
}

export function formatExtensionKey(key) {
	return key === 'speed'
		? t('phonetrack', 'GPS speed')
		: key === 'heart_rate'
			? t('phonetrack', 'Heart rate')
			: key === 'temperature'
				? t('phonetrack', 'Temperature')
				: key === 'distance'
					? t('phonetrack', 'Traveled distance (device)')
					: key
}

export function formatExtensionValue(key, value, unit = 'metric') {
	return key === 'speed'
		? kmphToSpeed(parseFloat(value), unit)
		: key === 'heart_rate'
			? value + ' ' + t('phonetrack', 'bpm')
			: key === 'temperature'
				? value + '°'
				: key === 'distance'
					? metersToDistance(parseFloat(value) * 1000, unit)
					: value
}

export function sortDevices(devices, sortOrder, sortAscending = true) {
	if (sortOrder === DEVICE_SORT_ORDER.name.value) {
		const sortFunction = sortAscending
			? (da, db) => {
					return strcmp(da.name, db.name)
				}
			: (da, db) => {
					return strcmp(db.name, da.name)
				}
		return devices.sort(sortFunction)
	}
	if (sortOrder === DEVICE_SORT_ORDER.date.value) {
		const sortFunction = sortAscending
			? (da, db) => {
					const tsA = da.points?.length > 0
						? da.points[da.points.length - 1].timestamp
						: 0
					const tsB = db.points?.length > 0
						? db.points[db.points.length - 1].timestamp
						: 0
					return tsA > tsB
						? 1
						: tsA < tsB
							? -1
							: 0
				}
			: (da, db) => {
					const tsA = da.points?.length > 0
						? da.points[da.points.length - 1].timestamp
						: 0
					const tsB = db.points?.length > 0
						? db.points[db.points.length - 1].timestamp
						: 0
					return tsA < tsB
						? 1
						: tsA > tsB
							? -1
							: 0
				}
		return devices.sort(sortFunction)
	}
	return devices
}

/**
 * Build the fixed point filters of the current settings.
 * The last day/hour/min settings are not part of these, they are handled separately
 * as they define a rolling min timestamp.
 *
 * @param {object} settings the app settings
 * @return {object} the point filters
 */
function getFixedFiltersFromSettings(settings) {
	return {
		timestampmin: settings.timestampmin,
		timestampmax: settings.timestampmax,
		altitudemin: settings.altitudemin,
		altitudemax: settings.altitudemax,
		accuracymin: settings.accuracymin,
		accuracymax: settings.accuracymax,
		speedmin: settings.speedmin,
		speedmax: settings.speedmax,
		bearingmin: settings.bearingmin,
		bearingmax: settings.bearingmax,
		batterylevelmin: settings.batterylevelmin,
		batterylevelmax: settings.batterylevelmax,
		satellitesmin: settings.satellitesmin,
		satellitesmax: settings.satellitesmax,
	}
}

/**
 * Build the point filters of the current settings.
 * The last day/hour/min settings define a rolling min timestamp,
 * computed from the given "now" unix timestamp.
 *
 * @param {object} settings the app settings
 * @param {number|null} nowTs the current unix timestamp
 * @return {object|null} the point filters or null if filters are not applied
 */
export function getFiltersFromSettings(settings, nowTs) {
	if (settings.applyfilters !== 'true') {
		return null
	}
	const filters = getFixedFiltersFromSettings(settings)
	const lastdays = parseInt(settings.lastdays)
	const lasthours = parseInt(settings.lasthours)
	const lastmins = parseInt(settings.lastmins)
	if (!isNaN(lastdays) || !isNaN(lasthours) || !isNaN(lastmins)) {
		const rollingTsmin = moment.unix(nowTs)
			.subtract(isNaN(lastdays) ? 0 : lastdays, 'days')
			.subtract(isNaN(lasthours) ? 0 : lasthours, 'hours')
			.subtract(isNaN(lastmins) ? 0 : lastmins, 'minutes')
			.unix()
		if (!filters.timestampmin || rollingTsmin > parseInt(filters.timestampmin)) {
			filters.timestampmin = rollingTsmin
		}
	}
	return filters
}

/**
 * Build the point filters to store in a public share, mirroring the server getUserFilter():
 * the last day/hour/min values are kept raw as they define a rolling min timestamp
 * recomputed from a fresh "now" on the server each time the points are fetched.
 *
 * @param {object} settings the app settings
 * @return {object|null} the point filters or null if filters are not applied
 */
export function getShareFiltersFromSettings(settings) {
	if (settings.applyfilters !== 'true') {
		return null
	}
	const filters = getFixedFiltersFromSettings(settings)
	const lastdays = parseInt(settings.lastdays)
	if (!isNaN(lastdays)) {
		filters.lastdays = lastdays
	}
	const lasthours = parseInt(settings.lasthours)
	if (!isNaN(lasthours)) {
		filters.lasthours = lasthours
	}
	const lastmins = parseInt(settings.lastmins)
	if (!isNaN(lastmins)) {
		filters.lastmins = lastmins
	}
	return filters
}

export function getFilteredPoints(points, filters) {
	let filteredPoints = points;
	['timestamp', 'altitude', 'accuracy', 'speed', 'bearing', 'batterylevel', 'satellites'].forEach(fieldKey => {
		if (filters[fieldKey + 'min']) {
			filteredPoints = filteredPoints.filter(point => point[fieldKey] >= filters[fieldKey + 'min'])
		}
		if (filters[fieldKey + 'max']) {
			filteredPoints = filteredPoints.filter(point => point[fieldKey] <= filters[fieldKey + 'max'])
		}
	})
	return filteredPoints
}

/**
 * Great-circle distance between two points in meters, matching the result of
 * maplibre-gl LngLat.distanceTo() (haversine with earth radius 6371008.8).
 * Keeping it local avoids importing maplibre-gl into modules that are eagerly
 * loaded on every page.
 *
 * @param {object} point1 {lon, lat}
 * @param {object} point2 {lon, lat}
 * @return {number} the distance in meters
 */
export function distanceBetweenPoints(point1, point2) {
	const rad = Math.PI / 180
	const lat1 = point1.lat * rad
	const lat2 = point2.lat * rad
	const a = Math.sin(lat1) * Math.sin(lat2)
		+ Math.cos(lat1) * Math.cos(lat2) * Math.cos((point2.lon - point1.lon) * rad)
	const earthRadius = 6371008.8
	return earthRadius * Math.acos(Math.min(a, 1))
}

export function isCutBetweenTwoPoints(point1, point2, cutDistance, cutTime) {
	if (cutTime !== null && point2.timestamp - point1.timestamp >= cutTime) {
		return true
	}
	if (cutDistance !== null
		&& distanceBetweenPoints(point1, point2) >= cutDistance) {
		return true
	}
	return false
}

// split an ordered point list into segments at every point pair where the
// time gap or the distance exceeds the given thresholds (null means no cut on that dimension)
export function getCutPointSegments(points, cutDistance, cutTime) {
	if (!points?.length || (cutTime === null && cutDistance === null)) {
		return [points]
	}
	const segments = []
	let currentSegment = [points[0]]
	for (let i = 1; i < points.length; i++) {
		if (isCutBetweenTwoPoints(points[i - 1], points[i], cutDistance, cutTime)) {
			segments.push(currentSegment)
			currentSegment = []
		}
		currentSegment.push(points[i])
	}
	segments.push(currentSegment)
	return segments
}

/**
 * Cumulative traveled distance (meters) of each point, index-aligned with the
 * point list. The distance is reset at every cut so it stays relative to the
 * current cut segment, like the drawn line segments.
 */
export function getTraveledDistances(points, cutDistance, cutTime) {
	const distances = [0]
	if (!points?.length) {
		return distances
	}
	let previousLngLat = points[0]
	for (let i = 1; i < points.length; i++) {
		const lngLat = points[i]
		distances.push(isCutBetweenTwoPoints(points[i - 1], points[i], cutDistance, cutTime)
			? 0
			: distances[distances.length - 1] + distanceBetweenPoints(previousLngLat, lngLat))
		previousLngLat = lngLat
	}
	return distances
}

/**
 * Build the ghost point features of a point list: invisible but hoverable Point
 * features carrying their index in the list, letting the point info popups
 * read the hovered point directly from the map mouse events.
 * Points isolated by a cut are not part of any drawn line, so they get no
 * ghost feature. The last point always gets one because of its marker.
 */
export function getGhostPointFeatures(points, cutDistance = null, cutTime = null) {
	const segments = getCutPointSegments(points, cutDistance, cutTime)
	const features = []
	let offset = 0
	for (const segment of segments) {
		for (let i = offset; i < offset + segment.length; i++) {
			if (segment.length > 1 || i === points.length - 1) {
				features.push({
					type: 'Feature',
					geometry: {
						coordinates: [points[i].lon, points[i].lat],
						type: 'Point',
					},
					properties: {
						pointIndex: i,
					},
				})
			}
		}
		offset += segment.length
	}
	return features
}

export function getPointDataHtml(point, distanceUnit = 'metric') {
	return (point.timestamp !== null
		? ('<strong>' + t('phonetrack', 'Date') + '</strong>: ' + moment.unix(point.timestamp).format('YYYY-MM-DD HH:mm:ss (Z)') + '<br>')
		: '')
	+ (point.altitude !== null
		? ('<strong>' + t('phonetrack', 'Altitude') + '</strong>: ' + metersToElevation(point.altitude, distanceUnit) + '<br>')
		: '')
	+ (point.accuracy !== null
		? ('<strong>' + t('phonetrack', 'Accuracy') + '</strong>: ' + metersToElevation(point.accuracy, distanceUnit) + '<br>')
		: '')
	+ (point.speed !== null
		? ('<strong>' + t('phonetrack', 'Speed') + '</strong>: ' + kmphToSpeed(point.speed * 3.6, distanceUnit) + '<br>')
		: '')
	+ (point.satellites !== null
		? ('<strong>' + t('phonetrack', 'Satellites') + '</strong>: ' + point.satellites + '<br>')
		: '')
	+ (point.batterylevel !== null
		? ('<strong>' + t('phonetrack', 'Battery level') + '</strong>: ' + point.batterylevel + ' %<br>')
		: '')
	+ (point.useragent
		? ('<strong>' + t('phonetrack', 'User-agent') + '</strong>: ' + escapeHtml(point.useragent) + '<br>')
		: '')
}

export function getFormattedFilters(filters, distanceUnit = 'metric') {
	if (Object.keys(filters).length === 0) {
		return t('phonetrack', 'No filters')
	}
	let ff = ''
	if (filters.timestampmin) {
		const value = moment.unix(filters.timestampmin).format('YYYY-MM-DD HH:mm:ss (Z)')
		ff = ff + t('phonetrack', 'Min date: {value}', { value }) + '\n'
	}
	if (filters.timestampmax) {
		const value = moment.unix(filters.timestampmax).format('YYYY-MM-DD HH:mm:ss (Z)')
		ff = ff + t('phonetrack', 'Max date: {value}', { value }) + '\n'
	}
	if (filters.lastdays) {
		ff = ff + n('phonetrack', 'Last {n} day', 'Last {n} days', filters.lastdays, { n: filters.lastdays }) + '\n'
	}
	if (filters.lasthours) {
		ff = ff + n('phonetrack', 'Last {n} hour', 'Last {n} hours', filters.lasthours, { n: filters.lasthours }) + '\n'
	}
	if (filters.lastmins) {
		ff = ff + n('phonetrack', 'Last {n} minute', 'Last {n} minutes', filters.lastmins, { n: filters.lastmins }) + '\n'
	}
	if (filters.altitudemin) {
		const value = metersToElevation(filters.altitudemin, distanceUnit)
		ff = ff + t('phonetrack', 'Min altitude: {value}', { value }) + '\n'
	}
	if (filters.altitudemax) {
		const value = metersToElevation(filters.altitudemax, distanceUnit)
		ff = ff + t('phonetrack', 'Min altitude: {value}', { value }) + '\n'
	}
	if (filters.accuracymin) {
		const value = metersToElevation(filters.accuracymin, distanceUnit)
		ff = ff + t('phonetrack', 'Min accuracy: {value}', { value }) + '\n'
	}
	if (filters.accuracymax) {
		const value = metersToElevation(filters.accuracymax, distanceUnit)
		ff = ff + t('phonetrack', 'Min accuracy: {value}', { value }) + '\n'
	}
	if (filters.speedmin) {
		const value = kmphToSpeed(filters.speedmin * 3.6, distanceUnit)
		ff = ff + t('phonetrack', 'Min speed: {value}', { value }) + '\n'
	}
	if (filters.speedmax) {
		const value = kmphToSpeed(filters.speedmax * 3.6, distanceUnit)
		ff = ff + t('phonetrack', 'Min speed: {value}', { value }) + '\n'
	}
	if (filters.satellitesmin) {
		ff = ff + t('phonetrack', 'Min satellites: {value}', { value: filters.satellitesmin }) + '\n'
	}
	if (filters.satellitesmax) {
		ff = ff + t('phonetrack', 'Min satellites: {value}', { value: filters.satellitesmax }) + '\n'
	}
	if (filters.bearingmin) {
		ff = ff + t('phonetrack', 'Min bearing: {value} °', { value: filters.bearingmin }) + '\n'
	}
	if (filters.bearingmax) {
		ff = ff + t('phonetrack', 'Min bearing: {value} °', { value: filters.bearingmax }) + '\n'
	}
	if (filters.batterylevelmin) {
		ff = ff + t('phonetrack', 'Min batterylevel: {value} %', { value: filters.batterylevelmin }) + '\n'
	}
	if (filters.batterylevelmax) {
		ff = ff + t('phonetrack', 'Min batterylevel: {value} %', { value: filters.batterylevelmax }) + '\n'
	}
	return ff
}

const CHART_DATASET_IDS = ['elevation', 'speed', 'accuracy', 'batterylevel']

/**
 * Parse the chart_datasets setting (comma-separated dataset ids).
 * null means all datasets are displayed.
 */
export function getDisplayedChartDatasets(settings) {
	const value = settings?.chart_datasets
	if (!value) {
		return null
	}
	const ids = value.split(',').filter(id => CHART_DATASET_IDS.includes(id))
	return ids.length ? ids : null
}
