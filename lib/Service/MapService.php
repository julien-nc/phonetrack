<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Service;

use Exception;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use OCA\PhoneTrack\AppInfo\Application;
use OCA\PhoneTrack\Db\TileServer;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use Throwable;

class MapService {

	private IClient $client;
	private ICache $cache;

	/**
	 * Public-domain elevation tiles (Mapzen Terrarium, hosted by AWS Open Data),
	 * used as terrain fallback when no API key is set. No API key required.
	 */
	public const TERRAIN_TERRARIUM_URL = 'https://elevation-tiles-prod.s3.amazonaws.com/terrarium/{z}/{x}/{y}.png';

	private const TERRAIN_TILE_JSON_CACHE_KEY = 'terrain_tile_json';
	private const TERRAIN_TILE_JSON_CACHE_TTL = 60 * 60;

	public function __construct(
		IClientService $clientService,
		private LoggerInterface $logger,
		private IURLGenerator $urlGenerator,
		private IL10N $l10n,
		private IAppConfig $appConfig,
		ICacheFactory $cacheFactory,
	) {
		$this->client = $clientService->newClient();
		$this->cache = $cacheFactory->createDistributed(Application::APP_ID);
	}

	/**
	 * @param ContentSecurityPolicy $csp
	 * @param TileServer[] $extraTileServers
	 * @param bool|null $proxyTiles Whether tile requests are proxied through Nextcloud,
	 *                              null means read the proxy_osm admin setting
	 * @return void
	 */
	public function addPageCsp(ContentSecurityPolicy $csp, array $extraTileServers = [], ?bool $proxyTiles = null): void {
		$csp
			// raster tiles
			->addAllowedConnectDomain('https://*.openstreetmap.org')
			->addAllowedConnectDomain('https://server.arcgisonline.com')
			->addAllowedConnectDomain('https://*.tile.thunderforest.com')
			->addAllowedConnectDomain('https://stamen-tiles.a.ssl.fastly.net')
			->addAllowedConnectDomain('https://tiles.stadiamaps.com')
			->addAllowedConnectDomain('https://tile.osmand.net')
			// vector tiles
			->addAllowedConnectDomain('https://api.maptiler.com')
			->addAllowedConnectDomain('https://tiles.openfreemap.org')
			// for https://api.maptiler.com/resources/logo.svg
			->addAllowedImageDomain('https://api.maptiler.com')
			// nominatim (not needed, we proxy requests through the server)
			//->addAllowedConnectDomain('https://nominatim.openstreetmap.org')
			// maplibre-gl
			->addAllowedWorkerSrcDomain("'self'")
			->addAllowedWorkerSrcDomain('blob:');

		foreach ($extraTileServers as $ts) {
			$type = $ts->getType();
			$url = $ts->getUrl();
			$domain = parse_url($url, PHP_URL_HOST);
			$scheme = parse_url($url, PHP_URL_SCHEME);
			if ($domain === null || $domain === false || $scheme === null || $scheme === false) {
				$this->logger->warning('Skipping extra tile server with a URL that has no host or scheme: ' . $url, ['app' => Application::APP_ID]);
				continue;
			}
			$domain = str_replace('{s}', '*', $domain);
			// extra raster tile servers
			if ($type === Application::TILE_SERVER_RASTER) {
				if ($scheme === 'http') {
					$csp->addAllowedConnectDomain('http://' . $domain);
				} else {
					$csp->addAllowedConnectDomain('https://' . $domain);
				}
			} else {
				// extra vector tile servers
				if ($scheme === 'http') {
					$csp->addAllowedConnectDomain('http://' . $domain);
				} else {
					$csp->addAllowedConnectDomain('https://' . $domain);
				}
			}
		}

		// when tile requests are not proxied, the browser loads them directly
		$proxyTiles ??= $this->isProxyEnabled();
		if (!$proxyTiles) {
			// terrain fallback (Mapzen terrarium tiles)
			$csp->addAllowedConnectDomain('https://elevation-tiles-prod.s3.amazonaws.com');
			// admin-defined custom terrain tile server
			$terrainTileServer = $this->getTerrainTileServerUrl();
			$scheme = parse_url($terrainTileServer, PHP_URL_SCHEME);
			$domain = parse_url($terrainTileServer, PHP_URL_HOST);
			if ($scheme !== null && $scheme !== false && $domain !== null && $domain !== false) {
				$csp->addAllowedConnectDomain($scheme . '://' . $domain);
			}
		}
	}

