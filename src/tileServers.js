/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { generateUrl } from '@nextcloud/router'
import OsmIcon from './components/icons/OsmIcon.vue'
import BikeIcon from 'vue-material-design-icons/Bike.vue'
import ImageFilterHdrOutlineIcon from 'vue-material-design-icons/ImageFilterHdrOutline.vue'
import PaletteOutlineIcon from 'vue-material-design-icons/PaletteOutline.vue'
import WeatherNightIcon from 'vue-material-design-icons/WeatherNight.vue'
import MapOutlineIcon from 'vue-material-design-icons/MapOutline.vue'
import SatelliteVariantIcon from 'vue-material-design-icons/SatelliteVariant.vue'
import VectorLineIcon from 'vue-material-design-icons/VectorLine.vue'
import MatrixIcon from 'vue-material-design-icons/Matrix.vue'

export function getRasterTileServers(apiKey, proxy = true) {
	return {
		osmRaster: {
			title: 'OpenStreetMap raster',
			iconComponent: OsmIcon,
			order: 10,
			version: 8,
			// required to display text, apparently vector styles get this but not raster ones
			glyphs: proxy
				? generateUrl('/apps/phonetrack/maptiler/fonts/') + '{fontstack}/{range}.pbf?key=' + apiKey
				: 'https://api.maptiler.com/fonts/{fontstack}/{range}.pbf?key=' + apiKey,
			sources: {
				'osm-source': {
					type: 'raster',
					tiles: proxy
						? [
								generateUrl('/apps/phonetrack/tiles/osm/') + '{x}/{y}/{z}',
							// ...['a', 'b', 'c'].map(s => generateUrl('/apps/phonetrack/tiles/osm/') + `{x}/{y}/{z}?s=${s}`),
							]
						: [
								'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
							// ...['a', 'b', 'c'].map(s => `https://${s}.tile.openstreetmap.org/{z}/{x}/{y}.png`)
							],
					tileSize: 256,
					attribution: 'Map data &copy; <a href="https://openstreetmap.org">OpenStreetMap</a> contributors',
				},
			},
			layers: [
				{
					id: 'osm-layer',
					type: 'raster',
					source: 'osm-source',
					minzoom: 0,
					maxzoom: 19,
				},
			],
			maxzoom: 19,
		},
		osmRasterHighRes: {
			title: 'OpenStreetMap raster HighRes',
			iconComponent: OsmIcon,
			order: 10,
			version: 8,
			glyphs: proxy
				? generateUrl('/apps/phonetrack/maptiler/fonts/') + '{fontstack}/{range}.pbf?key=' + apiKey
				: 'https://api.maptiler.com/fonts/{fontstack}/{range}.pbf?key=' + apiKey,
			sources: {
				'osm-highres-source': {
					type: 'raster',
					tiles: proxy
						? [
								generateUrl('/apps/phonetrack/tiles/osm-highres/') + '{x}/{y}/{z}',
							]
						: [
								'https://tile.osmand.net/hd/{z}/{x}/{y}.png',
							],
					tileSize: 512,
					attribution: 'Map data &copy; <a href="https://openstreetmap.org">OpenStreetMap</a> contributors',
				},
			},
			layers: [
				{
					id: 'osm-highres-layer',
					type: 'raster',
					source: 'osm-highres-source',
					minzoom: 0,
					maxzoom: 19,
				},
			],
			maxzoom: 19,
		},
		ocmRaster: {
			title: 'OpenCycleMap raster',
			iconComponent: BikeIcon,
			order: 40,
			version: 8,
			glyphs: proxy
				? generateUrl('/apps/phonetrack/maptiler/fonts/') + '{fontstack}/{range}.pbf?key=' + apiKey
				: 'https://api.maptiler.com/fonts/{fontstack}/{range}.pbf?key=' + apiKey,
			sources: {
				'ocm-source': {
					type: 'raster',
					tiles: proxy
						? [
								...['a', 'b', 'c'].map(s => generateUrl('/apps/phonetrack/tiles/ocm/') + `{x}/{y}/{z}?s=${s}`),
							]
						: [
								...['a', 'b', 'c'].map(s => `https://${s}.tile.thunderforest.com/cycle/{z}/{x}/{y}.png`),
							],
					tileSize: 256,
					attribution: 'Map data &copy; <a href="https://openstreetmap.org">OpenStreetMap</a> contributors',
				},
			},
			layers: [
				{
					id: 'ocm-layer',
					type: 'raster',
					source: 'ocm-source',
					minzoom: 0,
					maxzoom: 19,
				},
			],
			maxzoom: 19,
		},
		OcmHighRes: {
			title: 'OpenCycleMap raster HighRes',
			iconComponent: BikeIcon,
			order: 40,
			version: 8,
			glyphs: proxy
				? generateUrl('/apps/phonetrack/maptiler/fonts/') + '{fontstack}/{range}.pbf?key=' + apiKey
				: 'https://api.maptiler.com/fonts/{fontstack}/{range}.pbf?key=' + apiKey,
			sources: {
				'ocm-highres-source': {
					type: 'raster',
					tiles: proxy
						? [
								...['a', 'b', 'c'].map(s => generateUrl('/apps/phonetrack/tiles/ocm-highres/') + `{x}/{y}/{z}?s=${s}`),
							]
						: [
								...['a', 'b', 'c'].map(s => `https://${s}.tile.thunderforest.com/cycle/{z}/{x}/{y}@2x.png`),
							],
					tileSize: 512,
					attribution: 'Map data &copy; <a href="https://openstreetmap.org">OpenStreetMap</a> contributors',
				},
			},
			layers: [
				{
					id: 'ocm-highres-layer',
					type: 'raster',
					source: 'ocm-highres-source',
					minzoom: 0,
					maxzoom: 19,
				},
			],
			maxzoom: 19,
		},
		esriTopo: {
			title: t('phonetrack', 'ESRI topo with relief'),
			iconComponent: ImageFilterHdrOutlineIcon,
			order: 30,
			version: 8,
			glyphs: proxy
				? generateUrl('/apps/phonetrack/maptiler/fonts/') + '{fontstack}/{range}.pbf?key=' + apiKey
				: 'https://api.maptiler.com/fonts/{fontstack}/{range}.pbf?key=' + apiKey,
			sources: {
				'esri-topo-source': {
					type: 'raster',
					tiles: proxy
						? [
								generateUrl('/apps/phonetrack/tiles/esri-topo/') + '{x}/{y}/{z}',
							]
						: [
								'https://server.arcgisonline.com/ArcGIS/rest/services/World_Topo_Map/MapServer/tile/{z}/{y}/{x}',
							],
					tileSize: 256,
					attribution: 'Tiles &copy; Esri &mdash; Esri, DeLorme, NAVTEQ, '
						+ 'TomTom, Intermap, iPC, USGS, FAO, NPS, NRCAN, GeoBase, Kadaster NL, Ord'
						+ 'nance Survey, Esri Japan, METI, Esri China (Hong Kong), and the GIS User'
						+ ' Community',
				},
			},
			layers: [
				{
					id: 'esri-topo-layer',
					type: 'raster',
					source: 'esri-topo-source',
					minzoom: 0,
					maxzoom: 19,
				},
			],
			maxzoom: 19,
		},
		stadiaSat: {
			title: t('phonetrack', 'Stadia Alidade satellite'),
			iconComponent: SatelliteVariantIcon,
			order: 20,
			version: 8,
			glyphs: proxy
				? generateUrl('/apps/phonetrack/maptiler/fonts/') + '{fontstack}/{range}.pbf?key=' + apiKey
				: 'https://api.maptiler.com/fonts/{fontstack}/{range}.pbf?key=' + apiKey,
			sources: {
				'stadia-sat-source': {
					type: 'raster',
					tiles: proxy
						? [
								generateUrl('/apps/phonetrack/tiles/stadia-sat/') + '{x}/{y}/{z}',
							]
						: [
								'https://tiles.stadiamaps.com/tiles/alidade_satellite/{z}/{x}/{y}.jpg',
							],
					tileSize: 256,
					attribution: '&copy; CNES, Distribution Airbus DS, © Airbus DS, © PlanetObserver (Contains Copernicus Data) |'
						+ ' &copy; <a href="https://www.stadiamaps.com/" target="_blank">Stadia Maps</a>'
						+ ' &copy; <a href="https://openmaptiles.org/" target="_blank">OpenMapTiles</a>'
						+ ' &copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
				},
			},
			layers: [
				{
					id: 'stadia-sat-layer',
					type: 'raster',
					source: 'stadia-sat-source',
					minzoom: 0,
					maxzoom: 19,
				},
			],
			maxzoom: 19,
		},
		waterColor: {
			title: t('phonetrack', 'WaterColor'),
			iconComponent: PaletteOutlineIcon,
			order: 90,
			version: 8,
			glyphs: proxy
				? generateUrl('/apps/phonetrack/maptiler/fonts/') + '{fontstack}/{range}.pbf?key=' + apiKey
				: 'https://api.maptiler.com/fonts/{fontstack}/{range}.pbf?key=' + apiKey,
			sources: {
				'watercolor-source': {
					type: 'raster',
					tiles: proxy
						? [
								generateUrl('/apps/phonetrack/tiles/watercolor/') + '{x}/{y}/{z}',
							]
						: [
								'https://tiles.stadiamaps.com/styles/stamen_watercolor/{z}/{x}/{y}.jpg',
							],
					tileSize: 256,
					attribution: 'Map tiles by <a href="https://stamen'
						+ '.com">Stamen Design</a>, under <a href="https://creativecommons.org/license'
						+ 's/by/3.0">CC BY 3.0</a>, Data by <a href="https://openstreetmap.org">OpenSt'
						+ 'reetMap</a>, under <a href="https://creativecommons.org/licenses/by-sa/3.0"'
						+ '>CC BY SA</a>.',
				},
			},
			layers: [
				{
					id: 'watercolor-layer',
					type: 'raster',
					source: 'watercolor-source',
					minzoom: 0,
					maxzoom: 18,
				},
			],
			maxzoom: 18,
		},
	}
}

