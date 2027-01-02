<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Controller;

use OC\User\NoUserException;
use OCA\PhoneTrack\AppInfo\Application;
use OCA\PhoneTrack\Db\Device;
use OCA\PhoneTrack\Db\DeviceMapper;
use OCA\PhoneTrack\Db\Geofence;
use OCA\PhoneTrack\Db\GeofenceMapper;
use OCA\PhoneTrack\Db\PointMapper;
use OCA\PhoneTrack\Db\Proxim;
use OCA\PhoneTrack\Db\ProximMapper;
use OCA\PhoneTrack\Db\PublicShare;
use OCA\PhoneTrack\Db\PublicShareMapper;
use OCA\PhoneTrack\Db\SessionMapper;
use OCA\PhoneTrack\Db\Share;
use OCA\PhoneTrack\Db\ShareMapper;
use OCA\PhoneTrack\Db\TileServerMapper;
use OCA\PhoneTrack\Service\MapService;
use OCA\PhoneTrack\Service\SessionService;
use OCA\PhoneTrack\Service\ToolsService;
use OCA\PhoneTrack\Service\WebhookService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\DB\Exception;
use OCP\Files\InvalidPathException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;
use stdClass;

class PageController extends Controller {

	private const DEFAULT_REFRESH_DURATION = 125;
	private const MAX_REFRESH_DURATION = 86400;