	/**
	 * Whether tile requests should be proxied through Nextcloud (proxy_osm admin setting)
	 */
	public function isProxyEnabled(): bool {
		return $this->appConfig->getValueString(Application::APP_ID, 'proxy_osm', '1', lazy: true) === '1';
	}

	/**
	 * The admin-defined terrain tile server URL, or '' when unset or using an invalid scheme
	 */
	private function getTerrainTileServerUrl(): string {
		$url = $this->appConfig->getValueString(Application::APP_ID, 'terrain_tile_server', lazy: true);
		if ($url !== '') {
			$scheme = parse_url($url, PHP_URL_SCHEME);
			if (!in_array($scheme, ['http', 'https'], true)) {
				$this->logger->warning('Ignoring terrain tile server with an invalid URL: ' . $url, ['app' => Application::APP_ID]);
				return '';
			}
		}
		return $url;
	}

	/**
	 * Proxy the terrain tile server as a tiles.json.
	 * For a tile template config, we synthesize a TileJSON pointing at the proxy route.
	 * For a tiles.json config, we fetch it and rewrite the tile URLs to the proxy route.
	 *
	 * @return array
	 * @throws Exception
	 */
	public function getTerrainTileJson(): array {
		$terrainTileServer = $this->getTerrainTileServerUrl();
		if ($terrainTileServer === '') {
			throw new Exception('No terrain tile server defined');
		}

		if (str_contains($terrainTileServer, '{z}')) {
			// tile template, no remote TileJSON to fetch
			return [
				'tiles' => [$this->getTerrainProxyTileUrl()],
				'minzoom' => 0,
				'maxzoom' => 15,
				'encoding' => 'terrarium',
			];
		}

		$tileJson = $this->fetchTerrainTileJson($terrainTileServer);
		$tileJson['tiles'] = [$this->getTerrainProxyTileUrl()];
		return $tileJson;
	}

	/**
	 * Fetch the terrain TileJSON and cache it so tile requests can rebuild
	 * the original tile URLs without hitting the remote server again
	 *
	 * @param string $url
	 * @return array
	 * @throws Exception
	 */
	private function fetchTerrainTileJson(string $url): array {
		$cached = $this->cache->get(self::TERRAIN_TILE_JSON_CACHE_KEY);
		if (is_array($cached)) {
			return $cached;
		}
		$body = $this->client->get($url, $this->getVectorProxyRequestOptions())->getBody();
		if (is_resource($body)) {
			$content = stream_get_contents($body);
			if ($content === false) {
				throw new Exception('No content');
			}
		} else {
			$content = $body;
		}
		$tileJson = json_decode($content, true);
		if (!is_array($tileJson) || !isset($tileJson['tiles']) || !is_array($tileJson['tiles']) || $tileJson['tiles'] === []) {
			throw new Exception('Invalid terrain tiles.json');
		}
		$this->cache->set(self::TERRAIN_TILE_JSON_CACHE_KEY, $tileJson, self::TERRAIN_TILE_JSON_CACHE_TTL);
		return $tileJson;
	}

	/**
	 * @param int $z
	 * @param int $x
	 * @param int $y
	 * @return array
	 * @throws Exception
	 */
	public function getTerrainTile(int $z, int $x, int $y): array {
		$terrainTileServer = $this->getTerrainTileServerUrl();
		if ($terrainTileServer === '') {
			throw new Exception('No terrain tile server defined');
		}

		if (str_contains($terrainTileServer, '{z}')) {
			$url = str_replace(['{z}', '{x}', '{y}'], [(string)$z, (string)$x, (string)$y], $terrainTileServer);
		} else {
			$tileJson = $this->fetchTerrainTileJson($terrainTileServer);
			// several tile URLs may be provided (subdomains), pick one at random
			$template = $tileJson['tiles'][array_rand($tileJson['tiles'])];
			$url = str_replace(['{z}', '{x}', '{y}'], [(string)$z, (string)$x, (string)$y], $template);
		}

		$response = $this->client->get($url, $this->getVectorProxyRequestOptions());
		$body = $response->getBody();
		if (is_resource($body)) {
			$content = stream_get_contents($body);
			$body = $content === false
				? null
				: $content;
		}
		return [
			'body' => $body,
			'content-type' => $response->getHeader('content-type'),
		];
	}