/**
 * OpenFreeMap provides free vector styles without any API key,
 * these are available whether or not the MapTiler API key is set.
 */
export function getOpenFreeMapStyles(proxy = true) {
	return {
		openfreemapLiberty: {
			title: t('phonetrack', 'OpenFreeMap Liberty'),
			iconComponent: MapOutlineIcon,
			order: 0,
			uri: proxy
				? generateUrl('/apps/phonetrack/openfreemap/styles/liberty')
				: 'https://tiles.openfreemap.org/styles/liberty',
		},
	}
}

export function getVectorStyles(apiKey, proxy = true) {
	return {
		streets: {
			title: t('phonetrack', 'Streets'),
			iconComponent: MapOutlineIcon,
			order: 0,
			uri: proxy
				? generateUrl('/apps/phonetrack/maptiler/maps/streets-v2/style.json?key=' + apiKey)
				: 'https://api.maptiler.com/maps/streets-v2/style.json?key=' + apiKey,
		},
		satellite: {
			title: t('phonetrack', 'Satellite'),
			iconComponent: SatelliteVariantIcon,
			order: 20,
			uri: proxy
				? generateUrl('/apps/phonetrack/maptiler/maps/hybrid/style.json?key=' + apiKey)
				: 'https://api.maptiler.com/maps/hybrid/style.json?key=' + apiKey,
		},
		outdoor: {
			title: t('phonetrack', 'Outdoor'),
			iconComponent: ImageFilterHdrOutlineIcon,
			order: 30,
			uri: proxy
				? generateUrl('/apps/phonetrack/maptiler/maps/outdoor-v2/style.json?key=' + apiKey)
				: 'https://api.maptiler.com/maps/outdoor-v2/style.json?key=' + apiKey,
		},
		osm: {
			title: 'OpenStreetMap',
			iconComponent: OsmIcon,
			order: 10,
			uri: proxy
				? generateUrl('/apps/phonetrack/maptiler/maps/openstreetmap/style.json?key=' + apiKey)
				: 'https://api.maptiler.com/maps/openstreetmap/style.json?key=' + apiKey,
		},
		dark: {
			title: t('phonetrack', 'Dark'),
			iconComponent: WeatherNightIcon,
			order: 90,
			uri: proxy
				? generateUrl('/apps/phonetrack/maptiler/maps/streets-dark/style.json?key=' + apiKey)
				: 'https://api.maptiler.com/maps/streets-dark/style.json?key=' + apiKey,
		},
	}
}