	public function __construct(
		string $appName,
		IRequest $request,
		private LoggerInterface $logger,
		private IL10N $l10n,
		private SessionMapper $sessionMapper,
		private SessionService $sessionService,
		private DeviceMapper $deviceMapper,
		private PublicShareMapper $publicShareMapper,
		private ShareMapper $shareMapper,
		private GeofenceMapper $geofenceMapper,
		private ProximMapper $proximMapper,
		private PointMapper $pointMapper,
		private IInitialState $initialStateService,
		private IAppConfig $appConfig,
		private IUserManager $userManager,
		private ToolsService $toolsService,
		private MapService $mapService,
		private TileServerMapper $tileServerMapper,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse {
		$settings = $this->toolsService->getOptionsValues($this->userId);
		$adminMaptilerApiKey = $this->appConfig->getValueString(Application::APP_ID, 'maptiler_api_key', lazy: true);
		$maptilerApiKey = $this->toolsService->getEncryptedUserValue($this->userId, 'maptiler_api_key');
		$adminProxyOsm = $this->appConfig->getValueString(Application::APP_ID, 'proxy_osm', '1', lazy: true) === '1';
		if ($maptilerApiKey === '') {
			// when tiles are proxied, the admin key is used server-side
			// and must not be sent to the browser
			$maptilerApiKey = $adminProxyOsm ? '' : $adminMaptilerApiKey;
		}
		$settings['maptiler_api_key'] = $maptilerApiKey;
		$settings['has_maptiler_api_key'] = $maptilerApiKey !== ''
			|| ($adminProxyOsm && $adminMaptilerApiKey !== '');

		$adminProxyOsm = $this->appConfig->getValueString(Application::APP_ID, 'proxy_osm', '1', lazy: true) === '1';
		// the terrain tile server URL may contain credentials:
		// only expose it to the client when it is not proxied through Nextcloud
		$terrainTileServer = $this->appConfig->getValueString(Application::APP_ID, 'terrain_tile_server', lazy: true);
		if ($adminProxyOsm) {
			$settings['terrain_tile_server_proxied'] = $terrainTileServer !== '';
		} else {
			$settings['terrain_tile_server'] = $terrainTileServer;
		}
		$settings['proxy_osm'] = $adminProxyOsm;

		$settings['app_version'] = $this->appConfig->getValueString(Application::APP_ID, 'installed_version');

		$settings = $this->getDefaultSettings($settings);

		$settings['refresh_duration'] = isset($settings['refresh_duration'])
			? (int)$settings['refresh_duration']
			: 125;

		if (isset($settings['timestampmin']) && $settings['timestampmin'] !== '') {
			$settings['timestampmin'] = (int)$settings['timestampmin'];
		}

		if (isset($settings['timestampmax']) && $settings['timestampmax'] !== '') {
			$settings['timestampmax'] = (int)$settings['timestampmax'];
		}

		if (isset($settings['autozoom'])) {
			if ($settings['autozoom'] === 'true') {
				$settings['autozoom'] = '1';
			} elseif ($settings['autozoom'] === 'false') {
				$settings['autozoom'] = '0';
			}
		}

		$sessions = $this->sessionService->getSessions2($this->userId);
		$sessionsById = [];
		foreach ($sessions as $session) {
			$sessionsById[$session['id']] = $session;
		}

		$userTileServers = $this->tileServerMapper->getTileServersOfUser($this->userId);
		$adminTileServers = $this->tileServerMapper->getTileServersOfUser(null);
		$extraTileServers = array_merge($userTileServers, $adminTileServers);
		$settings['extra_tile_servers'] = $extraTileServers;

		$state = [
			'sessions' => empty($sessionsById) ? new stdClass() : $sessionsById,
			'settings' => $settings,
		];
		$this->initialStateService->provideInitialState('phonetrack-state', $state);
		$response = new TemplateResponse(Application::APP_ID, 'mainVue');
		$csp = new ContentSecurityPolicy();
		$this->mapService->addPageCsp($csp, $extraTileServers);
		$response->setContentSecurityPolicy($csp);
		return $response;
	}

	private function getDefaultSettings(array $settings): array {
		// for vue reactive props, initialize missing ones that have an immediate effect on the UI
		if (!isset($settings['chart_zoom_shift_required'])) {
			$settings['chart_zoom_shift_required'] = '1';
		}
		if (!isset($settings['show_mouse_position_control'])) {
			$settings['show_mouse_position_control'] = '1';
		}
		if (!isset($settings['use_sky'])) {
			$settings['use_sky'] = '0';
		}
		if (!isset($settings['compact_mode'])) {
			$settings['compact_mode'] = '1';
		}
		if (!isset($settings['line_border'])) {
			$settings['line_border'] = '1';
		}
		if (!isset($settings['draggable_points'])) {
			$settings['draggable_points'] = '1';
		}
		if (!isset($settings['nav_show_hovered_session_bounds'])) {
			$settings['nav_show_hovered_session_bounds'] = '0';
		}
		return $settings;
	}

	/**
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function getSessions(): DataResponse {
		$sessions = $this->sessionService->getSessions2($this->userId);
		$sessionsById = [];
		foreach ($sessions as $session) {
			$sessionsById[$session['id']] = $session;
		}
		return new DataResponse(empty($sessionsById) ? new stdClass() : $sessionsById);
	}

	/**
	 * @param string $name
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function createSession(string $name): DataResponse {
		try {
			$newSession = $this->sessionService->createSession($this->userId, $name);
			return new DataResponse($this->sessionService->serializeSession($newSession));
		} catch (\Exception $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param string $path
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function importSession(string $path): DataResponse {
		try {
			$newSession = $this->sessionService->importSession($this->userId, $path);
			return new DataResponse($this->sessionService->serializeSession($newSession));
		} catch (\Exception|\Throwable $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $sessionId
	 * @return DataResponse
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	#[NoAdminRequired]
	public function deleteSession(int $sessionId): DataResponse {
		// get session to check permission
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['error' => 'session_not_found'], Http::STATUS_BAD_REQUEST);
		}
		$this->sessionService->deleteSession($session);
		return new DataResponse([]);
	}

	/**
	 * @param int $sessionId
	 * @param bool|null $enabled
	 * @param bool|null $locked
	 * @param bool|null $public
	 * @param string|null $name
	 * @param string|null $autoexport
	 * @param string|null $autopurge
	 * @return DataResponse
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	#[NoAdminRequired]
	public function updateSession(
		int $sessionId, ?bool $enabled = null, ?bool $locked = null, ?bool $public = null,
		?string $name = null, ?string $autoexport = null, ?string $autopurge = null,
	): DataResponse {
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}
		if ($enabled !== null) {
			$session->setEnabled($enabled ? 1 : 0);
		}
		if ($locked !== null) {
			$session->setLocked($locked ? 1 : 0);
		}
		if ($public !== null) {
			$session->setPublic($public ? 1 : 0);
		}
		if ($name !== null) {
			$session->setName($name);
		}
		if ($autoexport !== null) {
			$session->setAutoexport($autoexport);
		}
		if ($autopurge !== null) {
			$session->setAutopurge($autopurge);
		}
		$this->sessionMapper->update($session);
		return new DataResponse($session);
	}

	/**
	 * @param int $sessionId
	 * @param string $type 'token' or 'publicviewtoken'
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function rotateSessionToken(int $sessionId, string $type = 'token'): DataResponse {
		if ($type !== 'token' && $type !== 'publicviewtoken') {
			return new DataResponse(['error' => 'invalid_type'], Http::STATUS_BAD_REQUEST);
		}
		try {
			$session = $type === 'token'
				? $this->sessionService->rotateSessionToken($sessionId, $this->userId)
				: $this->sessionService->rotatePublicViewToken($sessionId, $this->userId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse($session);
	}

	/**
	 * @param int $sessionId
	 * @param int $deviceId
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function rotateDeviceToken(int $sessionId, int $deviceId): DataResponse {
		try {
			$device = $this->sessionService->rotateDeviceToken($sessionId, $deviceId, $this->userId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse($device);
	}

	/**
	 * @param int $sessionId
	 * @param int $pubShareId
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function rotatePublicShareToken(int $sessionId, int $pubShareId): DataResponse {
		try {
			$publicShare = $this->sessionService->rotatePublicShareToken($sessionId, $pubShareId, $this->userId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse($publicShare);
	}

	/**
	 * @param int $sessionId
	 * @param int $shareId
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function rotateShareToken(int $sessionId, int $shareId): DataResponse {
		try {
			$share = $this->sessionService->rotateShareToken($sessionId, $shareId, $this->userId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse($share);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function downloadSession(int $sessionId, ?bool $useNewUiFilters = null): StreamTraversableResponse|TemplateResponse {
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException $e) {
			// return new DataResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
			$response = new TemplateResponse(
				'core',
				'404',
				[],
				// ['content' => 'Session not found'],
				TemplateResponse::RENDER_AS_ERROR,
			);
			$response->setStatus(Http::STATUS_NOT_FOUND);
			return $response;
		}
		$chunks = $this->sessionService->getSessionGpxData($session, $this->userId, $useNewUiFilters === true);
		// TODO use OCP\AppFramework\Http\StreamTraversableResponse when phonetrack min supported NC version becomes 33
		// OCA\PhoneTrack\Controller\StreamTraversableResponse is a copy of OCP\AppFramework\Http\StreamTraversableResponse
		return new StreamTraversableResponse($chunks, Http::STATUS_OK, [
			'Content-Type' => 'application/gpx+xml',
			'Content-Disposition' => 'attachment; filename="' . $session->getName() . '.gpx"',
		]);
	}

	/**
	 * @param int $sessionId
	 * @param int $deviceId
	 * @param string $target
	 * @return DataResponse
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 * @throws InvalidPathException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws LockedException
	 * @throws NoUserException
	 */
	#[NoAdminRequired]
	public function exportDevice(int $sessionId, int $deviceId, string $target, ?bool $useNewUiFilters = null): DataResponse {
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}
		try {
			$device = $this->deviceMapper->getBySessionIdAndDeviceId($session->getId(), $deviceId);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}
		if (str_contains($target, '..')) {
			return new DataResponse(['error' => 'invalid_path'], Http::STATUS_BAD_REQUEST);
		}
		$filters = ($useNewUiFilters === true)
			? $this->sessionService->getCurrentFiltersNewUi($this->userId)
			: null;
		$exportPath = $this->sessionService->exportDevice($device, $this->userId, $target, $filters);
		return new DataResponse(['export_path' => $exportPath]);
	}