	/**
	 * The absolute proxy route URL, with placeholders for MapLibre to substitute
	 */
	private function getTerrainProxyTileUrl(): string {
		$terrainProxyBaseUrl = $this->urlGenerator->linkToRouteAbsolute(Application::APP_ID . '.map.getTerrainTileJson');
		// strip the trailing 'tiles.json' of the tiles.json proxy route to get the /terrain/ base URL
		return substr($terrainProxyBaseUrl, 0, -strlen('tiles.json')) . '{z}/{x}/{y}';
	}

	/**
	 * @param string $service
	 * @param int $x
	 * @param int $y
	 * @param int $z
	 * @param string|null $s
	 * @return array
	 * @throws Exception
	 */
	public function getRasterTile(string $service, int $x, int $y, int $z, ?string $s = null): array {
		$options = [];
		if ($service === 'osm') {
			// $url = 'https://' . $s . '.tile.openstreetmap.org/' . $z . '/' . $x . '/' . $y . '.png';
			// recommended tile server: https://operations.osmfoundation.org/policies/tiles/
			$url = 'https://tile.openstreetmap.org/' . $z . '/' . $x . '/' . $y . '.png';
		} elseif ($service === 'ocm') {
			$url = 'https://' . self::sanitizeTileSubdomain($s) . '.tile.thunderforest.com/cycle/' . $z . '/' . $x . '/' . $y . '.png';
		} elseif ($service === 'osm-highres') {
			$url = 'https://tile.osmand.net/hd/' . $z . '/' . $x . '/' . $y . '.png';
		} elseif ($service === 'ocm-highres') {
			$url = 'https://' . self::sanitizeTileSubdomain($s) . '.tile.thunderforest.com/cycle/' . $z . '/' . $x . '/' . $y . '@2x.png';
		} elseif ($service === 'esri-topo') {
			$url = 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Topo_Map/MapServer/tile/' . $z . '/' . $y . '/' . $x;
		} elseif ($service === 'watercolor') {
			$url = 'https://tiles.stadiamaps.com/styles/stamen_watercolor/' . $z . '/' . $x . '/' . $y . '.jpg';
			// see https://docs.stadiamaps.com/authentication
			$options['headers'] = ['Origin' => 'https://nextcloud.local'];
			// old URLs that don't work
			// $url = 'http://' . $s . '.tile.stamen.com/watercolor/' . $z . '/' . $x . '/' . $y . '.jpg';
			// $url = 'https://stamen-tiles.' . $s . '.ssl.fastly.net/watercolor/' . $z . '/' . $x . '/' . $y . '.jpg';
		} elseif ($service === 'stadia-sat') {
			$url = 'https://tiles.stadiamaps.com/tiles/alidade_satellite/' . $z . '/' . $x . '/' . $y . '.jpg';
			$options['headers'] = ['Origin' => 'https://nextcloud.local'];
		} elseif ($service === 'terrarium') {
			// Mapzen Terrarium elevation tiles, used for 3D terrain
			$url = str_replace(['{z}', '{x}', '{y}'], [(string)$z, (string)$x, (string)$y], self::TERRAIN_TERRARIUM_URL);
		} else {
			$url = 'https://tile.openstreetmap.org/' . $z . '/' . $x . '/' . $y . '.png';
		}
		$response = $this->client->get($url, $options);
		$body = $response->getBody();
		if (is_resource($body)) {
			$content = stream_get_contents($body);
			$body = $content === false
				? null
				: $content;
		}
		return [
			'body' => $body,
			'content-type' => $response->getHeader('content-type'),
		];
	}

	/**
	 * Only the documented a/b/c sub-domains may be used in the tile URL.
	 * The value comes from a request parameter, anything else would let the
	 * caller choose which host the proxy connects to.
	 */
	public static function sanitizeTileSubdomain(?string $s): string {
		return ($s !== null && preg_match('/^[a-c]$/', $s) === 1)
			? $s
			: 'abc'[mt_rand(0, 2)];
	}

