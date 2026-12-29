<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Controller;

use OCA\PhoneTrack\Service\MapService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\DB\Exception;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

class MapController extends Controller {

	/**
	 * Maximum number of Nominatim searches per user and minute, the public
	 * OSM Nominatim server rate-limits by IP and will ban abusers.
	 */
	private const MAX_NOMINATIM_SEARCHES_PER_MINUTE = 30;

	public function __construct(
		$appName,
		IRequest $request,
		private MapService $mapService,
		private LoggerInterface $logger,
		ICacheFactory $cacheFactory,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
		$this->searchThrottleCache = $cacheFactory->createLocal('phonetrack_nominatim');
	}

	private ICache $searchThrottleCache;

	private function canSearchNominatim(): bool {
		$key = 'nominatim-' . ($this->userId ?? 'anon');
		$count = (int)$this->searchThrottleCache->get($key);
		if ($count >= self::MAX_NOMINATIM_SEARCHES_PER_MINUTE) {
			return false;
		}
		$this->searchThrottleCache->set($key, $count + 1, 60);
		return true;
	}

	/**
	 * @param string $service
	 * @param int $x
	 * @param int $y
	 * @param int $z
	 * @param string|null $s
	 * @return DataDisplayResponse
	 * @throws \Exception
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getRasterTile(string $service, int $x, int $y, int $z, ?string $s = null): DataDisplayResponse {
		try {
			$tileData = $this->mapService->getRasterTile($service, $x, $y, $z, $s);
			$response = new DataDisplayResponse($tileData['body'], headers: [
				'Content-Type' => $tileData['content-type'],
			]);
			$response->cacheFor(60 * 60 * 24);
			return $response;
		} catch (Exception|Throwable $e) {
			$this->logger->debug('Raster tile not found', ['exception' => $e]);
			return new DataDisplayResponse('not found', Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Proxy the terrain tile server as a tiles.json
	 *
	 * @return Response
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getTerrainTileJson(): Response {
		try {
			$response = new JSONResponse($this->mapService->getTerrainTileJson());
			$response->cacheFor(60 * 60);
			return $response;
		} catch (Exception|Throwable $e) {
			$this->logger->debug('Terrain tiles.json not found', ['exception' => $e]);
			return new JSONResponse(['exception' => 'not found'], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Proxy one terrain tile of the admin-defined terrain tile server
	 *
	 * @param int $z
	 * @param int $x
	 * @param int $y
	 * @return Response
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getTerrainTile(int $z, int $x, int $y): Response {
		try {
			$tileData = $this->mapService->getTerrainTile($z, $x, $y);
			$response = new DataDisplayResponse($tileData['body'], headers: [
				'Content-Type' => $tileData['content-type'],
			]);
			$response->cacheFor(60 * 60 * 24);
			return $response;
		} catch (Exception|Throwable $e) {
			$this->logger->debug('Terrain tile not found', ['exception' => $e]);
			return new DataDisplayResponse('not found', Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * @param string $version
	 * @param string|null $key
	 * @return Response
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getMapTilerStyle(string $version, ?string $key = null): Response {
		try {
			$response = new JSONResponse($this->mapService->getMapTilerStyle($version, $key));
			$response->cacheFor(60 * 60 * 24);
			return $response;
		} catch (Exception|Throwable $e) {
			$this->logger->debug('Style not found', ['exception' => $e]);
			return new JSONResponse(['exception' => 'not found'], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * @param string $fontstack
	 * @param string $range
	 * @param string|null $key
	 * @return Response
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getMapTilerFont(string $fontstack, string $range, ?string $key = null): Response {
		try {
			$fontData = $this->mapService->getMapTilerFont($fontstack, $range, $key);
			$response = new DataDisplayResponse($fontData['body'], headers: [
				'Content-Type' => $fontData['content-type'],
			]);
			$response->cacheFor(60 * 60 * 24);
			return $response;
		} catch (Exception|Throwable $e) {
			$this->logger->debug('Font not found', ['exception' => $e]);
			return new JSONResponse(['exception' => 'not found'], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * @param string $version
	 * @param string|null $key
	 * @return JSONResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getMapTilerTiles(string $version, ?string $key = null): JSONResponse {
		try {
			$response = new JSONResponse($this->mapService->getMapTilerTiles($version, $key));
			$response->cacheFor(60 * 60 * 24);
			return $response;
		} catch (Exception|Throwable $e) {
			$this->logger->debug('Tiles not found', ['exception' => $e]);
			return new JSONResponse(['exception' => 'not found'], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * @param array $headers
	 * @param string $defaultType
	 * @return string
	 */
	private function getContentTypeFromHeaders(array $headers, string $defaultType): string {
		if (isset($headers['Content-Type'])) {
			if (is_string($headers['Content-Type'])) {
				return $headers['Content-Type'];
			} elseif (is_array($headers['Content-Type'])
				&& count($headers['Content-Type']) > 0
				&& is_string($headers['Content-Type'][0])
			) {
				return $headers['Content-Type'][0];
			}
		}
		if (isset($headers['content-type'])) {
			if (is_string($headers['content-type'])) {
				return $headers['content-type'];
			} elseif (is_array($headers['content-type'])
				&& count($headers['content-type']) > 0
				&& is_string($headers['content-type'][0])
			) {
				return $headers['content-type'][0];
			}
		}
		return $defaultType;
	}

