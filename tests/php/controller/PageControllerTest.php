<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Controller;

use OCA\PhoneTrack\Activity\ActivityManager;
use OCA\PhoneTrack\AppInfo\Application;
use OCA\PhoneTrack\Db\DeviceMapper;
use OCA\PhoneTrack\Db\GeofenceMapper;
use OCA\PhoneTrack\Db\PointMapper;
use OCA\PhoneTrack\Db\ProximMapper;
use OCA\PhoneTrack\Db\PublicShareMapper;
use OCA\PhoneTrack\Db\SessionMapper;
use OCA\PhoneTrack\Db\ShareMapper;
use OCA\PhoneTrack\Db\TileServerMapper;
use OCA\PhoneTrack\Service\MapService;
use OCA\PhoneTrack\Service\QuotaService;
use OCA\PhoneTrack\Service\SessionService;
use OCA\PhoneTrack\Service\ToolsService;
use OCA\PhoneTrack\Service\UnitsService;
use OCA\PhoneTrack\Service\WebhookService;
use OCP\Activity\IManager as IActivityManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Services\IInitialState;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Notification\IManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class PageControllerTest extends TestCase {

	private const USER_1 = 'pt_page_test';
	private const USER_2 = 'pt_page_test2';
	private const USER_PASSWORD = 'T0T0T0';

	private static bool $user1CreatedByTest = false;
	private static bool $user2CreatedByTest = false;

	private PageController $pageController;
	private PageController $pageController2;
	private SessionMapper $sessionMapper;
	private SessionService $sessionService;
	private PublicShareMapper $publicShareMapper;

	public static function setUpBeforeClass(): void {
		$userManager = Server::get(IUserManager::class);

		if ($userManager->get(self::USER_1) === null) {
			$userManager->createUser(self::USER_1, self::USER_PASSWORD);
			self::$user1CreatedByTest = true;
		}

		if ($userManager->get(self::USER_2) === null) {
			$userManager->createUser(self::USER_2, self::USER_PASSWORD);
			self::$user2CreatedByTest = true;
		}
	}

	protected function setUp(): void {
		$app = new Application();
		$container = $app->getContainer();

		$request = Server::get(IRequest::class);
		$logger = Server::get(LoggerInterface::class);
		$l10n = $container->get(IL10N::class);

		$this->sessionMapper = Server::get(SessionMapper::class);
		$this->sessionService = Server::get(SessionService::class);
		$this->publicShareMapper = Server::get(PublicShareMapper::class);

		$this->pageController = new PageController(
			Application::APP_ID,
			$request,
			$logger,
			$l10n,
			$this->sessionMapper,
			$this->sessionService,
			Server::get(DeviceMapper::class),
			Server::get(PublicShareMapper::class),
			Server::get(ShareMapper::class),
			Server::get(GeofenceMapper::class),
			Server::get(ProximMapper::class),
			Server::get(PointMapper::class),
			$container->get(IInitialState::class),
			Server::get(IAppConfig::class),
			Server::get(IUserManager::class),
			Server::get(ToolsService::class),
			Server::get(MapService::class),
			Server::get(TileServerMapper::class),
			self::USER_1,
		);

		$this->pageController2 = new PageController(
			Application::APP_ID,
			$request,
			$logger,
			$l10n,
			$this->sessionMapper,
			$this->sessionService,
			Server::get(DeviceMapper::class),
			Server::get(PublicShareMapper::class),
			Server::get(ShareMapper::class),
			Server::get(GeofenceMapper::class),
			Server::get(ProximMapper::class),
			Server::get(PointMapper::class),
			$container->get(IInitialState::class),
			Server::get(IAppConfig::class),
			Server::get(IUserManager::class),
			Server::get(ToolsService::class),
			Server::get(MapService::class),
			Server::get(TileServerMapper::class),
			self::USER_2,
		);

		$this->deleteSessionsForUser(self::USER_1);
		$this->deleteSessionsForUser(self::USER_2);
	}

	protected function tearDown(): void {
		$this->deleteSessionsForUser(self::USER_1);
		$this->deleteSessionsForUser(self::USER_2);
	}

	public static function tearDownAfterClass(): void {
		$userManager = Server::get(IUserManager::class);

		if (self::$user1CreatedByTest) {
			$user = $userManager->get(self::USER_1);
			if ($user !== null) {
				$user->delete();
			}
		}

		if (self::$user2CreatedByTest) {
			$user = $userManager->get(self::USER_2);
			if ($user !== null) {
				$user->delete();
			}
		}
	}

	public function testCreateSession(): void {
		$sessionName = 'create-session-test';
		$response = $this->pageController->createSession($sessionName);

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());

		$data = $response->getData();
		$this->assertEquals($sessionName, $data['name']);
		$this->assertEquals(self::USER_1, $data['user']);
		$this->assertArrayHasKey('id', $data);
		$this->assertTrue(is_int($data['id']) && $data['id'] > 0);
		$this->assertArrayHasKey('token', $data);
		$this->assertNotSame('', $data['token']);

		$session = $this->sessionMapper->getUserSessionById(self::USER_1, $data['id']);
		$this->assertEquals($sessionName, $session->getName());
	}

	public function testCreateSessionWithDuplicateNameReturnsBadRequest(): void {
		$sessionName = 'duplicate-session-test';

		$first = $this->pageController->createSession($sessionName);
		$this->assertEquals(Http::STATUS_OK, $first->getStatus());

		$second = $this->pageController->createSession($sessionName);
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $second->getStatus());

		$data = $second->getData();
		$this->assertEquals('already_exists', $data['error']);
	}

	public function testDeleteSession(): void {
		$createResponse = $this->pageController->createSession('delete-session-test');
		$createdSession = $createResponse->getData();

		$deleteResponse = $this->pageController->deleteSession($createdSession['id']);
		$this->assertEquals(Http::STATUS_OK, $deleteResponse->getStatus());
		$this->assertEquals([], $deleteResponse->getData());

		$this->expectException(DoesNotExistException::class);
		$this->sessionMapper->getUserSessionById(self::USER_1, $createdSession['id']);
	}

	public function testDeleteSessionOfAnotherUserReturnsBadRequest(): void {
		$createResponse = $this->pageController2->createSession('other-user-session-test');
		$createdSession = $createResponse->getData();

		$deleteResponse = $this->pageController->deleteSession($createdSession['id']);
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $deleteResponse->getStatus());

		$data = $deleteResponse->getData();
		$this->assertEquals('session_not_found', $data['error']);
	}

	public function testDeleteSessionThatDoesNotExistReturnsBadRequest(): void {
		$deleteResponse = $this->pageController->deleteSession(999999);
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $deleteResponse->getStatus());

		$data = $deleteResponse->getData();
		$this->assertEquals('session_not_found', $data['error']);
	}

	public function testImportGpxSession(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::USER_1);
		$txt = '<?xml version="1.0" encoding="UTF-8" standalone="no" ?>