	private function getVectorProxyRequestOptions() {
		$instanceUrl = $this->urlGenerator->getBaseUrl();
		return [
			'headers' => [
				'Origin' => $instanceUrl,
			],
		];
	}

	/**
	 * The request may carry the user's own key. When it does not, the admin
	 * key is used server-side only, so it is never exposed to the browser.
	 */
	private function resolveMaptilerKey(?string $key): ?string {
		if ($key !== null && $key !== '') {
			return $key;
		}
		$adminKey = $this->appConfig->getValueString(Application::APP_ID, 'maptiler_api_key', lazy: true);
		return $adminKey !== '' ? $adminKey : null;
	}

	/**
	 * @param string $version
	 * @param string|null $key
	 * @return array
	 * @throws Exception
	 */
	public function getMapTilerStyle(string $version, ?string $key = null): array {
		$key = $this->resolveMaptilerKey($key);
		$url = 'https://api.maptiler.com/maps/' . $version . '/style.json';
		if ($key !== null) {
			$url .= '?key=' . $key;
		}
		$body = $this->client->get($url, $this->getVectorProxyRequestOptions())->getBody();
		if (is_resource($body)) {
			$content = stream_get_contents($body);
		} else {
			$content = $body;
		}
		$replacementUrl = $this->urlGenerator->linkToRouteAbsolute(Application::APP_ID . '.oldPage.index') . 'maptiler';
		$style = json_decode(preg_replace('/https:\/\/api\.maptiler\.com/', $replacementUrl, $content), true);
		foreach ($style['layers'] as $i => $layer) {
			if (isset($layer['layout']) && is_array($layer['layout']) && empty($layer['layout'])) {
				$style['layers'][$i]['layout'] = (object)[];
			}
		}
		return $style;
	}

	/**
	 * @param string $fontstack
	 * @param string $range
	 * @param string|null $key
	 * @return array
	 * @throws Exception
	 */
	public function getMapTilerFont(string $fontstack, string $range, ?string $key = null): array {
		$key = $this->resolveMaptilerKey($key);
		// https://api.maptiler.com/fonts/{fontstack}/{range}.pbf?key=' + apiKey
		$url = 'https://api.maptiler.com/fonts/' . $fontstack . '/' . $range . '.pbf';
		if ($key !== null) {
			$url .= '?key=' . $key;
		}
		$response = $this->client->get($url, $this->getVectorProxyRequestOptions());
		$body = $response->getBody();
		if (is_resource($body)) {
			$content = stream_get_contents($body);
			$body = $content === false
				? null
				: $content;
		}
		return [
			'body' => $body,
			'content-type' => $response->getHeader('content-type'),
		];
	}

	/**
	 * @param string $version
	 * @param string|null $key
	 * @return array
	 * @throws Exception
	 */
	public function getMapTilerTiles(string $version, ?string $key = null): array {
		$key = $this->resolveMaptilerKey($key);
		$url = 'https://api.maptiler.com/tiles/' . $version . '/tiles.json';
		if ($key !== null) {
			$url .= '?key=' . $key;
		}
		$body = $this->client->get($url, $this->getVectorProxyRequestOptions())->getBody();
		if (is_resource($body)) {
			$content = stream_get_contents($body);
			if ($content === false) {
				throw new Exception('No content');
			}
		} else {
			$content = $body;
		}
		$replacementUrl = $this->urlGenerator->linkToRouteAbsolute(Application::APP_ID . '.oldPage.index') . 'maptiler';
		return json_decode(preg_replace('/https:\/\/api\.maptiler\.com/', $replacementUrl, $content), true);
	}

	/**
	 * @param string $version
	 * @param int $x
	 * @param int $y
	 * @param int $z
	 * @param string $ext
	 * @param string|null $key
	 * @return array
	 * @throws Exception
	 */
	public function getMapTilerTile(string $version, int $x, int $y, int $z, string $ext = '', ?string $key = null): array {
		$key = $this->resolveMaptilerKey($key);
		$url = 'https://api.maptiler.com/tiles/' . $version . '/' . $z . '/' . $x . '/' . $y;
		if ($ext !== '') {
			$url .= '.' . $ext;
		}
		if ($key !== null) {
			$url .= '?key=' . $key;
		}
		$response = $this->client->get($url, $this->getVectorProxyRequestOptions());
		$body = $response->getBody();
		$headers = $response->getHeaders();
		return [
			'body' => $body,
			'headers' => $headers,
		];
	}