export const TS_RASTER = 0
export const TS_VECTOR = 1

/**
 * Public-domain elevation tiles (Mapzen Terrarium, hosted by AWS Open Data),
 * used as terrain fallback when no API key is set. No API key required.
 */
export const TERRAIN_TERRARIUM_SOURCE = {
	type: 'raster-dem',
	tiles: ['https://elevation-tiles-prod.s3.amazonaws.com/terrarium/{z}/{x}/{y}.png'],
	tileSize: 256,
	maxzoom: 15,
	encoding: 'terrarium',
	attribution: 'Elevation data &copy; <a href="https://github.com/tilezen/joerd/blob/master/docs/attribution.md">Mapzen, tilezen, and contributors</a>',
}

const TERRAIN_ATTRIBUTION = TERRAIN_TERRARIUM_SOURCE.attribution

/**
 * Get the raster-dem source spec to use for 3D terrain, in priority order:
 * 1. the raster-dem source of the currently loaded style, if any (self hosted DEM)
 * 2. the admin-defined custom terrain tile server (tile template or tiles.json URL),
 *    proxied through Nextcloud when the proxy setting is enabled
 * 3. MapTiler terrain tiles, when an API key is set
 * 4. public Mapzen Terrarium tiles, when no API key is set
 */
export function getTerrainSource(settings, map) {
	// exclude our own 'terrain' source, added by a previous enableTerrain() call
	const styleSources = map?.getStyle?.()?.sources ?? {}
	const styleDemSource = Object.entries(styleSources)
		.find(([sourceId, source]) => sourceId !== 'terrain' && source.type === 'raster-dem')
	if (styleDemSource) {
		return { ...styleDemSource[1] }
	}

	const proxy = settings.proxy_osm !== false

	const customUrl = settings.terrain_tile_server
	if (customUrl || settings.terrain_tile_server_proxied) {
		if (proxy) {
			// the backend synthesizes/rewrites a tiles.json pointing at the proxy route
			return {
				type: 'raster-dem',
				url: generateUrl('/apps/phonetrack/terrain/tiles.json'),
			}
		}
		if (customUrl) {
			// tile template: Mapzen Terrarium-like encoding
			if (customUrl.includes('{z}')) {
				return {
					type: 'raster-dem',
					tiles: [customUrl],
					tileSize: 256,
					maxzoom: 15,
					encoding: 'terrarium',
				}
			}
			// otherwise assume a tiles.json URL, MapLibre handles its encoding,
			// zoom range and attribution itself
			return {
				type: 'raster-dem',
				url: customUrl,
			}
		}
	}

	if (settings.maptiler_api_key) {
		return {
			type: 'raster-dem',
			url: proxy
				? generateUrl('/apps/phonetrack/maptiler/tiles/terrain-rgb-v2/tiles.json?key=' + settings.maptiler_api_key)
				: 'https://api.maptiler.com/tiles/terrain-rgb-v2/tiles.json?key=' + settings.maptiler_api_key,
		}
	}

	// public fallback: Mapzen Terrarium tiles
	if (proxy) {
		return {
			type: 'raster-dem',
			tiles: [generateUrl('/apps/phonetrack/tiles/terrarium/') + '{x}/{y}/{z}'],
			tileSize: 256,
			maxzoom: 15,
			encoding: 'terrarium',
			attribution: TERRAIN_ATTRIBUTION,
		}
	}

	return { ...TERRAIN_TERRARIUM_SOURCE }
}