	/**
	 * @param string $version
	 * @param int $z
	 * @param int $x
	 * @param int $y
	 * @param string $ext
	 * @param string|null $key
	 * @return Response
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getMapTilerTile(string $version, int $z, int $x, int $y, string $ext, ?string $key = null): Response {
		try {
			$tileResponse = $this->mapService->getMapTilerTile($version, $x, $y, $z, $ext, $key);
			$response = new DataDisplayResponse(
				$tileResponse['body'],
				Http::STATUS_OK,
				['Content-Type' => $this->getContentTypeFromHeaders($tileResponse['headers'], 'image/jpeg')],
			);
			$response->cacheFor(60 * 60 * 24);
			return $response;
		} catch (Exception|Throwable $e) {
			$this->logger->debug('Tile not found', ['exception' => $e]);
			return new JSONResponse(['exception' => 'not found'], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * @param string $version
	 * @param int $z
	 * @param int $x
	 * @param int $y
	 * @param string|null $key
	 * @return Response
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getMapTilerTileNoExt(string $version, int $z, int $x, int $y, ?string $key = null): Response {
		return $this->getMapTilerTile($version, $z, $x, $y, '', $key);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getMapTilerSpriteNoSize(string $version, string $ext): Response {
		return $this->getMapTilerSprite($version, $ext);
	}

	/**
	 * @param string $version
	 * @param string $ext
	 * @param string $size
	 * @return Response
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getMapTilerSprite(string $version, string $ext, string $size = ''): Response {
		return $this->getSprite($version, $ext, $size, false);
	}

	/**
	 * @param string $name
	 * @param string $ext
	 * @return Response
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getMapTilerNamedSpriteNoSize(string $name, string $ext): Response {
		return $this->getMapTilerNamedSprite($name, $ext);
	}

	/**
	 * @param string $name
	 * @param string $ext
	 * @param string $size
	 * @return Response
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getMapTilerNamedSprite(string $name, string $ext, string $size = ''): Response {
		return $this->getSprite($name, $ext, $size, true);
	}

	/**
	 * @param string $name
	 * @param string $ext
	 * @param string $size
	 * @param bool $isNamedSprite
	 * @return Response
	 */
	private function getSprite(string $name, string $ext, string $size, bool $isNamedSprite): Response {
		try {
			if ($ext === 'json') {
				$sprite = $this->mapService->getMapTilerSpriteJson($name, $size, $isNamedSprite);
				$response = new JSONResponse($sprite);
			} else {
				$sprite = $this->mapService->getMapTilerSpriteImage($name, $size, $ext, $isNamedSprite);
				$response = new DataDisplayResponse(
					$sprite['body'],
					Http::STATUS_OK,
					['Content-Type' => $this->getContentTypeFromHeaders($sprite['headers'], 'image/png')],
				);
			}
			$response->cacheFor(60 * 60 * 24);
			return $response;
		} catch (Exception|Throwable $e) {
			$this->logger->debug('Sprite not found', ['exception' => $e]);
			return new JSONResponse(['exception' => 'not found'], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * @param string $name
	 * @return Response
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getMapTilerResource(string $name): Response {
		try {
			$resourceResponse = $this->mapService->getMapTilerResource($name);
			$response = new DataDisplayResponse(
				$resourceResponse['body'],
				Http::STATUS_OK,
				['Content-Type' => $this->getContentTypeFromHeaders($resourceResponse['headers'], 'image/png')],
			);
			$response->cacheFor(60 * 60 * 24);
			return $response;
		} catch (Exception|Throwable $e) {
			$this->logger->debug('Resource not found', ['exception' => $e]);
			return new JSONResponse(['exception' => 'not found'], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * @param string $style
	 * @return Response
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getOpenFreeMapStyle(string $style): Response {
		try {
			$response = new JSONResponse($this->mapService->getOpenFreeMapStyle($style));
			$response->cacheFor(60 * 60 * 24);
			return $response;
		} catch (Exception|Throwable $e) {
			$this->logger->debug('OpenFreeMap style not found', ['exception' => $e]);
			return new JSONResponse(['exception' => 'not found'], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Proxy fonts, sprites, tiles.json and tiles of OpenFreeMap
	 *
	 * @param string $path
	 * @return Response
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getOpenFreeMapResource(string $path): Response {
		try {
			$resource = $this->mapService->getOpenFreeMapResource($path);
			$response = new DataDisplayResponse($resource['body'], headers: [
				'Content-Type' => $resource['content-type'],
			]);
			$response->cacheFor(60 * 60 * 24);
			return $response;
		} catch (Exception|Throwable $e) {
			$this->logger->debug('OpenFreeMap resource not found', ['exception' => $e]);
			return new DataDisplayResponse('not found', Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * @param string $q
	 * @param string $rformat
	 * @param int|null $polygon_geojson
	 * @param int|null $addressdetails
	 * @param int|null $namedetails
	 * @param int|null $extratags
	 * @param int $limit
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function nominatimSearch(
		string $q, string $rformat = 'json', ?int $polygon_geojson = null, ?int $addressdetails = null,
		?int $namedetails = null, ?int $extratags = null, int $limit = 10,
	): DataResponse {
		if (!$this->canSearchNominatim()) {
			return new DataResponse(['error' => 'too many searches'], Http::STATUS_TOO_MANY_REQUESTS);
		}
		$extraParams = [
			'polygon_geojson' => $polygon_geojson,
			'addressdetails' => $addressdetails,
			'namedetails' => $namedetails,
			'extratags' => $extratags,
		];
		$searchResults = $this->mapService->searchLocation($this->userId, $q, $rformat, $extraParams, 0, $limit);
		if (isset($searchResults['error'])) {
			return new DataResponse('', Http::STATUS_BAD_REQUEST);
		}
		$response = new DataResponse($searchResults);
		$response->cacheFor(60 * 60 * 24, false, true);
		return $response;
	}
}