	/**
	 * @param string $name
	 * @param string $size
	 * @param bool $isNamedSprite
	 * @return array
	 * @throws Exception
	 */
	public function getMapTilerSpriteJson(string $name, string $size, bool $isNamedSprite = false): array {
		$url = $this->getMapTilerSpriteUrl($name, $size, 'json', $isNamedSprite);
		$body = $this->client->get($url, $this->getVectorProxyRequestOptions())->getBody();
		if (is_resource($body)) {
			$content = stream_get_contents($body);
			if ($content === false) {
				throw new Exception('No content');
			}
			return json_decode($content, true);
		}
		return json_decode($body, true);
	}

	/**
	 * @param string $name
	 * @param string $size
	 * @param string $ext
	 * @param bool $isNamedSprite
	 * @return array
	 * @throws Exception
	 */
	public function getMapTilerSpriteImage(string $name, string $size, string $ext, bool $isNamedSprite = false): array {
		$url = $this->getMapTilerSpriteUrl($name, $size, $ext, $isNamedSprite);
		$response = $this->client->get($url, $this->getVectorProxyRequestOptions());
		$body = $response->getBody();
		$headers = $response->getHeaders();
		return [
			'body' => $body,
			'headers' => $headers,
		];
	}

	/**
	 * Sprites are referenced either by map id (https://api.maptiler.com/maps/{mapId}/sprite.json)
	 * or by sprite uuid (https://api.maptiler.com/sprites/{uuid}/sprite.json)
	 * depending on the MapTiler style.
	 *
	 * @param string $name Map id or sprite uuid
	 * @param string $size
	 * @param string $ext
	 * @param bool $isNamedSprite True when the sprite is referenced by uuid
	 * @return string
	 */
	private function getMapTilerSpriteUrl(string $name, string $size, string $ext, bool $isNamedSprite): string {
		$base = $isNamedSprite
			? 'https://api.maptiler.com/sprites/' . $name . '/sprite'
			: 'https://api.maptiler.com/maps/' . $name . '/sprite';
		return $base . $size . '.' . $ext;
	}

	/**
	 * @param string $name
	 * @return array
	 * @throws Exception
	 */
	public function getMapTilerResource(string $name): array {
		$url = 'https://api.maptiler.com/resources/' . $name;
		$response = $this->client->get($url, $this->getVectorProxyRequestOptions());
		$body = $response->getBody();
		$headers = $response->getHeaders();
		return [
			'body' => $body,
			'headers' => $headers,
		];
	}

	private const OPENFREEMAP_HOST = 'https://tiles.openfreemap.org';

	/**
	 * @return string
	 */
	private function getOpenFreeMapProxyBase(): string {
		return $this->urlGenerator->linkToRouteAbsolute(Application::APP_ID . '.oldPage.index') . 'openfreemap';
	}

	/**
	 * @param string $path
	 * @return array [string $content, string $contentType]
	 * @throws Exception
	 */
	private function getOpenFreeMapResponse(string $path): array {
		$url = self::OPENFREEMAP_HOST . '/' . $path;
		$response = $this->client->get($url, $this->getVectorProxyRequestOptions());
		$body = $response->getBody();
		if (is_resource($body)) {
			$content = stream_get_contents($body);
			if ($content === false) {
				throw new Exception('No content');
			}
			$body = $content;
		}
		return [$body, $response->getHeader('content-type')];
	}

	/**
	 * @param string $style
	 * @return array
	 * @throws Exception
	 */
	public function getOpenFreeMapStyle(string $style): array {
		$content = $this->getOpenFreeMapResponse('styles/' . $style)[0];
		$replacementUrl = $this->getOpenFreeMapProxyBase();
		$styleJson = json_decode(str_replace(self::OPENFREEMAP_HOST, $replacementUrl, $content), true);
		foreach ($styleJson['layers'] as $i => $layer) {
			if (isset($layer['layout']) && is_array($layer['layout']) && empty($layer['layout'])) {
				$styleJson['layers'][$i]['layout'] = (object)[];
			}
		}
		return $styleJson;
	}