<gpx xmlns="http://www.topografix.com/GPX/1/1" version="1.1">
 <trk>
  <name>test track</name>
  <trkseg>
   <trkpt lat="47.5" lon="-2.9">
    <time>2018-09-13T10:29:41Z</time>
   </trkpt>
   <trkpt lat="50.0" lon="11.9">
    <time>2018-09-13T10:29:45Z</time>
   </trkpt>
  </trkseg>
 </trk>
</gpx>';
		$userFolder->newFile('import-ok.gpx')->putContent($txt);

		$response = $this->pageController->importSession('/import-ok.gpx');

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertArrayHasKey('id', $data);
		$this->assertEquals('import-ok', $data['name']);

		$session = $this->sessionMapper->getUserSessionById(self::USER_1, $data['id']);
		$this->assertEquals('import-ok', $session->getName());
	}

	public function testImportGpxSessionWithoutUseragent(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::USER_1);
		// minimal GPX with no <extensions>/<useragent> on the trkpts
		// the useragent column is NOT NULL in the schema, so the import
		// must substitute a non-null default rather than writing NULL
		$txt = '<?xml version="1.0" encoding="UTF-8" standalone="no" ?>
<gpx xmlns="http://www.topografix.com/GPX/1/1" version="1.1">
 <trk>
  <name>no useragent</name>
  <trkseg>
   <trkpt lat="47.5" lon="-2.9">
    <time>2018-09-13T10:29:41Z</time>
   </trkpt>
  </trkseg>
 </trk>
</gpx>';
		$userFolder->newFile('import-no-ua.gpx')->putContent($txt);

		$response = $this->pageController->importSession('/import-no-ua.gpx');

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertArrayHasKey('id', $data);
		$this->assertEquals('import-no-ua', $data['name']);
	}

	public function testImportGpxSessionRollsBackOnFailure(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::USER_1);
		// GPX with no <trk> element triggers "no_device_to_import" inside importGpx
		$txt = '<?xml version="1.0" encoding="UTF-8" standalone="no" ?>
<gpx xmlns="http://www.topografix.com/GPX/1/1" version="1.1">
 <metadata>
  <name>no tracks</name>
 </metadata>
