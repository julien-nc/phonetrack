<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Controller;

use OCA\PhoneTrack\AppInfo\Application;
use OCA\PhoneTrack\Db\Device;
use OCA\PhoneTrack\Db\DeviceMapper;
use OCA\PhoneTrack\Db\Geofence;
use OCA\PhoneTrack\Db\GeofenceMapper;
use OCA\PhoneTrack\Db\PointMapper;
use OCA\PhoneTrack\Db\PublicShare;
use OCA\PhoneTrack\Db\PublicShareMapper;
use OCA\PhoneTrack\Db\Session;
use OCA\PhoneTrack\Db\SessionMapper;
use OCA\PhoneTrack\Db\TileServerMapper;
use OCA\PhoneTrack\Service\MapService;
use OCA\PhoneTrack\Service\SessionService;
use OCA\PhoneTrack\Service\UnitsService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\Server;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class PublicShareControllerTest extends TestCase {

	private const USER_1 = 'pt_pubshare_test';

	private PublicShareController $publicShareController;
	private SessionMapper $sessionMapper;
	private SessionService $sessionService;
	private DeviceMapper $deviceMapper;
	private PointMapper $pointMapper;
	private PublicShareMapper $publicShareMapper;
	private IConfig $config;

	protected function setUp(): void {
		$app = new Application();
		$container = $app->getContainer();

		$this->publicShareController = new PublicShareController(
			Application::APP_ID,
			Server::get(IRequest::class),
			Server::get(IAppConfig::class),
			$container->get(IL10N::class),
			Server::get(SessionService::class),
			Server::get(MapService::class),
			Server::get(SessionMapper::class),
			Server::get(DeviceMapper::class),
			Server::get(PointMapper::class),
			Server::get(PublicShareMapper::class),
			Server::get(TileServerMapper::class),
			Server::get(UnitsService::class),
			$container->get(IInitialState::class),
		);

		$this->sessionMapper = Server::get(SessionMapper::class);
		$this->sessionService = Server::get(SessionService::class);
		$this->deviceMapper = Server::get(DeviceMapper::class);
		$this->pointMapper = Server::get(PointMapper::class);
		$this->publicShareMapper = Server::get(PublicShareMapper::class);
		$this->config = Server::get(IConfig::class);

		$this->deleteSessionsForUser(self::USER_1);
	}

	protected function tearDown(): void {
		$this->deleteSessionsForUser(self::USER_1);
		$this->config->deleteUserValue(self::USER_1, Application::APP_ID, 'distance_unit');
	}

	public function testGetDevicePointsAppliesRollingLastFilter(): void {
		$now = time();
		[$session, $device] = $this->createSessionWithDevice('pubshare-rolling-test');
		$this->pointMapper->addPoint($device->getId(), 47.5, -2.9, $now - 5 * 3600, useragent: 'test');
		$recentTs2 = $now - 60;
		$recentTs1 = $now - 30;
		$this->pointMapper->addPoint($device->getId(), 47.6, -2.8, $recentTs2, useragent: 'test');
		$this->pointMapper->addPoint($device->getId(), 47.7, -2.7, $recentTs1, useragent: 'test');

		$share = $this->createShare($session, ['lasthours' => 1]);

		$response = $this->publicShareController->getDevicePoints($share->getSharetoken(), $device->getId());

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$timestamps = array_map(fn ($point) => $point->getTimestamp(), $response->getData());
		$this->assertEquals([$recentTs2, $recentTs1], $timestamps);
	}

	public function testGetDevicePointsRollingFilterOverridesLowerStaticMin(): void {
		$now = time();
		[$session, $device] = $this->createSessionWithDevice('pubshare-rolling-override-test');
		$this->pointMapper->addPoint($device->getId(), 47.5, -2.9, $now - 5 * 3600, useragent: 'test');
		$recentTs2 = $now - 60;
		$recentTs1 = $now - 30;
		$this->pointMapper->addPoint($device->getId(), 47.6, -2.8, $recentTs2, useragent: 'test');
		$this->pointMapper->addPoint($device->getId(), 47.7, -2.7, $recentTs1, useragent: 'test');

		// the static min timestamp is older than the rolling window, so the rolling filter wins
		$share = $this->createShare($session, ['lasthours' => 1, 'timestampmin' => 100]);

		$response = $this->publicShareController->getDevicePoints($share->getSharetoken(), $device->getId());

		$timestamps = array_map(fn ($point) => $point->getTimestamp(), $response->getData());
		$this->assertEquals([$recentTs2, $recentTs1], $timestamps);
	}

	public function testGetDevicePointsKeepsHigherStaticMin(): void {
		$now = time();
		[$session, $device] = $this->createSessionWithDevice('pubshare-static-min-test');
		$this->pointMapper->addPoint($device->getId(), 47.5, -2.9, $now - 5 * 3600, useragent: 'test');
		$this->pointMapper->addPoint($device->getId(), 47.6, -2.8, $now - 60, useragent: 'test');
		$expectedTs = $now - 30;
		$this->pointMapper->addPoint($device->getId(), 47.7, -2.7, $expectedTs, useragent: 'test');

		// the static min timestamp is more recent than the rolling window, so it wins
		$share = $this->createShare($session, ['lastdays' => 30, 'timestampmin' => $now - 45]);

		$response = $this->publicShareController->getDevicePoints($share->getSharetoken(), $device->getId());

		$timestamps = array_map(fn ($point) => $point->getTimestamp(), $response->getData());
		$this->assertEquals([$expectedTs], $timestamps);
	}

	public function testGetDevicePointsLastPosOnly(): void {
		$now = time();
		[$session, $device] = $this->createSessionWithDevice('pubshare-lastposonly-test');
		$this->pointMapper->addPoint($device->getId(), 47.5, -2.9, $now - 5 * 3600, useragent: 'test');
		$this->pointMapper->addPoint($device->getId(), 47.6, -2.8, $now - 60, useragent: 'test');
		$lastTs = $now - 30;
		$this->pointMapper->addPoint($device->getId(), 47.7, -2.7, $lastTs, useragent: 'test');

		$share = $this->createShare($session, [], lastposonly: 1);

		$response = $this->publicShareController->getDevicePoints($share->getSharetoken(), $device->getId());

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$timestamps = array_map(fn ($point) => $point->getTimestamp(), $response->getData());
		$this->assertEquals([$lastTs], $timestamps);
	}

	public function testGetDevicePointsLastPosOnlyDoesNotAllowWalkingBackHistory(): void {
		$now = time();
		[$session, $device] = $this->createSessionWithDevice('pubshare-lastposonly-walkback-test');
		$ts1 = $now - 5 * 3600;
		$ts2 = $now - 60;
		$lastTs = $now - 30;
		$this->pointMapper->addPoint($device->getId(), 47.5, -2.9, $ts1, useragent: 'test');
		$this->pointMapper->addPoint($device->getId(), 47.6, -2.8, $ts2, useragent: 'test');
		$this->pointMapper->addPoint($device->getId(), 47.7, -2.7, $lastTs, useragent: 'test');

		$share = $this->createShare($session, [], lastposonly: 1);

		// the visitor must not be able to walk back through the history
		// by asking for points older than the last position
		$response = $this->publicShareController->getDevicePoints($share->getSharetoken(), $device->getId(), maxTimestamp: $lastTs - 1);
		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$this->assertEquals([], $response->getData());

		$response = $this->publicShareController->getDevicePoints($share->getSharetoken(), $device->getId(), maxTimestamp: $ts2);
		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$this->assertEquals([], $response->getData());

		// same in combine mode, the point before the last one must not be exposed either
		$response = $this->publicShareController->getDevicePoints(
			$share->getSharetoken(), $device->getId(),
			maxTimestamp: $lastTs - 1, combine: true,
		);
		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertEquals([], $data['before']);
		$afterTimestamps = array_map(fn ($point) => $point->getTimestamp(), $data['after']);
		$this->assertEquals([$lastTs], $afterTimestamps);

		// if the visitor already has the last position, there is nothing more to expose
		$response = $this->publicShareController->getDevicePoints(
			$share->getSharetoken(), $device->getId(),
			minTimestamp: $lastTs, maxTimestamp: $ts1, combine: true,
		);
		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$this->assertEquals(['before' => [], 'after' => []], $response->getData());
	}

	public function testGetDevicePointsWithZeroMaxPointsReturnsPoints(): void {
		$now = time();
		[$session, $device] = $this->createSessionWithDevice('pubshare-zero-maxpoints-test');
		$ts1 = $now - 60;
		$ts2 = $now - 30;
		$this->pointMapper->addPoint($device->getId(), 47.6, -2.8, $ts1, useragent: 'test');
		$this->pointMapper->addPoint($device->getId(), 47.7, -2.7, $ts2, useragent: 'test');

		$share = $this->createShare($session, []);

		// an empty "max number of points to load" user setting is sent as an empty
		// request param which is cast to 0 by the dispatcher, it must not result in
		// an empty point list (refs #128)
		$response = $this->publicShareController->getDevicePoints($share->getSharetoken(), $device->getId(), 0);

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		// the limit is clamped to 1, so the most recent point is returned
		$timestamps = array_map(fn ($point) => $point->getTimestamp(), $response->getData());
		$this->assertEquals([$ts2], $timestamps);
	}

	public function testGetDevicePointsMaxPointsIsCapped(): void {
		$now = time();
		[$session, $device] = $this->createSessionWithDevice('pubshare-maxpoints-cap-test');

		$nbPoints = PointMapper::MAX_QUERY_RESULTS + 1;
		$points = [];
		for ($i = 0; $i < $nbPoints; $i++) {
			$points[] = [
				$device->getId(), $now - $nbPoints + $i, 47.0 + $i / 100000, -2.0,
				null, null, null, null, 'test', null, null,
			];
		}
		$this->pointMapper->storePoints(array_slice($points, 0, 5000));
		$this->pointMapper->storePoints(array_slice($points, 5000));

		$share = $this->createShare($session, []);

		// an unbounded visitor-provided limit must not return more than the cap
		$response = $this->publicShareController->getDevicePoints($share->getSharetoken(), $device->getId(), 999999999);
		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$this->assertCount(PointMapper::MAX_QUERY_RESULTS, $response->getData());
		// the returned points are the most recent ones
		$timestamps = array_map(fn ($point) => $point->getTimestamp(), $response->getData());
		$this->assertEquals($now - 1, $timestamps[count($timestamps) - 1]);
	}

	public function testGetDevicePointsLastPosOnlyWithCombine(): void {
		$now = time();
		[$session, $device] = $this->createSessionWithDevice('pubshare-lastposonly-combine-test');
		$oldTs = $now - 5 * 3600;
		$firstTs = $now - 3600;
		$this->pointMapper->addPoint($device->getId(), 47.5, -2.9, $oldTs, useragent: 'test');
		$this->pointMapper->addPoint($device->getId(), 47.6, -2.8, $firstTs, useragent: 'test');
		$lastTs = $now - 30;
		$this->pointMapper->addPoint($device->getId(), 47.7, -2.7, $lastTs, useragent: 'test');

		$share = $this->createShare($session, [], lastposonly: 1);

		// combine mode is what the public page uses to refresh the points of an already loaded device
		$response = $this->publicShareController->getDevicePoints(
			$share->getSharetoken(), $device->getId(),
			maxPoints: 1000, minTimestamp: $firstTs, maxTimestamp: $oldTs, combine: true,
		);

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertEquals([], $data['before']);
		$afterTimestamps = array_map(fn ($point) => $point->getTimestamp(), $data['after']);
		$this->assertEquals([$lastTs], $afterTimestamps);
	}

	public function testGetDevicePointsWithCombineStopsWhenPointQuotaIsReached(): void {
		$now = time();
		[$session, $device] = $this->createSessionWithDevice('pubshare-combine-quota-test');
		$oldTs = $now - 5 * 3600;
		$lastTs = $now - 30;
		$this->pointMapper->addPoint($device->getId(), 47.5, -2.9, $oldTs, useragent: 'test');
		$this->pointMapper->addPoint($device->getId(), 47.7, -2.7, $lastTs, useragent: 'test');

		$share = $this->createShare($session, []);

		// the recent segment fills the whole maxPoints quota, no old point must
		// be added on top of it
		$response = $this->publicShareController->getDevicePoints(
			$share->getSharetoken(), $device->getId(),
			maxPoints: 1, minTimestamp: $lastTs - 60, maxTimestamp: $lastTs, combine: true,
		);

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertEquals([], $data['before']);
		$afterTimestamps = array_map(fn ($point) => $point->getTimestamp(), $data['after']);
		$this->assertEquals([$lastTs], $afterTimestamps);
	}

	public function testGetDevicePointsWithPublicViewTokenReturnsPointsWhenSessionIsPublic(): void {
		$now = time();
		[$session, $device] = $this->createSessionWithDevice('pubshare-watch-link-public-test');
		$ts = $now - 30;
		$this->pointMapper->addPoint($device->getId(), 47.7, -2.7, $ts, useragent: 'test');
		$this->setSessionPublic($session, true);

		$response = $this->publicShareController->getDevicePoints($session->getPublicviewtoken(), $device->getId());

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$timestamps = array_map(fn ($point) => $point->getTimestamp(), $response->getData());
		$this->assertEquals([$ts], $timestamps);
	}

	public function testGetDevicePointsWithPublicViewTokenReturnsNotFoundWhenSessionIsNotPublic(): void {
		[$session, $device] = $this->createSessionWithDevice('pubshare-watch-link-not-public-test');
		$this->pointMapper->addPoint($device->getId(), 47.7, -2.7, time() - 30, useragent: 'test');

		// sessions are not public by default, the public view token must not expose their points
		$response = $this->publicShareController->getDevicePoints($session->getPublicviewtoken(), $device->getId());

		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testPublicSessionWatchLinkIsRevokedWhenSessionIsNotPublicAnymore(): void {
		$now = time();
		[$session, $device] = $this->createSessionWithDevice('pubshare-watch-link-revoke-test');
		$this->pointMapper->addPoint($device->getId(), 47.7, -2.7, $now - 30, useragent: 'test');
		$this->setSessionPublic($session, true);

		$response = $this->publicShareController->index($session->getPublicviewtoken());
		$this->assertEquals(Http::STATUS_OK, $response->getStatus());

		$response = $this->publicShareController->getDevicePoints($session->getPublicviewtoken(), $device->getId());
		$this->assertEquals(Http::STATUS_OK, $response->getStatus());

		$this->setSessionPublic($session, false);

		$response = $this->publicShareController->index($session->getPublicviewtoken());
		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());

		$response = $this->publicShareController->getDevicePoints($session->getPublicviewtoken(), $device->getId());
		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testIndexProvidesShareOwnerDistanceUnit(): void {
		[$session, $device] = $this->createSessionWithDevice('pubshare-distance-unit-test');
		$share = $this->createShare($session, []);
		$this->config->setUserValue(self::USER_1, Application::APP_ID, 'distance_unit', 'imperial');

		$state = $this->getPublicIndexState($share->getSharetoken());

		$this->assertEquals('imperial', $state['settings']['distance_unit']);
	}

	public function testIndexProvidesShareRefreshDuration(): void {
		[$session, $device] = $this->createSessionWithDevice('pubshare-refresh-duration-test');
		$share = $this->createShare($session, [], refreshDuration: 30);

		$state = $this->getPublicIndexState($share->getSharetoken());

		$this->assertEquals(30, $state['settings']['refresh_duration']);
	}

	public function testIndexProvidesZeroRefreshDurationWhenShareLoopIsDisabled(): void {
		[$session, $device] = $this->createSessionWithDevice('pubshare-refresh-disabled-test');
		$share = $this->createShare($session, [], refreshDuration: 0);

		$state = $this->getPublicIndexState($share->getSharetoken());

		$this->assertEquals(0, $state['settings']['refresh_duration']);
	}

	public function testIndexProvidesDefaultRefreshDurationForSessionPublicViewToken(): void {
		[$session, $device] = $this->createSessionWithDevice('pubshare-refresh-default-test');
		$this->setSessionPublic($session, true);

		$state = $this->getPublicIndexState($session->getPublicviewtoken());

		$this->assertEquals(125, $state['settings']['refresh_duration']);
	}

	public function testIndexWithDeviceRestrictedShareOnlyProvidesThatDevice(): void {
		[$session, $device1] = $this->createSessionWithDevice('pubshare-device-restriction-index-test');
		$device2 = $this->addDeviceToSession($session, 'dev2');
		$this->pointMapper->addPoint($device2->getId(), 47.7, -2.7, time() - 30, useragent: 'test');

		$geofence = new Geofence();
		$geofence->setName('fence');
		$geofence->setDeviceid($device1->getId());
		$geofence->setLatmin(47.0);
		$geofence->setLatmax(48.0);
		$geofence->setLonmin(-3.0);
		$geofence->setLonmax(-2.0);
		$geofence->setUrlenter('https://example.org/webhook?secret=abc123');
		$geofence->setSendemail(1);
		$geofence->setEmailaddr('someone@example.org');
		Server::get(GeofenceMapper::class)->insert($geofence);

		$share = $this->createShare($session, [], devicename: 'dev1');

		$state = $this->getPublicIndexState($share->getSharetoken());

		// only the device the share is restricted to is provided
		$devices = $state['sessions'][$share->getSharetoken()]['devices'];
		$this->assertArrayHasKey($device1->getId(), $devices);
		$this->assertArrayNotHasKey($device2->getId(), $devices);

		// geofences, proximity alerts and name tokens are not provided on public pages
		$device = $devices[$device1->getId()];
		$this->assertArrayNotHasKey('geofences', $device);
		$this->assertArrayNotHasKey('proxims', $device);
		$this->assertArrayNotHasKey('nametoken', $device);
		$this->assertStringNotContainsString('secret=abc123', json_encode($state));
		$this->assertStringNotContainsString('someone@example.org', json_encode($state));
	}

	public function testIndexWithoutDeviceRestrictionProvidesAllDevices(): void {
		[$session, $device1] = $this->createSessionWithDevice('pubshare-no-restriction-index-test');
		$device2 = $this->addDeviceToSession($session, 'dev2');

		$share = $this->createShare($session, []);

		$state = $this->getPublicIndexState($share->getSharetoken());

		$devices = $state['sessions'][$share->getSharetoken()]['devices'];
		$this->assertArrayHasKey($device1->getId(), $devices);
		$this->assertArrayHasKey($device2->getId(), $devices);
	}

	public function testGetDevicePointsWithDeviceRestrictedShareReturnsPointsForAllowedDevice(): void {
		$now = time();
		[$session, $device1] = $this->createSessionWithDevice('pubshare-device-restriction-points-test');
		$this->addDeviceToSession($session, 'dev2');
		$ts = $now - 30;
		$this->pointMapper->addPoint($device1->getId(), 47.7, -2.7, $ts, useragent: 'test');

		$share = $this->createShare($session, [], devicename: 'dev1');

		$response = $this->publicShareController->getDevicePoints($share->getSharetoken(), $device1->getId());

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$timestamps = array_map(fn ($point) => $point->getTimestamp(), $response->getData());
		$this->assertEquals([$ts], $timestamps);
	}

	public function testGetDevicePointsWithDeviceRestrictedShareReturnsNotFoundForOtherDevice(): void {
		$now = time();
		[$session, $device1] = $this->createSessionWithDevice('pubshare-device-restriction-404-test');
		$device2 = $this->addDeviceToSession($session, 'dev2');
		$this->pointMapper->addPoint($device2->getId(), 47.7, -2.7, $now - 30, useragent: 'test');

		// the device belongs to the session but is not the one the share is restricted to
		$share = $this->createShare($session, [], devicename: 'dev1');

		$response = $this->publicShareController->getDevicePoints($share->getSharetoken(), $device2->getId());

		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testIndexExtraTileServersDoNotIncludeOwnerId(): void {
		[$session, $device] = $this->createSessionWithDevice('pubshare-tileserver-owner-test');
		$tileServerMapper = Server::get(TileServerMapper::class);
		$tileServer = $tileServerMapper->createTileServer(
			self::USER_1, Application::TILE_SERVER_RASTER, 'secretowner', 'https://tiles.example.org/{z}/{x}/{y}.png', null,
		);
		try {
			$share = $this->createShare($session, []);

			$state = $this->getPublicIndexState($share->getSharetoken());

			$extraTileServers = $state['settings']['extra_tile_servers'];
			$extra = array_values(array_filter($extraTileServers, fn ($ts) => $ts->getId() === $tileServer->getId()));
			$this->assertCount(1, $extra);
			$this->assertNull($extra[0]->getUserId());
			$this->assertEquals('secretowner', $extra[0]->getName());
			$this->assertStringNotContainsString(self::USER_1, json_encode($state));
		} finally {
			$tileServerMapper->deleteTileserver($tileServer->getId(), self::USER_1);
		}
	}

	public function testGetDevicePointsGeofencifySnapsPointsToNearestFenceCenter(): void {
		$now = time();
		[$session, $device] = $this->createSessionWithDevice('pubshare-geofencify-test');
		$ts = $now - 30;
		$this->pointMapper->addPoint($device->getId(), 47.15, 2.15, $ts, useragent: 'test');
		$this->pointMapper->addPoint($device->getId(), 48.0, 3.0, $ts - 60, useragent: 'test');

		$geofence = new Geofence();
		$geofence->setName('fence');
		$geofence->setDeviceid($device->getId());
		$geofence->setLatmin(47.0);
		$geofence->setLatmax(47.2);
		$geofence->setLonmin(2.0);
		$geofence->setLonmax(2.2);
		Server::get(GeofenceMapper::class)->insert($geofence);

		$share = $this->createShare($session, [], geofencify: 1);

		$response = $this->publicShareController->getDevicePoints($share->getSharetoken(), $device->getId());

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$points = $response->getData();
		// the point inside the fence is replaced by the fence center, the one outside is dropped
		$this->assertCount(1, $points);
		$this->assertEquals(47.1, $points[0]->getLat());
		$this->assertEquals(2.1, $points[0]->getLon());
		$this->assertEquals($ts, $points[0]->getTimestamp());
		$this->assertNull($points[0]->getAccuracy());
		$this->assertNull($points[0]->getBatterylevel());
	}

	public function testGetDevicePointsWithoutGeofencifyReturnsExactPoints(): void {
		$now = time();
		[$session, $device] = $this->createSessionWithDevice('pubshare-geofencify-off-test');
		$ts = $now - 30;
		$this->pointMapper->addPoint($device->getId(), 47.15, 2.15, $ts, useragent: 'test');

		$geofence = new Geofence();
		$geofence->setName('fence');
		$geofence->setDeviceid($device->getId());
		$geofence->setLatmin(47.0);
		$geofence->setLatmax(47.2);
		$geofence->setLonmin(2.0);
		$geofence->setLonmax(2.2);
		Server::get(GeofenceMapper::class)->insert($geofence);

		$share = $this->createShare($session, []);

		$response = $this->publicShareController->getDevicePoints($share->getSharetoken(), $device->getId());

		$points = $response->getData();
		$this->assertEquals(47.15, $points[0]->getLat());
		$this->assertEquals(2.15, $points[0]->getLon());
	}

	private function setSessionPublic(Session $session, bool $isPublic): void {
		$session->setPublic($isPublic ? 1 : 0);
		$this->sessionMapper->update($session);
	}

	private function getPublicIndexState(string $shareToken): array {
		$providedState = null;
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $data) use (&$providedState) {
				$providedState = $data;
			});
		$container = (new Application())->getContainer();
		$controller = new PublicShareController(
			Application::APP_ID,
			Server::get(IRequest::class),
			Server::get(IAppConfig::class),
			$container->get(IL10N::class),
			Server::get(SessionService::class),
			Server::get(MapService::class),
			Server::get(SessionMapper::class),
			Server::get(DeviceMapper::class),
			Server::get(PointMapper::class),
			Server::get(PublicShareMapper::class),
			Server::get(TileServerMapper::class),
			Server::get(UnitsService::class),
			$initialState,
		);

		$controller->index($shareToken);

		return $providedState ?? [];
	}

	private function createSessionWithDevice(string $name): array {
		$session = $this->sessionService->createSession(self::USER_1, $name);

		$device = new Device();
		$device->setSessionId($session->getId());
		$device->setSessionToken($session->getToken());
		$device->setName('dev1');
		$device->setNametoken(md5('nametoken' . $name . rand()));
		$device->setEnabled(1);
		$device->setColorCriteria(0);
		$device = $this->deviceMapper->insert($device);

		return [$session, $device];
	}

	private function addDeviceToSession(Session $session, string $name): Device {
		$device = new Device();
		$device->setSessionId($session->getId());
		$device->setSessionToken($session->getToken());
		$device->setName($name);
		$device->setNametoken(md5('nametoken' . $name . rand()));
		$device->setEnabled(1);
		$device->setColorCriteria(0);
		return $this->deviceMapper->insert($device);
	}

	private function createShare(Session $session, array $filters, int $lastposonly = 0, ?string $devicename = null, int $geofencify = 0, int $refreshDuration = 125): PublicShare {
		$share = new PublicShare();
		$share->setSessionId($session->getId());
		$share->setSessionToken($session->getToken());
		$share->setSharetoken(md5('share' . $session->getId() . rand()));
		$share->setFilters(json_encode($filters));
		$share->setLastposonly($lastposonly);
		$share->setGeofencify($geofencify);
		$share->setDevicename($devicename);
		$share->setRefreshDuration($refreshDuration);
		return $this->publicShareMapper->insert($share);
	}

	private function deleteSessionsForUser(string $userId): void {
		$sessions = $this->sessionMapper->findByUser($userId);
		foreach ($sessions as $session) {
			$this->sessionService->deleteSession($session);
		}
	}
}