	/**
	 * Proxy any OpenFreeMap resource (fonts, sprites, tiles.json, tiles, ...).
	 * JSON responses have their upstream URLs rewritten to the proxy routes
	 * of this instance so the map client keeps using the proxy afterwards.
	 *
	 * @param string $path
	 * @return array
	 * @throws Exception
	 */
	public function getOpenFreeMapResource(string $path): array {
		[$body, $contentType] = $this->getOpenFreeMapResponse($path);
		if (str_starts_with(ltrim($body), '{') || str_starts_with(ltrim($body), '[')) {
			$body = str_replace(self::OPENFREEMAP_HOST, $this->getOpenFreeMapProxyBase(), $body);
		}
		return [
			'body' => $body,
			'content-type' => $contentType ?: 'application/octet-stream',
		];
	}

	/**
	 * Search items
	 *
	 * @param string $userId
	 * @param string $query
	 * @param string $format
	 * @param array $extraParams
	 * @param int $offset
	 * @param int $limit
	 * @return array request result
	 */
	public function searchLocation(string $userId, string $query, string $format = 'json', array $extraParams = [], int $offset = 0, int $limit = 5): array {
		// no pagination...
		$limitParam = $offset + $limit;
		$params = [
			'q' => $query,
			'format' => $format,
			'limit' => $limitParam,
		];
		foreach ($extraParams as $k => $v) {
			if ($v !== null) {
				$params[$k] = $v;
			}
		}
		$result = $this->request($userId, 'search', $params);
		if (!isset($result['error'])) {
			return array_slice($result, $offset, $limit);
		}
		return $result;
	}

	/**
	 * Make an HTTP request to the Osm API
	 *
	 * @param string|null $userId
	 * @param string $endPoint The path to reach in https://nominatim.openstreetmap.org
	 * @param array $params Query parameters (key/val pairs)
	 * @param string $method HTTP query method
	 * @param bool $rawResponse
	 * @return array decoded request result or error
	 */
	public function request(?string $userId, string $endPoint, array $params = [], string $method = 'GET', bool $rawResponse = false): array {
		try {
			$url = 'https://nominatim.openstreetmap.org/' . $endPoint;
			$options = [
				'headers' => [
					'User-Agent' => 'Nextcloud OpenStreetMap integration',
					//					'Authorization' => 'MediaBrowser Token="' . $token . '"',
					'Content-Type' => 'application/json',
				],
			];

			if (count($params) > 0) {
				if ($method === 'GET') {
					$paramsContent = http_build_query($params);
					$url .= '?' . $paramsContent;
				} else {
					$options['body'] = json_encode($params);
				}
			}

			if ($method === 'GET') {
				$response = $this->client->get($url, $options);
			} elseif ($method === 'POST') {
				$response = $this->client->post($url, $options);
			} elseif ($method === 'PUT') {
				$response = $this->client->put($url, $options);
			} elseif ($method === 'DELETE') {
				$response = $this->client->delete($url, $options);
			} else {
				return ['error' => $this->l10n->t('Bad HTTP method')];
			}
			$body = $response->getBody();
			$respCode = $response->getStatusCode();

			if ($respCode >= 400) {
				return ['error' => $this->l10n->t('Bad credentials')];
			} else {
				if ($rawResponse) {
					return [
						'body' => $body,
						'headers' => $response->getHeaders(),
					];
				} else {
					return json_decode($body, true) ?: [];
				}
			}
		} catch (ClientException|ServerException $e) {
			$responseBody = $e->getResponse()->getBody();
			$parsedResponseBody = json_decode($responseBody, true);
			if ($e->getResponse()->getStatusCode() === 404) {
				// Only log inaccessible github links as debug
				$this->logger->debug('Osm API error : ' . $e->getMessage(), ['response_body' => $parsedResponseBody, 'app' => Application::APP_ID]);
			} else {
				$this->logger->warning('Osm API error : ' . $e->getMessage(), ['response_body' => $parsedResponseBody, 'app' => Application::APP_ID]);
			}
			return [
				'error' => $e->getMessage(),
				'body' => $parsedResponseBody,
			];
		} catch (Exception|Throwable $e) {
			$this->logger->warning('Osm API error : ' . $e->getMessage(), ['app' => Application::APP_ID]);
			return ['error' => $e->getMessage()];
		}
	}
}
