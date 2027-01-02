<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Controller;

use OCA\PhoneTrack\AppInfo\Application;
use OCA\PhoneTrack\Db\DeviceMapper;
use OCA\PhoneTrack\Db\PointMapper;
use OCA\PhoneTrack\Db\PublicShare;
use OCA\PhoneTrack\Db\PublicShareMapper;
use OCA\PhoneTrack\Db\SessionMapper;
use OCA\PhoneTrack\Db\TileServerMapper;
use OCA\PhoneTrack\Service\MapService;
use OCA\PhoneTrack\Service\SessionService;
use OCA\PhoneTrack\Service\UnitsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\DB\Exception;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use stdClass;

class PublicShareController extends Controller {

	public function __construct(
		string $appName,
		IRequest $request,
		private IAppConfig $appConfig,
		private IL10N $l,
		private SessionService $sessionService,
		private MapService $mapService,
		private SessionMapper $sessionMapper,
		private DeviceMapper $deviceMapper,
		private PointMapper $pointMapper,
		private PublicShareMapper $publicShareMapper,
		private TileServerMapper $tileServerMapper,
		private UnitsService $unitsService,
		private IInitialState $initialStateService,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'phonetrackPublicIndex')]
	public function index(string $token): TemplateResponse {
		try {
			$session = $this->sessionMapper->getPublicSessionByPublicViewToken($token);
			$share = null;
		} catch (DoesNotExistException $e) {
			try {
				$share = $this->publicShareMapper->findByShareToken($token);
				$session = $this->sessionMapper->find($share->getSessionId());
			} catch (DoesNotExistException $e) {
				$response = new TemplateResponse(
					'',
					'error',
					[
						'errors' => [
							['error' => $this->l->t('PhoneTrack public share not found')],
						],
					],
					TemplateResponse::RENDER_AS_ERROR
				);
				$response->setStatus(Http::STATUS_NOT_FOUND);
				$response->throttle(['share_not_found' => $token]);
				return $response;
			}
		}

		$extraTileServers = array_merge(
			$this->tileServerMapper->getTileServersOfUser($session->getUser()),
			$this->tileServerMapper->getTileServersOfUser(null),
		);
		// the tile servers are still needed as entities for the CSP below,
		// but public visitors don't need to know who owns them
		foreach ($extraTileServers as $tileServer) {
			$tileServer->setUserId(null);
		}
		$settings = [
			// the admin key is used server-side by the proxy routes,
			// it is never exposed on a page an anonymous visitor can read
			'maptiler_api_key' => '',
			'has_maptiler_api_key' => false,
			'proxy_osm' => false,
			// the terrain tile server URL may contain credentials,
			// public visitors fall back to the public elevation tiles
			'terrain_tile_server' => '',
			'app_version' => $this->appConfig->getValueString(Application::APP_ID, 'installed_version'),
			// the per-link refresh interval, 0 means the owner disabled the auto refresh loop for this link
			'refresh_duration' => $share !== null ? $share->getRefreshDuration() : 125,
			'extra_tile_servers' => $extraTileServers,
			// public visitors get the share owner's unit as their initial unit
			'distance_unit' => $this->unitsService->getDistanceUnit($session->getUser()),
		];

		$serializedSession = $this->sessionService->serializeSession($session, true);
		$serializedSession['id'] = $token;
		if ($share !== null) {
			// a share restricted to one device must not expose the other devices of the session
			$restrictedDeviceName = $share->getDevicename();
			if ($restrictedDeviceName !== null && $restrictedDeviceName !== '') {
				foreach ($serializedSession['devices'] as $deviceId => $device) {
					if ($device['name'] !== $restrictedDeviceName) {
						unset($serializedSession['devices'][$deviceId]);
					}
				}
			}
		}
		foreach ($serializedSession['devices'] as $deviceId => $device) {
			$serializedSession['devices'][$deviceId]['session_id'] = $token;
		}
		if (empty($serializedSession['devices'])) {
			$serializedSession['devices'] = new stdClass();
		}

		$state = [
			'sessions' => [$token => $serializedSession],
			'settings' => $settings,
			'isPublicPage' => true,
		];
		$this->initialStateService->provideInitialState('phonetrack-state', $state);

		$response = new PublicTemplateResponse(Application::APP_ID, 'mainVue');
		$response->setHeaderTitle($this->l->t('PhoneTrack public access'));
		$response->setHeaderDetails($this->l->t('Watch session %s', [$session->getName()]));
		$response->setFooterVisible(false);

		$csp = new ContentSecurityPolicy();
		$csp->addAllowedFrameAncestorDomain('*');
		$this->mapService->addPageCsp($csp, $extraTileServers, false);
		$response->setContentSecurityPolicy($csp);
		return $response;
	}

	/**
	 * @param string $shareToken
	 * @param int $deviceId
	 * @param int $maxPoints
	 * @param int|null $minTimestamp
	 * @param int|null $maxTimestamp
	 * @param bool $combine
	 * @return DataResponse
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function getDevicePoints(
		string $shareToken, int $deviceId, int $maxPoints = 1000, ?int $minTimestamp = null, ?int $maxTimestamp = null,
		bool $combine = false,
	): DataResponse {
		try {
			$session = $this->sessionMapper->getPublicSessionByPublicViewToken($shareToken);
			$share = null;
			$filters = [];
			$lastposonly = false;
		} catch (DoesNotExistException $e) {
			try {
				$share = $this->publicShareMapper->findByShareToken($shareToken);
				$filters = json_decode($share->getFilters(), true);
				if (!is_array($filters)) {
					$filters = [];
				}
				// keep only numeric filter values and normalize them to int,
				// anything else is invalid and can break point queries (filter target params are ?int)
				$filters = array_map(intval(...), array_filter($filters, 'is_numeric'));
				$lastposonly = (bool)$share->getLastposonly();
				$session = $this->sessionMapper->find($share->getSessionId());
			} catch (DoesNotExistException $e) {
				return new DataResponse(['error' => 'session_not_found'], Http::STATUS_NOT_FOUND);
			}
		}

		// the rolling "last day:hour:min" filter defines a min timestamp
		// computed from a fresh "now" on each request so the window stays dynamic.
		// It only applies if it is more restrictive than a static min timestamp filter.
		$rollingTsmin = null;
		foreach ([['lastdays', 24 * 3600], ['lasthours', 3600], ['lastmins', 60]] as [$key, $unitSeconds]) {
			if (isset($filters[$key])) {
				$rollingTsmin = ($rollingTsmin ?? time()) - $unitSeconds * $filters[$key];
			}
		}
		if ($rollingTsmin !== null
			&& (!isset($filters['timestampmin']) || $rollingTsmin > $filters['timestampmin'])) {
			$filters['timestampmin'] = $rollingTsmin;
		}
		try {
			$device = $this->deviceMapper->getBySessionIdAndDeviceId($session->getId(), $deviceId);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['error' => 'device_not_found'], Http::STATUS_NOT_FOUND);
		}

		// a share restricted to one device must not expose the points of the other devices of the session
		if ($share !== null) {
			$restrictedDeviceName = $share->getDevicename();
			if ($restrictedDeviceName !== null && $restrictedDeviceName !== ''
				&& $device->getName() !== $restrictedDeviceName) {
				return new DataResponse(['error' => 'device_not_found'], Http::STATUS_NOT_FOUND);
			}
		}

		// override the min and max timestamps in any case
		if (isset($filters['timestampmin'])
			&& ($minTimestamp === null || $filters['timestampmin'] > $minTimestamp)) {
			$minTimestamp = $filters['timestampmin'];
		}
		if (isset($filters['timestampmax'])
			&& ($maxTimestamp === null || $filters['timestampmax'] < $maxTimestamp)) {
			$maxTimestamp = $filters['timestampmax'];
		}

		// in classic mode (we want one segment), let the timestamp user filters override the param ones
		// if min > max we know we can return an empty point list
		if (!$combine && $minTimestamp !== null && $maxTimestamp !== null && $minTimestamp > $maxTimestamp) {
			return new DataResponse([]);
		} elseif (
			// in combine mode, the min and max params mean something different
			// we want all the points after min and all the points below max as 2 separate segments
			// so we only potentially use the max filter to limit the "after min param" segment
			// and the min filter to limit the "before max param" segment
			$combine
			// recent segment is empty if we don't ask for one or if the max filter is lower than the segment start
			&& ($minTimestamp === null || (isset($filters['timestampmax']) && $filters['timestampmax'] < $minTimestamp))
			// old segment is empty if we don't ask for one or if the min filter is higher than the segment end
			&& ($maxTimestamp === null || (isset($filters['timestampmin']) && $filters['timestampmin'] > $maxTimestamp))) {
			return new DataResponse(['before' => [], 'after' => []]);
		}

		// the share can be configured to only expose the last position of each device.
		// we first find the latest point using the share filters only, then apply the
		// visitor's requested time range to that single point, otherwise the visitor
		// could walk back through the whole history by shifting the requested timestamps
		if ($lastposonly) {
			$latest = $this->pointMapper->getDevicePoints(
				$device->getId(),
				$filters['timestampmin'] ?? null, $filters['timestampmax'] ?? null, 1,
				$filters['satellitesmin'] ?? null, $filters['satellitesmax'] ?? null,
				$filters['altitudemin'] ?? null, $filters['altitudemax'] ?? null,
				$filters['accuracymin'] ?? null, $filters['accuracymax'] ?? null,
				$filters['batterylevelmin'] ?? null, $filters['batterylevelmax'] ?? null,
				$filters['speedmin'] ?? null, $filters['speedmax'] ?? null,
				$filters['bearingmin'] ?? null, $filters['bearingmax'] ?? null,
			);
			$latest = $this->geofencifyResponseData($latest, $device->getId(), $share, false);
			if (empty($latest)) {
				return new DataResponse($combine ? ['before' => [], 'after' => []] : []);
			}
			$lastTimestamp = $latest[0]->getTimestamp();
			if ($combine) {
				// the single exposed point can only end up in one of the two segments
				$after = $minTimestamp === null || $lastTimestamp > $minTimestamp;
				$before = !$after && ($maxTimestamp === null || $lastTimestamp < $maxTimestamp);
				return new DataResponse([
					'before' => $before ? $latest : [],
					'after' => $after ? $latest : [],
				]);
			}
			if (($minTimestamp !== null && $lastTimestamp <= $minTimestamp)
				|| ($maxTimestamp !== null && $lastTimestamp >= $maxTimestamp)) {
				return new DataResponse([]);
			}
			return new DataResponse($latest);
		}

		$data = $combine
			? $this->sessionService->getDevicePointsCombined(
				$device->getId(), $minTimestamp, $maxTimestamp, $maxPoints,
				$filters['satellitesmin'] ?? null, $filters['satellitesmax'] ?? null,
				$filters['altitudemin'] ?? null, $filters['altitudemax'] ?? null,
				$filters['accuracymin'] ?? null, $filters['accuracymax'] ?? null,
				$filters['batterylevelmin'] ?? null, $filters['batterylevelmax'] ?? null,
				$filters['speedmin'] ?? null, $filters['speedmax'] ?? null,
				$filters['bearingmin'] ?? null, $filters['bearingmax'] ?? null,
				$filters['timestampmax'] ?? null, $filters['timestampmin'] ?? null,
			)
			: $this->pointMapper->getDevicePoints(
				$deviceId, $minTimestamp, $maxTimestamp, $maxPoints,
				$filters['satellitesmin'] ?? null, $filters['satellitesmax'] ?? null,
				$filters['altitudemin'] ?? null, $filters['altitudemax'] ?? null,
				$filters['accuracymin'] ?? null, $filters['accuracymax'] ?? null,
				$filters['batterylevelmin'] ?? null, $filters['batterylevelmax'] ?? null,
				$filters['speedmin'] ?? null, $filters['speedmax'] ?? null,
				$filters['bearingmin'] ?? null, $filters['bearingmax'] ?? null,
			);

		return new DataResponse(
			$this->geofencifyResponseData($data, $device->getId(), $share, $combine)
		);
	}

	/**
	 * A share can ask to only expose positions snapped to the center of the
	 * nearest geofence containing them, points outside every geofence are dropped
	 * @param array $data list of points, or ['before' => Point[], 'after' => Point[]] in combine mode
	 */
	private function geofencifyResponseData(array $data, int $deviceId, ?PublicShare $share, bool $combine): array {
		if ($share === null || !(bool)$share->getGeofencify()) {
			return $data;
		}
		if ($combine) {
			$data['before'] = $this->sessionService->geofencifyPoints($deviceId, $data['before']);
			$data['after'] = $this->sessionService->geofencifyPoints($deviceId, $data['after']);
		} else {
			$data = $this->sessionService->geofencifyPoints($deviceId, $data);
		}
		return $data;
	}
}