</gpx>';
		$userFolder->newFile('import-fail.gpx')->putContent($txt);

		$response = $this->pageController->importSession('/import-fail.gpx');

		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertEquals('no_device_to_import', $response->getData()['error']);

		// session creation must have been rolled back, no orphan session
		$sessions = $this->sessionMapper->findByUser(self::USER_1);
		$this->assertCount(0, $sessions);
	}

	public function testImportGpxSessionReturnsFileNotFoundForMissingFile(): void {
		$response = $this->pageController->importSession('/does-not-exist.gpx');

		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertEquals('file_not_found', $response->getData()['error']);
	}

	public function testImportGpxSessionReturnsInvalidFormatForNonGpxFile(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::USER_1);
		$userFolder->newFile('not-a-gpx.txt')->putContent('hello');

		$response = $this->pageController->importSession('/not-a-gpx.txt');

		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertEquals('invalid_format', $response->getData()['error']);
	}

	public function testCreatePublicShareSnapshotsUserFilters(): void {
		$config = Server::get(IConfig::class);
		$config->setUserValue(self::USER_1, Application::APP_ID, 'applyfilters', 'true');
		$config->setUserValue(self::USER_1, Application::APP_ID, 'timestampmin', '1500000000');
		$config->setUserValue(self::USER_1, Application::APP_ID, 'satellitesmin', '4');
		$config->setUserValue(self::USER_1, Application::APP_ID, 'lastdays', '2');
		$config->setUserValue(self::USER_1, Application::APP_ID, 'lasthours', '5');
		$config->setUserValue(self::USER_1, Application::APP_ID, 'lastmins', '30');

		try {
			$session = $this->pageController->createSession('public-share-filters-test')->getData();
			$response = $this->pageController->createPublicShare($session['id']);

			$this->assertEquals(Http::STATUS_OK, $response->getStatus());
			$filters = json_decode($response->getData()['filters'], true);
			$this->assertEquals(1500000000, $filters['timestampmin']);
			$this->assertEquals(4, $filters['satellitesmin']);
			$this->assertEquals(2, $filters['lastdays']);
			$this->assertEquals(5, $filters['lasthours']);
			$this->assertEquals(30, $filters['lastmins']);
		} finally {
			$this->deleteFilterUserValues(self::USER_1);
		}
	}

	public function testCreatePublicShareWithoutFilters(): void {
		$session = $this->pageController->createSession('public-share-no-filter-test')->getData();
		$response = $this->pageController->createPublicShare($session['id']);

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$this->assertEquals('[]', $response->getData()['filters']);
	}

	public function testUpdatePublicShareFilters(): void {
		$session = $this->pageController->createSession('public-share-update-filter-test')->getData();
		$share = $this->pageController->createPublicShare($session['id'])->getData();

		$response = $this->pageController->updatePublicShare(
			$session['id'], $share['id'],
			filters: json_encode(['lasthours' => 3, 'timestampmin' => 100]),
		);

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$stored = $this->publicShareMapper->findByIdAndSessionToken($share['id'], $session['token']);
		$this->assertEquals(['lasthours' => 3, 'timestampmin' => 100], json_decode($stored->getFilters(), true));
	}

	public function testCreatePublicShareSeedsRefreshDurationFromUserSetting(): void {
		$config = Server::get(IConfig::class);
		$config->setUserValue(self::USER_1, Application::APP_ID, 'refresh_duration', '30');

		try {
			$session = $this->pageController->createSession('public-share-refresh-seed-test')->getData();
			$response = $this->pageController->createPublicShare($session['id']);

			$this->assertEquals(Http::STATUS_OK, $response->getStatus());
			$stored = $this->publicShareMapper->findById($response->getData()['id']);
			$this->assertEquals(30, $stored->getRefreshDuration());
		} finally {
			$config->deleteUserValue(self::USER_1, Application::APP_ID, 'refresh_duration');
		}
	}

	public function testCreatePublicShareSeedsDefaultRefreshDurationWithoutUserSetting(): void {
		$session = $this->pageController->createSession('public-share-refresh-default-test')->getData();
		$response = $this->pageController->createPublicShare($session['id']);

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$stored = $this->publicShareMapper->findById($response->getData()['id']);
		$this->assertEquals(125, $stored->getRefreshDuration());
	}

	public function testCreatePublicShareSeedsDefaultRefreshDurationWhenUserDisabledLoop(): void {
		$config = Server::get(IConfig::class);
		$config->setUserValue(self::USER_1, Application::APP_ID, 'refresh_duration', '0');

		try {
			$session = $this->pageController->createSession('public-share-refresh-disabled-test')->getData();
			$response = $this->pageController->createPublicShare($session['id']);

			$this->assertEquals(Http::STATUS_OK, $response->getStatus());
			$stored = $this->publicShareMapper->findById($response->getData()['id']);
			$this->assertEquals(125, $stored->getRefreshDuration());
		} finally {
			$config->deleteUserValue(self::USER_1, Application::APP_ID, 'refresh_duration');
		}
	}

	public function testUpdatePublicShareRefreshDuration(): void {
		$session = $this->pageController->createSession('public-share-refresh-update-test')->getData();
		$share = $this->pageController->createPublicShare($session['id'])->getData();

		$response = $this->pageController->updatePublicShare(
			$session['id'], $share['id'], refreshDuration: 30,
		);

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$stored = $this->publicShareMapper->findById($share['id']);
		$this->assertEquals(30, $stored->getRefreshDuration());

		// 0 disables the auto refresh loop
		$response = $this->pageController->updatePublicShare(
			$session['id'], $share['id'], refreshDuration: 0,
		);

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$stored = $this->publicShareMapper->findById($share['id']);
		$this->assertEquals(0, $stored->getRefreshDuration());
	}

	public function testUpdatePublicShareRefreshDurationRejectsInvalidValues(): void {
		$session = $this->pageController->createSession('public-share-refresh-invalid-test')->getData();
		$share = $this->pageController->createPublicShare($session['id'])->getData();

		foreach ([-1, 86401] as $invalidDuration) {
			$response = $this->pageController->updatePublicShare(
				$session['id'], $share['id'], refreshDuration: $invalidDuration,
			);

			$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
			$this->assertEquals('invalid_refresh_duration', $response->getData()['error']);
			$stored = $this->publicShareMapper->findById($share['id']);
			$this->assertNotEquals($invalidDuration, $stored->getRefreshDuration());
		}
	}

	public function testCreateSessionGeneratesStrongTokens(): void {
		$session = $this->pageController->createSession('token-strength-test')->getData();

		$this->assertEquals(1, preg_match('/^[A-Za-z0-9]{40}$/', $session['token']));
		$this->assertEquals(1, preg_match('/^[A-Za-z0-9]{40}$/', $session['publicviewtoken']));
		$this->assertNotEquals($session['token'], $session['publicviewtoken']);
	}

	public function testRotateSessionTokenUpdatesDependentRows(): void {
		$session = $this->pageController->createSession('rotate-token-test')->getData();
		$oldToken = $session['token'];

		$device = $this->pageController->addDeviceReservation($session['id'], 'rotate-device')->getData();
		$pubShare = $this->pageController->createPublicShare($session['id'])->getData();
		$share = $this->pageController->createShare($session['id'], self::USER_2)->getData();

		$response = $this->pageController->rotateSessionToken($session['id'], 'token');
		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$newToken = $response->getData()->getToken();

		$this->assertNotEquals($oldToken, $newToken);
		$this->assertEquals(1, preg_match('/^[A-Za-z0-9]{40}$/', $newToken));

		// the denormalized references follow the new token
		$this->assertEquals($newToken, Server::get(DeviceMapper::class)->find($device->getId())->getSessionToken());
		$this->assertEquals($newToken, Server::get(ShareMapper::class)->findById($share['id'])->getSessionToken());
		$this->assertEquals($newToken, Server::get(PublicShareMapper::class)->findById($pubShare['id'])->getSessionToken());

		// the session is reachable with the new token only
		$stored = $this->sessionMapper->findByToken($newToken);
		$this->assertEquals($session['id'], $stored->getId());
		$this->expectException(DoesNotExistException::class);
		$this->sessionMapper->findByToken($oldToken);
	}

	public function testRotateSessionTokenOfAnotherUserReturnsNotFound(): void {
		$session = $this->pageController2->createSession('other-user-rotate-test')->getData();

		$response = $this->pageController->rotateSessionToken($session['id'], 'token');

		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertEquals('not_found', $response->getData()['error']);
	}

	public function testRotateSessionTokenWithUnknownSessionReturnsNotFound(): void {
		$response = $this->pageController->rotateSessionToken(999999, 'token');

		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertEquals('not_found', $response->getData()['error']);
	}

	public function testRotatePublicViewToken(): void {
		$session = $this->pageController->createSession('rotate-public-view-test')->getData();
		$oldToken = $session['publicviewtoken'];

		$response = $this->pageController->rotateSessionToken($session['id'], 'publicviewtoken');

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$newToken = $response->getData()->getPublicviewtoken();

		$this->assertNotEquals($oldToken, $newToken);
		$this->assertEquals(1, preg_match('/^[A-Za-z0-9]{40}$/', $newToken));

		// the logging token must not be affected
		$stored = $this->sessionMapper->getUserSessionById(self::USER_1, $session['id']);
		$this->assertEquals($session['token'], $stored->getToken());
		$this->assertEquals($newToken, $stored->getPublicviewtoken());
	}

	public function testRotateSessionTokenWithUnknownTypeReturnsBadRequest(): void {
		$session = $this->pageController->createSession('rotate-bad-type-test')->getData();

		$response = $this->pageController->rotateSessionToken($session['id'], 'not_a_type');

		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertEquals('invalid_type', $response->getData()['error']);
	}

	public function testRotateDeviceToken(): void {
		$session = $this->pageController->createSession('rotate-name-token-test')->getData();
		$device = $this->pageController->addDeviceReservation($session['id'], 'rotate-name-test')->getData();
		$oldNameToken = $device->getNametoken();

		$response = $this->pageController->rotateDeviceToken($session['id'], $device->getId());

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$newNameToken = $response->getData()->getNametoken();

		$this->assertNotEquals($oldNameToken, $newNameToken);
		$this->assertEquals(1, preg_match('/^[A-Za-z0-9]{40}$/', $newNameToken));

		$stored = Server::get(DeviceMapper::class)->find($device->getId());
		$this->assertEquals($newNameToken, $stored->getNametoken());
	}

	public function testRotateDeviceTokenOfAnotherUserReturnsNotFound(): void {
		$session = $this->pageController->createSession('other-user-rotate-name-test')->getData();
		$device = $this->pageController->addDeviceReservation($session['id'], 'other-rotate-name-test')->getData();

		$response = $this->pageController2->rotateDeviceToken($session['id'], $device->getId());

		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertEquals('not_found', $response->getData()['error']);
	}

	public function testRotatePublicShareToken(): void {
		$session = $this->pageController->createSession('rotate-pub-share-token-test')->getData();
		$pubShare = $this->pageController->createPublicShare($session['id'])->getData();
		$oldShareToken = $pubShare['sharetoken'];

		$response = $this->pageController->rotatePublicShareToken($session['id'], $pubShare['id']);

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$newShareToken = $response->getData()->getSharetoken();

		$this->assertNotEquals($oldShareToken, $newShareToken);
		$this->assertEquals(1, preg_match('/^[A-Za-z0-9]{40}$/', $newShareToken));

		$stored = $this->publicShareMapper->findById($pubShare['id']);
		$this->assertEquals($newShareToken, $stored->getSharetoken());
	}

	public function testRotatePublicShareTokenOfAnotherUserReturnsNotFound(): void {
		$session = $this->pageController2->createSession('other-user-rotate-pub-share-test')->getData();
		$pubShare = $this->pageController2->createPublicShare($session['id'])->getData();

		$response = $this->pageController->rotatePublicShareToken($session['id'], $pubShare['id']);

		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertEquals('not_found', $response->getData()['error']);
	}

	public function testRotateShareToken(): void {
		$session = $this->pageController->createSession('rotate-share-token-test')->getData();
		$share = $this->pageController->createShare($session['id'], self::USER_2)->getData();
		$oldShareToken = $share['sharetoken'];

		$response = $this->pageController->rotateShareToken($session['id'], $share['id']);

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$newShareToken = $response->getData()->getSharetoken();

		$this->assertNotEquals($oldShareToken, $newShareToken);
		$this->assertEquals(1, preg_match('/^[A-Za-z0-9]{40}$/', $newShareToken));

		$stored = Server::get(ShareMapper::class)->findById($share['id']);
		$this->assertEquals($newShareToken, $stored->getSharetoken());
	}

	public function testRotateShareTokenOfAnotherUserReturnsNotFound(): void {
		$session = $this->pageController2->createSession('other-user-rotate-share-test')->getData();
		$share = $this->pageController2->createShare($session['id'], self::USER_1)->getData();

		$response = $this->pageController->rotateShareToken($session['id'], $share['id']);

		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertEquals('not_found', $response->getData()['error']);
	}

	public function testDownloadAndExportWithNewUiFilters(): void {
		$config = Server::get(IConfig::class);
		$app = new Application();
		$container = $app->getContainer();

		$activityManager = new ActivityManager(
			Server::get(IActivityManager::class),
			$this->sessionService,
			$this->sessionMapper,
			Server::get(DeviceMapper::class),
			$container->get(IL10N::class),
			$container->get(IURLGenerator::class),
			Server::get(LoggerInterface::class),
			self::USER_1,
		);
		$logController = new LogController(
			Application::APP_ID,
			Server::get(IRequest::class),
			$config,
			Server::get(IAppConfig::class),
			Server::get(IManager::class),
			Server::get(IUserManager::class),
			$container->get(IL10N::class),
			Server::get(LoggerInterface::class),
			$activityManager,
			$this->sessionMapper,
			Server::get(DeviceMapper::class),
			Server::get(PointMapper::class),
			Server::get(ProximMapper::class),
			Server::get(GeofenceMapper::class),
			Server::get(ShareMapper::class),
			Server::get(UnitsService::class),
			Server::get(IDBConnection::class),
			Server::get(IMailer::class),
			Server::get(IURLGenerator::class),
			Server::get(WebhookService::class),
			Server::get(QuotaService::class),
			Server::get(ICacheFactory::class),
			self::USER_1,
		);

		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::USER_1);

		$session = $this->pageController->createSession('download-session-new-filters')->getData();
		$token = $session['token'];

		$timestamp = time();
		$recentTs = $timestamp - 3600;
		$oldTs = $timestamp - (86400 * 10);
		$resp = $logController->logPost($token, 'devmanex', 4.46, 3.28, 100, $recentTs, 60, 10, 4, '');
		$this->assertEquals(1, $resp->getData()['done']);
		$deviceId = $resp->getData()['deviceId'];
		$resp = $logController->logPost($token, 'devmanex', 4.5, 3.3, 110, $oldTs, 61, 11, 3, '');
		$this->assertEquals(1, $resp->getData()['done']);

		// enable the new UI filters, only the recent point is in the time range
		$config->setUserValue(self::USER_1, Application::APP_ID, 'applyfilters', 'true');
		$config->setUserValue(self::USER_1, Application::APP_ID, 'timestampmin', (string)($timestamp - (86400 * 5)));

		$exportFilePath = '/downloadSessionDevice.gpx';
		try {
			// download with the new UI filters: only the recent point is exported
			$response = $this->pageController->downloadSession($session['id'], true);
			$content = $this->getStreamedResponseContent($response);
			$this->assertEquals(1, substr_count($content, '<trkpt'));
			$this->assertStringContainsString('<ele>100.00</ele>', $content);
			$this->assertStringNotContainsString('<ele>110.00</ele>', $content);

			// without the flag, the legacy filter storage is used
			// no legacy filter value is set, so all points are exported
			$response = $this->pageController->downloadSession($session['id']);
			$content = $this->getStreamedResponseContent($response);
			$this->assertEquals(2, substr_count($content, '<trkpt'));

			// device export with the new UI filters
			$resp = $this->pageController->exportDevice($session['id'], $deviceId, $exportFilePath, true);
			$content = $userFolder->get($resp->getData()['export_path'])->getContent();
			$this->assertEquals(1, substr_count($content, '<trkpt'));
			$this->assertStringContainsString('<ele>100.00</ele>', $content);
			$this->assertStringNotContainsString('<ele>110.00</ele>', $content);

			// device export without the flag: all points
			$resp = $this->pageController->exportDevice($session['id'], $deviceId, $exportFilePath);
			$content = $userFolder->get($resp->getData()['export_path'])->getContent();
			$this->assertEquals(2, substr_count($content, '<trkpt'));
		} finally {
			$this->deleteFilterUserValues(self::USER_1);
			if ($userFolder->nodeExists($exportFilePath)) {
				$userFolder->get($exportFilePath)->delete();
			}
		}
	}

	public function testIndexProvidesDefaultSettings(): void {
		$config = Server::get(IConfig::class);
		foreach (['chart_zoom_shift_required', 'show_mouse_position_control', 'use_sky', 'compact_mode', 'line_border', 'draggable_points', 'nav_show_hovered_session_bounds'] as $key) {
			$config->deleteUserValue(self::USER_1, Application::APP_ID, $key);
		}

		$providedState = null;
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $data) use (&$providedState) {
				$providedState = $data;
			});
		$controller = $this->getPageControllerWithInitialState($initialState, self::USER_1);

		$response = $controller->index();
		$this->assertEquals(Http::STATUS_OK, $response->getStatus());

		$settings = $providedState['settings'];
		$this->assertEquals('1', $settings['chart_zoom_shift_required']);
		$this->assertEquals('1', $settings['show_mouse_position_control']);
		$this->assertEquals('0', $settings['use_sky']);
		$this->assertEquals('1', $settings['compact_mode']);
		$this->assertEquals('1', $settings['line_border']);
		$this->assertEquals('1', $settings['draggable_points']);
		$this->assertEquals('0', $settings['nav_show_hovered_session_bounds']);
	}

	public function testIndexKeepsSavedSettingsOverDefaults(): void {
		$config = Server::get(IConfig::class);
		$config->setUserValue(self::USER_1, Application::APP_ID, 'chart_zoom_shift_required', '0');
		$config->setUserValue(self::USER_1, Application::APP_ID, 'compact_mode', '0');

		$providedState = null;
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $data) use (&$providedState) {
				$providedState = $data;
			});
		$controller = $this->getPageControllerWithInitialState($initialState, self::USER_1);

		try {
			$controller->index();

			$settings = $providedState['settings'];
			$this->assertEquals('0', $settings['chart_zoom_shift_required']);
			$this->assertEquals('0', $settings['compact_mode']);
		} finally {
			$config->deleteUserValue(self::USER_1, Application::APP_ID, 'chart_zoom_shift_required');
			$config->deleteUserValue(self::USER_1, Application::APP_ID, 'compact_mode');
		}
	}

	private function getPageControllerWithInitialState(IInitialState $initialState, string $userId): PageController {
		$container = (new Application())->getContainer();
		return new PageController(
			Application::APP_ID,
			Server::get(IRequest::class),
			Server::get(LoggerInterface::class),
			$container->get(IL10N::class),
			Server::get(SessionMapper::class),
			$this->sessionService,
			Server::get(DeviceMapper::class),
			Server::get(PublicShareMapper::class),
			Server::get(ShareMapper::class),
			Server::get(GeofenceMapper::class),
			Server::get(ProximMapper::class),
			Server::get(PointMapper::class),
			$initialState,
			Server::get(IAppConfig::class),
			Server::get(IUserManager::class),
			Server::get(ToolsService::class),
			Server::get(MapService::class),
			Server::get(TileServerMapper::class),
			$userId,
		);
	}

	private function getStreamedResponseContent(StreamTraversableResponse $response): string {
		$content = '';
		$output = $this->createMock(IOutput::class);
		$output->method('setOutput')->willReturnCallback(function (string $data) use (&$content) {
			$content .= $data;
		});
		$response->callback($output);
		return $content;
	}

	private function deleteFilterUserValues(string $userId): void {
		$config = Server::get(IConfig::class);
		foreach (['applyfilters', 'timestampmin', 'timestampmax', 'satellitesmin', 'satellitesmax', 'lastdays', 'lasthours', 'lastmins'] as $key) {
			$config->deleteUserValue($userId, Application::APP_ID, $key);
		}
	}

	private function deleteSessionsForUser(string $userId): void {
		$sessions = $this->sessionMapper->findByUser($userId);
		foreach ($sessions as $session) {
			$this->sessionService->deleteSession($session);
		}
	}

	public function testCreateGeofenceRejectsInvalidWebhookUrl(): void {
		$session = $this->pageController->createSession('geofence-url')->getData();
		$device = $this->pageController->addDeviceReservation($session['id'], 'geofence-url-device')->getData();

		$resp = $this->pageController->createGeofence(
			$session['id'], $device->getId(), 'fence',
			1.0, 2.0, 3.0, 4.0,
			'file:///etc/passwd', null, 0, 0,
			0, '', 0,
		);
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $resp->getStatus());
		$this->assertEquals(['error' => 'invalid_url'], $resp->getData());

		$resp = $this->pageController->updateGeofence(
			$session['id'], $device->getId(), 9999,
			null, null, null, null, null,
			'ftp://example.com/hook', null, null, null,
			null, null, null,
		);
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $resp->getStatus());
	}

	public function testGeofenceQuota(): void {
		$session = $this->pageController->createSession('geofence-quota')->getData();
		$device = $this->pageController->addDeviceReservation($session['id'], 'geofence-quota-device')->getData();

		for ($i = 0; $i < GeofenceMapper::MAX_PER_DEVICE; $i++) {
			$resp = $this->pageController->createGeofence(
				$session['id'], $device->getId(), 'fence-' . $i,
				1.0, 2.0, 3.0, 4.0,
				'https://example.com/hook', null, 0, 0,
				0, '', 0,
			);
			$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
		}
		// one more is refused
		$resp = $this->pageController->createGeofence(
			$session['id'], $device->getId(), 'fence-extra',
			1.0, 2.0, 3.0, 4.0,
			'https://example.com/hook', null, 0, 0,
			0, '', 0,
		);
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $resp->getStatus());
		$this->assertEquals(['error' => 'too_many_geofences'], $resp->getData());
	}

	public function testSharedSessionsAreStrippedOfOwnerData(): void {
		$session = $this->pageController->createSession('sharee-strip')->getData();
		$device = $this->pageController->addDeviceReservation($session['id'], 'sharee-device')->getData();
		$this->pageController->createShare($session['id'], self::USER_2);
		$publicShare = $this->pageController->createPublicShare($session['id'])->getData();
		$this->pageController->createGeofence(
			$session['id'], $device->getId(), 'fence',
			1.0, 2.0, 3.0, 4.0,
			'https://example.com/hook', null, 0, 0,
			0, '', 0,
		);

		// the owner sees everything
		$ownerSessions = $this->sessionService->getSessions2(self::USER_1);
		$ownerSession = null;
		foreach ($ownerSessions as $candidate) {
			if ($candidate['id'] === $session['id']) {
				$ownerSession = $candidate;
			}
		}
		$this->assertNotNull($ownerSession);
		$this->assertArrayHasKey('public_shares', $ownerSession);
		$this->assertArrayHasKey('publicviewtoken', $ownerSession);
		$this->assertArrayHasKey('nametoken', $ownerSession['devices'][$device->getId()]);
		$this->assertNotEmpty($ownerSession['devices'][$device->getId()]['geofences']);

		// the sharee only gets view data
		$shareeSessions = $this->sessionService->getSessions2(self::USER_2);
		$shareeSession = null;
		foreach ($shareeSessions as $candidate) {
			if ($candidate['name'] === 'sharee-strip') {
				$shareeSession = $candidate;
			}
		}
		$this->assertNotNull($shareeSession);
		// for sharees the session token is replaced by their share token
		$this->assertNotEquals($session['token'], $shareeSession['token']);
		$this->assertArrayNotHasKey('publicviewtoken', $shareeSession);
		$this->assertArrayNotHasKey('public_shares', $shareeSession);
		$this->assertArrayNotHasKey('nametoken', $shareeSession['devices'][$device->getId()]);
		$this->assertEquals(new \stdClass(), $shareeSession['devices'][$device->getId()]['geofences']);
		$this->assertEquals(new \stdClass(), $shareeSession['devices'][$device->getId()]['proxims']);
		$this->assertEquals('sharee-device', $shareeSession['devices'][$device->getId()]['name']);
	}

	public function testUpdateDeviceRejectsInvalidColorAndShape(): void {
		$session = $this->pageController->createSession('device-color')->getData();
		$device = $this->pageController->addDeviceReservation($session['id'], 'color-device')->getData();

		$resp = $this->pageController->updateDevice($session['id'], $device->getId(), color: '"><script>alert(1)</script>');
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $resp->getStatus());

		$resp = $this->pageController->updateDevice($session['id'], $device->getId(), color: '#00d26a');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());

		$resp = $this->pageController->updateDevice($session['id'], $device->getId(), shape: '"><svg>');
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $resp->getStatus());

		$resp = $this->pageController->updateDevice($session['id'], $device->getId(), shape: 'r');
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
	}

	public function testUpdateGeofenceSendnotifIsIndependentFromSendemail(): void {
		$session = $this->pageController->createSession('geofence-sendnotif')->getData();
		$device = $this->pageController->addDeviceReservation($session['id'], 'geofence-device')->getData();
		$geofence = $this->pageController->createGeofence(
			$session['id'], $device->getId(), 'fence',
			1.0, 2.0, 3.0, 4.0,
			'https://example.com/enter', null, 0, 0,
			0, '', 0,
		)->getData();
		$this->assertFalse($geofence['sendnotif']);

		// updating sendemail only must not change sendnotif
		$geofence = $this->pageController->updateGeofence(
			$session['id'], $device->getId(), $geofence['id'],
			null, null, null, null, null,
			null, null, null, null,
			1, 'someone@example.com', null,
		)->getData();
		$this->assertTrue($geofence['sendemail']);
		$this->assertFalse($geofence['sendnotif']);

		$geofence = $this->pageController->updateGeofence(
			$session['id'], $device->getId(), $geofence['id'],
			null, null, null, null, null,
			null, null, null, null,
			null, null, 1,
		)->getData();
		$this->assertTrue($geofence['sendnotif']);
	}

	public function testUpdateProximSendnotifIsIndependentFromSendemail(): void {
		$session = $this->pageController->createSession('proxim-sendnotif')->getData();
		$device1 = $this->pageController->addDeviceReservation($session['id'], 'proxim-device-1')->getData();
		$device2 = $this->pageController->addDeviceReservation($session['id'], 'proxim-device-2')->getData();
		$proxim = $this->pageController->createProxim(
			$session['id'], $device1->getId(), $session['id'], $device2->getId(),
			10, 20,
			'https://example.com/close', null, 0, 0,
			0, '', 0,
		)->getData();
		$this->assertFalse($proxim['sendnotif']);

		// updating sendemail only must not change sendnotif
		$proxim = $this->pageController->updateProxim(
			$session['id'], $device1->getId(), $proxim['id'],
			null, null, null, null,
			null, null, null, null,
			1, 'someone@example.com', null,
		)->getData();
		$this->assertTrue($proxim['sendemail']);
		$this->assertFalse($proxim['sendnotif']);
	}
}
