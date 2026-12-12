/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
export const mapImages = {
	arrow: 'mapIcons/arrow-small.png',
}
export const mapVectorImages = {
	marker: 'mapIcons/marker.svg',
}

/**
 * Check that the browser provides a working WebGL context, which maplibre-gl requires.
 * Getting a context object is not enough, disabled or lost contexts return null extensions.
 */
export function webglSupported() {
	try {
		const canvas = document.createElement('canvas')
		const gl = canvas.getContext('webgl2') ?? canvas.getContext('webgl')
		return Boolean(gl) && gl.getSupportedExtensions() !== null
	} catch {
		return false
	}
}

/**
 * Set a paint property and make sure the change is rendered right away.
 *
 * WORKAROUND for https://github.com/maplibre/maplibre-gl-js/issues/3001,
 * this can be removed once the issue is fixed upstream and the fixed
 * maplibre-gl version is required.
 *
 * With terrain enabled, maplibre does not honor paint property changes:
 * the render-to-texture tile cache is not freed when the paint properties
 * change, so the change only becomes visible on the next camera movement
 * and then lags one update behind (see also
 * https://github.com/maplibre/maplibre-gl-js/discussions/2318).
 * Freeing the RTT cache and repainting once the paint transition is over
 * makes the change visible immediately.
 *
 * @param {object} map the maplibre Map instance
 * @param {string} layerId the id of the layer to update
 * @param {string} name the paint property name
 * @param {unknown} value the paint property value
 */
export function setPaintPropertyAndRepaint(map, layerId, name, value) {
	map.setPaintProperty(layerId, name, value)
	map.triggerRepaint()
	if (!map.terrain) {
		return
	}
	// the default paint transition duration is 300ms, wait for it to end
	setTimeout(() => {
		// the map or terrain may have been removed in the meantime
		const tileManager = map.terrain?.tileManager
		if (typeof tileManager?.releaseAllRTT === 'function') {
			tileManager.releaseAllRTT()
			map.triggerRepaint()
		}
	}, 400)
}