	/**
	 * @param int $sessionId
	 * @param int $deviceId
	 * @return DataResponse
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	#[NoAdminRequired]
	public function deleteDevice(int $sessionId, int $deviceId): DataResponse {
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}
		$device = $this->deviceMapper->getBySessionIdAndDeviceId($session->getId(), $deviceId);
		$this->pointMapper->deleteByDeviceId($deviceId);
		$this->geofenceMapper->deleteByDeviceId($deviceId);
		$this->proximMapper->deleteByDeviceId($deviceId);
		$this->deviceMapper->delete($device);
		return new DataResponse([]);
	}

	/**
	 * @param int $sessionId
	 * @param int $deviceId
	 * @param bool|null $enabled
	 * @param int|null $colorCriteria
	 * @param string|null $color
	 * @param string|null $alias
	 * @param string|null $name
	 * @param string|null $shape
	 * @param int|null $session_id
	 * @param string|null $nametoken
	 * @param bool|null $lineEnabled
	 * @param bool|null $autoZoom
	 * @return DataResponse
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	#[NoAdminRequired]
	public function updateDevice(int $sessionId, int $deviceId,
		?bool $enabled = null, ?int $colorCriteria = null, ?string $color = null,
		?string $alias = null, ?string $name = null, ?string $shape = null,
		?int $session_id = null, ?string $nametoken = null, ?bool $lineEnabled = null, ?bool $autoZoom = null,
	): DataResponse {
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}
		$device = $this->deviceMapper->getBySessionIdAndDeviceId($session->getId(), $deviceId);
		if ($enabled !== null) {
			$device->setEnabled($enabled ? 1 : 0);
		}
		if ($colorCriteria !== null) {
			$device->setColorCriteria($colorCriteria);
		}
		if ($color !== null) {
			if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $color) !== 1) {
				return new DataResponse(['error' => 'invalid_color'], Http::STATUS_BAD_REQUEST);
			}
			$device->setColor($color);
		}
		if ($alias !== null) {
			$device->setAlias($alias);
		}
		if ($name !== null) {
			$device->setName($name);
		}
		if ($shape !== null) {
			if (preg_match('/^[rst]?$/', $shape) !== 1) {
				return new DataResponse(['error' => 'invalid_shape'], Http::STATUS_BAD_REQUEST);
			}
			$device->setShape($shape);
		}
		if ($session_id !== null) {
			try {
				$newSession = $this->sessionMapper->getUserSessionById($this->userId, $session_id);
				$device->setSessionId($newSession->getId());
				$device->setSessionToken($newSession->getToken());
			} catch (DoesNotExistException $e) {
			}
		}
		if ($nametoken !== null) {
			$device->setNametoken($nametoken === '' ? null : $nametoken);
		}
		if ($lineEnabled !== null) {
			$device->setLineEnabled($lineEnabled ? 1 : 0);
		}
		if ($autoZoom !== null) {
			$device->setAutoZoom($autoZoom ? 1 : 0);
		}
		$this->deviceMapper->update($device);
		return new DataResponse($device);
	}

	/**
	 * @param int $sessionId
	 * @param int $deviceId
	 * @param int $maxPoints
	 * @param int|null $minTimestamp
	 * @param int|null $maxTimestamp
	 * @param bool $combine
	 * @return DataResponse
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	#[NoAdminRequired]
	public function getDevicePoints(
		int $sessionId, int $deviceId, int $maxPoints = 1000, ?int $minTimestamp = null, ?int $maxTimestamp = null,
		bool $combine = false,
	): DataResponse {
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException $e) {
			// look for user shares
			try {
				$share = $this->shareMapper->findBySessionIdAndUser($this->userId, $sessionId);
				$session = $this->sessionMapper->find($share->getSessionId());
			} catch (DoesNotExistException $e) {
				return new DataResponse(['error' => 'session_not_found'], Http::STATUS_NOT_FOUND);
			}
		}
		try {
			$device = $this->deviceMapper->getBySessionIdAndDeviceId($session->getId(), $deviceId);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['error' => 'device_not_found'], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse(
			$combine
				? $this->sessionService->getDevicePointsCombined($device->getId(), $minTimestamp, $maxTimestamp, $maxPoints)
				: $this->pointMapper->getDevicePoints($deviceId, $minTimestamp, $maxTimestamp, $maxPoints)
		);
	}

	/**
	 * @param int $sessionId
	 * @param int $deviceId
	 * @param int $pointId
	 * @return DataResponse
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	#[NoAdminRequired]
	public function deletePoint(int $sessionId, int $deviceId, int $pointId): DataResponse {
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['error' => 'session_not_found'], Http::STATUS_NOT_FOUND);
		}
		try {
			$device = $this->deviceMapper->getBySessionIdAndDeviceId($session->getId(), $deviceId);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['error' => 'device_not_found'], Http::STATUS_NOT_FOUND);
		}
		try {
			$point = $this->pointMapper->getDevicePoint($deviceId, $pointId);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['error' => 'point_not_found'], Http::STATUS_NOT_FOUND);
		}
		$this->pointMapper->delete($point);
		return new DataResponse([]);
	}

	/**
	 * @param int $sessionId
	 * @param int $deviceId
	 * @param int $pointId
	 * @param float|null $lat
	 * @param float|null $lon
	 * @param string|null $useragent
	 * @param float|string|null $altitude
	 * @param float|string|null $accuracy
	 * @param float|string|null $speed
	 * @param float|string|null $batterylevel
	 * @param float|string|null $bearing
	 * @param int|string|null $satellites
	 * @return DataResponse
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	#[NoAdminRequired]
	public function updatePoint(
		int $sessionId, int $deviceId, int $pointId,
		?float $lat = null, ?float $lon = null, ?string $useragent = null, ?int $timestamp = null,
		float|string|null $altitude = null, float|string|null $accuracy = null, float|string|null $speed = null,
		float|string|null $batterylevel = null, float|string|null $bearing = null, int|string|null $satellites = null,
	): DataResponse {
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['error' => 'session_not_found'], Http::STATUS_NOT_FOUND);
		}
		try {
			$device = $this->deviceMapper->getBySessionIdAndDeviceId($session->getId(), $deviceId);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['error' => 'device_not_found'], Http::STATUS_NOT_FOUND);
		}
		try {
			$point = $this->pointMapper->getDevicePoint($device->getId(), $pointId);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['error' => 'point_not_found'], Http::STATUS_NOT_FOUND);
		}
		if ($lat !== null && $lon !== null) {
			$point->setLat($lat);
			$point->setLon($lon);
		}
		if ($useragent !== null) {
			$point->setUseragent($useragent);
		}
		if ($timestamp !== null) {
			$point->setTimestamp($timestamp);
		}
		if ($altitude !== null) {
			$point->setAltitude($altitude === '' ? null : $altitude);
		}
		if ($accuracy !== null) {
			$point->setAccuracy($accuracy === '' ? null : $accuracy);
		}
		if ($speed !== null) {
			$point->setSpeed($speed === '' ? null : $speed);
		}
		if ($batterylevel !== null) {
			$point->setBatterylevel($batterylevel === '' ? null : $batterylevel);
		}
		if ($bearing !== null) {
			$point->setBearing($bearing === '' ? null : $bearing);
		}
		if ($satellites !== null) {
			$point->setSatellites($satellites === '' ? null : $satellites);
		}
		return new DataResponse($this->pointMapper->update($point));
	}

	/**
	 * @param int $sessionId
	 * @param string $deviceName
	 * @return DataResponse
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	#[NoAdminRequired]
	public function addDeviceReservation(int $sessionId, string $deviceName): DataResponse {
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}

		try {
			$device = $this->deviceMapper->getByName($session->getToken(), $deviceName);
			if ($device->getNametoken() !== null && $device->getNametoken() !== '') {
				return new DataResponse(['error' => 'already_reserved'], Http::STATUS_CONFLICT);
			}
			$nameToken = $this->sessionService->generateToken();
			$device->setNametoken($nameToken);
			$device = $this->deviceMapper->update($device);
			return new DataResponse($device);
		} catch (DoesNotExistException $e) {
			// create
			$device = new Device();
			$device->setSessionId($session->getId());
			$device->setSessionToken($session->getToken());
			$nameToken = $this->sessionService->generateToken();
			$device->setNametoken($nameToken);
			$device->setName($deviceName);
			$device->setEnabled(0);
			$device->setColorCriteria(0);
			$device = $this->deviceMapper->insert($device);
			return new DataResponse($device);
		} catch (MultipleObjectsReturnedException|\Exception $e) {
			$this->logger->warning('Impossible to reserve name', ['exception' => $e]);
			return new DataResponse(['error' => 'unknown', 'exception' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $sessionId
	 * @return DataResponse
	 * @throws Exception
	 */
	#[NoAdminRequired]
	public function createPublicShare(int $sessionId): DataResponse {
		// check if session exists
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'session_not_found'], Http::STATUS_NOT_FOUND);
		}

		// determine token
		$shareToken = $this->sessionService->generateToken();

		$filters = $this->toolsService->getUserFilter($this->userId);

		$newPublicShare = new PublicShare();
		$newPublicShare->setSessionId($session->getId());
		$newPublicShare->setSessionToken($session->getToken());
		$newPublicShare->setSharetoken($shareToken);
		$newPublicShare->setLastposonly(0);
		$newPublicShare->setGeofencify(0);
		$newPublicShare->setFilters(json_encode($filters));
		$newPublicShare->setRefreshDuration($this->getPublicShareDefaultRefreshDuration());
		$newPublicShare = $this->publicShareMapper->insert($newPublicShare);
		return new DataResponse($newPublicShare->jsonSerialize());
	}

	/**
	 * The refresh interval a new share link starts with is the one the owner
	 * currently uses; 0 (owner disabled their own auto refresh) would disable
	 * the loop for every visitor, so fall back to the default in that case.
	 */
	private function getPublicShareDefaultRefreshDuration(): int {
		$settings = $this->toolsService->getOptionsValues($this->userId);
		$refreshDuration = isset($settings['refresh_duration'])
			? (int)$settings['refresh_duration']
			: self::DEFAULT_REFRESH_DURATION;
		if ($refreshDuration < 1 || $refreshDuration > self::MAX_REFRESH_DURATION) {
			$refreshDuration = self::DEFAULT_REFRESH_DURATION;
		}
		return $refreshDuration;
	}

	/**
	 * @param int $sessionId
	 * @param int $pubShareId
	 * @param string|null $label
	 * @param string|null $filters
	 * @param string|null $devicename
	 * @param bool|null $lastposonly
	 * @param bool|null $geofencify
	 * @param int|null $refreshDuration auto-refresh interval in seconds, 0 disables the loop
	 * @return DataResponse
	 * @throws Exception
	 */
	#[NoAdminRequired]
	public function updatePublicShare(int $sessionId, int $pubShareId,
		?string $label = null, ?string $filters = null, ?string $devicename = null,
		?bool $lastposonly = null, ?bool $geofencify = null, ?int $refreshDuration = null,
	): DataResponse {
		// check if session exists
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'session_not_found'], Http::STATUS_NOT_FOUND);
		}

		// get pub share
		$publicShare = $this->publicShareMapper->findByIdAndSessionToken($pubShareId, $session->getToken());
		if ($label !== null) {
			$publicShare->setLabel($label === '' ? null : $label);
		}
		if ($filters !== null) {
			$publicShare->setFilters($filters);
		}
		if ($devicename !== null) {
			$publicShare->setDevicename($devicename === '' ? null : $devicename);
		}
		if ($lastposonly !== null) {
			$publicShare->setLastposonly($lastposonly ? 1 : 0);
		}
		if ($geofencify !== null) {
			$publicShare->setGeofencify($geofencify ? 1 : 0);
		}
		if ($refreshDuration !== null) {
			if ($refreshDuration < 0 || $refreshDuration > self::MAX_REFRESH_DURATION) {
				return new DataResponse(['error' => 'invalid_refresh_duration'], Http::STATUS_BAD_REQUEST);
			}
			$publicShare->setRefreshDuration($refreshDuration);
		}
		$updatedPublicShare = $this->publicShareMapper->update($publicShare);
		return new DataResponse($updatedPublicShare);
	}

	/**
	 * @param int $sessionId
	 * @param int $pubShareId
	 * @return DataResponse
	 * @throws Exception
	 */
	#[NoAdminRequired]
	public function deletePublicShare(int $sessionId, int $pubShareId): DataResponse {
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}
		$publicShare = $this->publicShareMapper->findByIdAndSessionToken($pubShareId, $session->getToken());
		$this->publicShareMapper->delete($publicShare);
		return new DataResponse([]);
	}

	/**
	 * @param int $sessionId
	 * @param string $userId
	 * @return DataResponse
	 * @throws Exception
	 */
	#[NoAdminRequired]
	public function createShare(int $sessionId, string $userId): DataResponse {
		// check if session exists
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'session_not_found'], Http::STATUS_NOT_FOUND);
		}

		// check if already shared
		try {
			$share = $this->shareMapper->findBySessionTokenAndUser($userId, $session->getToken());
		} catch (DoesNotExistException) {
		}

		$shareToken = $this->sessionService->generateToken();

		$newShare = new Share();
		$newShare->setSessionId($session->getId());
		$newShare->setSessionToken($session->getToken());
		$newShare->setSharetoken($shareToken);
		$newShare->setUsername($userId);
		$newShare = $this->shareMapper->insert($newShare);
		$jsonNewShare = $newShare->jsonSerialize();
		$jsonNewShare['type'] = 'u';
		$user = $this->userManager->get($userId);
		if ($user !== null) {
			$jsonNewShare['display_name'] = $user->getDisplayName();
		} else {
			$this->shareMapper->delete($newShare);
			return new DataResponse(['error' => 'user_not_found'], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse($jsonNewShare);
	}

	/**
	 * @param int $sessionId
	 * @param int $shareId
	 * @return DataResponse
	 * @throws Exception
	 */
	#[NoAdminRequired]
	public function deleteShare(int $sessionId, int $shareId): DataResponse {
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}
		$share = $this->shareMapper->findByIdAndSessionToken($shareId, $session->getToken());
		$this->shareMapper->delete($share);
		return new DataResponse([]);
	}

	/**
	 * @param string $fileName
	 * @param string $color
	 * @return NotFoundResponse|DataDisplayResponse
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getSvgFromApp(string $fileName, string $color = 'ffffff') {
		try {
			$svg = $this->toolsService->getSvgFromApp($fileName, $color);
		} catch (\Exception $e) {
			return new NotFoundResponse();
		}

		$response = new DataDisplayResponse($svg, Http::STATUS_OK, ['Content-Type' => 'image/svg+xml']);
		$response->cacheFor(31536000);
		return $response;
	}

	#[NoAdminRequired]
	public function createGeofence(
		int $sessionId, int $deviceId, string $name,
		float $latmin, float $latmax, float $lonmin, float $lonmax,
		?string $urlenter, ?string $urlleave, int $urlenterpost, int $urlleavepost,
		int $sendemail, ?string $emailaddr, int $sendnotif,
	): DataResponse {
		if (($urlenter !== null && $urlenter !== '' && !WebhookService::isValidUrl($urlenter))
			|| ($urlleave !== null && $urlleave !== '' && !WebhookService::isValidUrl($urlleave))) {
			return new DataResponse(['error' => 'invalid_url'], Http::STATUS_BAD_REQUEST);
		}
		if (!ToolsService::isValidEmailList($emailaddr)) {
			return new DataResponse(['error' => 'invalid_email'], Http::STATUS_BAD_REQUEST);
		}
		// check if session exists
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'session_not_found'], Http::STATUS_NOT_FOUND);
		}

		$device = $this->deviceMapper->getBySessionIdAndDeviceId($session->getId(), $deviceId);

		if ($this->geofenceMapper->countByDeviceId($device->getId()) >= GeofenceMapper::MAX_PER_DEVICE) {
			return new DataResponse(['error' => 'too_many_geofences'], Http::STATUS_BAD_REQUEST);
		}

		$geofence = new Geofence();
		$geofence->setDeviceid($device->getId());
		$geofence->setName($name);
		$geofence->setLatmin($latmin);
		$geofence->setLatmax($latmax);
		$geofence->setLonmin($lonmin);
		$geofence->setLonmax($lonmax);
		$geofence->setUrlenter($urlenter);
		$geofence->setUrlleave($urlleave);
		$geofence->setUrlenterpost($urlenterpost);
		$geofence->setUrlleavepost($urlleavepost);
		$geofence->setSendemail($sendemail);
		$geofence->setEmailaddr($emailaddr);
		$geofence->setSendnotif($sendnotif);
		$insertedGeofence = $this->geofenceMapper->insert($geofence);
		return new DataResponse($insertedGeofence->jsonSerialize());
	}

	#[NoAdminRequired]
	public function updateGeofence(
		int $sessionId, int $deviceId, int $geofenceId, ?string $name = null,
		?float $latmin = null, ?float $latmax = null, ?float $lonmin = null, ?float $lonmax = null,
		?string $urlenter = null, ?string $urlleave = null, ?int $urlenterpost = null, ?int $urlleavepost = null,
		?int $sendemail = null, ?string $emailaddr = null, ?int $sendnotif = null,
	): DataResponse {
		if (($urlenter !== null && $urlenter !== '' && !WebhookService::isValidUrl($urlenter))
			|| ($urlleave !== null && $urlleave !== '' && !WebhookService::isValidUrl($urlleave))) {
			return new DataResponse(['error' => 'invalid_url'], Http::STATUS_BAD_REQUEST);
		}
		if (!ToolsService::isValidEmailList($emailaddr)) {
			return new DataResponse(['error' => 'invalid_email'], Http::STATUS_BAD_REQUEST);
		}
		// check if session exists
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'session_not_found'], Http::STATUS_NOT_FOUND);
		}

		$geofence = $this->geofenceMapper->find($geofenceId);
		if ($deviceId !== $geofence->getDeviceid()) {
			return new DataResponse(['error' => 'device_not_found'], Http::STATUS_NOT_FOUND);
		}
		try {
			$device = $this->deviceMapper->getBySessionIdAndDeviceId($session->getId(), $geofence->getDeviceid());
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'device_not_found'], Http::STATUS_NOT_FOUND);
		}

		if ($name !== null) {
			$geofence->setName($name);
		}
		if ($latmin !== null) {
			$geofence->setLatmin($latmin);
		}
		if ($latmax !== null) {
			$geofence->setLatmax($latmax);
		}
		if ($lonmin !== null) {
			$geofence->setLonmin($lonmin);
		}
		if ($lonmax !== null) {
			$geofence->setLonmax($lonmax);
		}
		if ($urlenter !== null) {
			$geofence->setUrlenter($urlenter === '' ? null : $urlenter);
		}
		if ($urlleave !== null) {
			$geofence->setUrlleave($urlleave === '' ? null : $urlleave);
		}
		if ($urlenterpost !== null) {
			$geofence->setUrlenterpost($urlenterpost);
		}
		if ($urlleavepost !== null) {
			$geofence->setUrlleavepost($urlleavepost);
		}
		if ($sendemail !== null) {
			$geofence->setSendemail($sendemail);
		}
		if ($emailaddr !== null) {
			$geofence->setEmailaddr($emailaddr === '' ? null : $emailaddr);
		}
		if ($sendnotif !== null) {
			$geofence->setSendnotif($sendnotif);
		}
		$updatedGeofence = $this->geofenceMapper->update($geofence);
		return new DataResponse($updatedGeofence->jsonSerialize());
	}

	#[NoAdminRequired]
	public function deleteGeofence(int $sessionId, int $deviceId, int $geofenceId): DataResponse {
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'session_not_found'], Http::STATUS_NOT_FOUND);
		}
		$geofence = $this->geofenceMapper->find($geofenceId);
		if ($deviceId !== $geofence->getDeviceid()) {
			return new DataResponse(['error' => 'device_not_found'], Http::STATUS_NOT_FOUND);
		}
		try {
			$device = $this->deviceMapper->getBySessionIdAndDeviceId($session->getId(), $geofence->getDeviceid());
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'device_not_found'], Http::STATUS_NOT_FOUND);
		}
		$this->geofenceMapper->delete($geofence);
		return new DataResponse([]);
	}

	#[NoAdminRequired]
	public function createProxim(
		int $sessionId1, int $deviceId1, int $sessionid2, int $deviceid2,
		int $lowlimit, int $highlimit,
		?string $urlclose, ?string $urlfar, int $urlclosepost, int $urlfarpost,
		int $sendemail, ?string $emailaddr, int $sendnotif,
	): DataResponse {
		if (($urlclose !== null && $urlclose !== '' && !WebhookService::isValidUrl($urlclose))
			|| ($urlfar !== null && $urlfar !== '' && !WebhookService::isValidUrl($urlfar))) {
			return new DataResponse(['error' => 'invalid_url'], Http::STATUS_BAD_REQUEST);
		}
		if (!ToolsService::isValidEmailList($emailaddr)) {
			return new DataResponse(['error' => 'invalid_email'], Http::STATUS_BAD_REQUEST);
		}
		// check if session exists
		try {
			$session1 = $this->sessionMapper->getUserSessionById($this->userId, $sessionId1);
			$session2 = $this->sessionMapper->getUserSessionById($this->userId, $sessionid2);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'session_not_found'], Http::STATUS_NOT_FOUND);
		}

		$device1 = $this->deviceMapper->getBySessionIdAndDeviceId($session1->getId(), $deviceId1);
		$device2 = $this->deviceMapper->getBySessionIdAndDeviceId($session2->getId(), $deviceid2);

		if ($this->proximMapper->countByDeviceId1($device1->getId()) >= ProximMapper::MAX_PER_DEVICE) {
			return new DataResponse(['error' => 'too_many_proxims'], Http::STATUS_BAD_REQUEST);
		}

		$proxim = new Proxim();
		$proxim->setDeviceid1($deviceId1);
		$proxim->setDeviceid2($deviceid2);
		$proxim->setLowlimit($lowlimit);
		$proxim->setHighlimit($highlimit);
		$proxim->setUrlclose($urlclose);
		$proxim->setUrlfar($urlfar);
		$proxim->setUrlclosepost($urlclosepost);
		$proxim->setUrlfarpost($urlfarpost);
		$proxim->setSendemail($sendemail);
		$proxim->setEmailaddr($emailaddr);
		$proxim->setSendnotif($sendnotif);
		$insertedProxim = $this->proximMapper->insert($proxim);
		return new DataResponse($insertedProxim->jsonSerialize());
	}

	#[NoAdminRequired]
	public function updateProxim(
		int $sessionId1, int $deviceId1, int $proximId, ?int $sessionid2 = null, ?int $deviceid2 = null,
		?int $lowlimit = null, ?int $highlimit = null,
		?string $urlclose = null, ?string $urlfar = null, ?int $urlclosepost = null, ?int $urlfarpost = null,
		?int $sendemail = null, ?string $emailaddr = null, ?int $sendnotif = null,
	): DataResponse {
		if (($urlclose !== null && $urlclose !== '' && !WebhookService::isValidUrl($urlclose))
			|| ($urlfar !== null && $urlfar !== '' && !WebhookService::isValidUrl($urlfar))) {
			return new DataResponse(['error' => 'invalid_url'], Http::STATUS_BAD_REQUEST);
		}
		if (!ToolsService::isValidEmailList($emailaddr)) {
			return new DataResponse(['error' => 'invalid_email'], Http::STATUS_BAD_REQUEST);
		}
		// check if session exists
		try {
			$session1 = $this->sessionMapper->getUserSessionById($this->userId, $sessionId1);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'session_not_found'], Http::STATUS_NOT_FOUND);
		}

		$proxim = $this->proximMapper->find($proximId);
		if ($deviceId1 !== $proxim->getDeviceid1()) {
			return new DataResponse(['error' => 'device_not_found'], Http::STATUS_NOT_FOUND);
		}
		try {
			$device1 = $this->deviceMapper->getBySessionIdAndDeviceId($session1->getId(), $proxim->getDeviceid1());
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'device_not_found'], Http::STATUS_NOT_FOUND);
		}
		// check that device2 is in a session owned by the user
		if ($deviceid2 !== null && $sessionid2 !== null) {
			try {
				$session2 = $this->sessionMapper->getUserSessionById($this->userId, $sessionid2);
				$device2 = $this->deviceMapper->getBySessionIdAndDeviceId($session2->getId(), $deviceid2);
				$proxim->setDeviceid2($device2->getId());
			} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
				return new DataResponse(['error' => 'device2_not_found'], Http::STATUS_NOT_FOUND);
			}
		}

		if ($lowlimit !== null) {
			$proxim->setLowlimit($lowlimit);
		}
		if ($highlimit !== null) {
			$proxim->setHighlimit($highlimit);
		}
		if ($urlclose !== null) {
			$proxim->setUrlclose($urlclose === '' ? null : $urlclose);
		}
		if ($urlfar !== null) {
			$proxim->setUrlfar($urlfar === '' ? null : $urlfar);
		}
		if ($urlclosepost !== null) {
			$proxim->setUrlclosepost($urlclosepost);
		}
		if ($urlfarpost !== null) {
			$proxim->setUrlfarpost($urlfarpost);
		}
		if ($sendemail !== null) {
			$proxim->setSendemail($sendemail);
		}
		if ($emailaddr !== null) {
			$proxim->setEmailaddr($emailaddr === '' ? null : $emailaddr);
		}
		if ($sendnotif !== null) {
			$proxim->setSendnotif($sendnotif);
		}
		$updatedProxim = $this->proximMapper->update($proxim);
		return new DataResponse($updatedProxim->jsonSerialize());
	}

	#[NoAdminRequired]
	public function deleteProxim(int $sessionId1, int $deviceId1, int $proximId): DataResponse {
		try {
			$session1 = $this->sessionMapper->getUserSessionById($this->userId, $sessionId1);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'session_not_found'], Http::STATUS_NOT_FOUND);
		}
		$proxim = $this->proximMapper->find($proximId);
		if ($deviceId1 !== $proxim->getDeviceid1()) {
			return new DataResponse(['error' => 'device_not_found'], Http::STATUS_NOT_FOUND);
		}
		try {
			$device1 = $this->deviceMapper->getBySessionIdAndDeviceId($session1->getId(), $proxim->getDeviceid1());
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'device_not_found'], Http::STATUS_NOT_FOUND);
		}
		$this->proximMapper->delete($proxim);
		return new DataResponse([]);
	}
}