export function getExtraTileServers(tileServers, apiKey, proxy = true) {
	const formattedServers = {}
	tileServers.forEach(ts => {
		if (ts.type === TS_RASTER) {
			const tileServerKey = 'extra_' + ts.id
			const sourceId = tileServerKey + '-source'
			const layerId = tileServerKey + '-layer'

			const tiles = ts.url.match(/{s}/)
				? ['a', 'b', 'c'].map(subdomain => {
						return ts.url.replace(/{s}/, subdomain)
					})
				: [
						ts.url,
					]

			formattedServers[tileServerKey] = {
				title: ts.name,
				order: 100,
				version: 8,
				iconComponent: MatrixIcon,
				glyphs: proxy
					? generateUrl('/apps/phonetrack/maptiler/fonts/') + '{fontstack}/{range}.pbf?key=' + apiKey
					: 'https://api.maptiler.com/fonts/{fontstack}/{range}.pbf?key=' + apiKey,
				sources: {
					[sourceId]: {
						type: 'raster',
						tiles,
						// TODO make tileSize configurable when adding a tile server
						tileSize: ts.tileSize ?? 256,
						attribution: ts.attribution,
					},
				},
				layers: [
					{
						id: layerId,
						type: 'raster',
						source: sourceId,
						minzoom: ts.minZoom ?? 1,
						maxzoom: ts.maxZoom ?? 19,
					},
				],
				maxzoom: ts.maxZoom ?? 19,
			}
		} else if (ts.type === TS_VECTOR) {
			formattedServers['extra_' + ts.id] = {
				title: ts.name,
				uri: ts.url,
				order: 99,
				iconComponent: VectorLineIcon,
			}
		}
	})

	return formattedServers
}
