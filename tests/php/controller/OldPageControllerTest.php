<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Controller;

use Exception;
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
use OCA\PhoneTrack\Exceptions\QuotaExceededException;
use OCA\PhoneTrack\Service\ImportGpxService;
use OCA\PhoneTrack\Service\QuotaService;
use OCA\PhoneTrack\Service\SessionService;
use OCA\PhoneTrack\Service\ToolsService;
use OCA\PhoneTrack\Service\UnitsService;
use OCA\PhoneTrack\Service\WebhookService;
use OCP\Activity\IManager as IActivityManager;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Mail\IMailer;
use OCP\Notification\IManager;
use OCP\Security\ISecureRandom;
use OCP\Server;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Simple IUserSession implementation that records setUser() calls without
 * touching the process-wide server session.
 */
class RecordingUserSession implements IUserSession {
	/**
	 * @var list<string|null>
	 */
	public array $recordedUsers = [];

	public function setUser($user) {
		$this->recordedUsers[] = $user === null ? null : $user->getUID();
	}

	public function getUser() {
		return null;
	}

	public function isLoggedIn() {
		return false;
	}

	public function login($uid, $password) {
		return false;
	}

	public function logout() {
	}

	public function setVolatileActiveUser(?IUser $user): void {
	}

	public function getImpersonatingUserID(): ?string {
		return null;
	}

	public function setImpersonatingUserID(bool $useCurrentUser = true): void {
	}

	public function isIncognitoMode(): bool {
		return false;
	}

	public function setIncognitoMode(bool $mode): void {
	}
}

#[AllowMockObjectsWithoutExpectations]
class OldPageControllerTest extends TestCase {

	private $request;

	private $pageController;
	private $pageController2;
	private $logController;
	private $logController2;
	private $utilsController;

	private $testSessionToken;
	private $testSessionToken2;
	private $testSessionToken3;
	private $testSessionToken4;
	private $testSessionToken5;
	private $testSessionToExportToken;
	private $testSessionQuota;
	private SessionService $sessionService;
	private DeviceMapper $deviceMapper;
	private ActivityManager $activityManager;
	private IAppConfig $appConfig;

	public static function setUpBeforeClass(): void {
		// CREATE DUMMY USERS
		$userManager = Server::get(IUserManager::class);
		$user1 = $userManager->createUser('test', 'T0T0T0');
		//$accountManager = Server::get(IAccountManager::class);
		//$account1 = $accountManager->getAccount($user1);
		//$account1->setProperty(IAccountManager::PROPERTY_EMAIL, 'toto@toto.net', IAccountManager::SCOPE_LOCAL, IAccountManager::VERIFIED, '');
		//$user1->setPrimaryEMailAddress('toto@toto.net');
		$user1->setSystemEMailAddress('toto@toto.net');
		$userManager->createUser('test2', 'T0T0T0');
		$userManager->createUser('test3', 'T0T0T0');
	}

	protected function setUp(): void {
		$this->appConfig = Server::get(IAppConfig::class);

		$this->request = Server::get(IRequest::class);

		$this->deviceMapper = Server::get(DeviceMapper::class);

		$app = new Application();
		$c = $app->getContainer();

		$this->sessionService = new SessionService(
			Server::get(SessionMapper::class),
			Server::get(DeviceMapper::class),
			Server::get(PublicShareMapper::class),
			Server::get(GeofenceMapper::class),
			Server::get(ProximMapper::class),
			Server::get(ShareMapper::class),
			Server::get(PointMapper::class),
			Server::get(ImportGpxService::class),
			Server::get(IUserManager::class),
			Server::get(IUserSession::class),
			Server::get(IDBConnection::class),
			Server::get(IRootFolder::class),
			Server::get(IConfig::class),
			Server::get(IAppConfig::class),
			Server::get(ISecureRandom::class),
			Server::get(LoggerInterface::class),
			Server::get(TileServerMapper::class),
		);

		$this->activityManager = new ActivityManager(
			Server::get(IActivityManager::class),
			$this->sessionService,
			Server::get(SessionMapper::class),
			Server::get(DeviceMapper::class),
			$c->get(IL10N::class),
			$c->get(IURLGenerator::class),
			$c->get(LoggerInterface::class),
			'test'
		);

		$this->pageController = new OldPageController(
			Application::APP_ID,
			$this->request,
			Server::get(IConfig::class),
			Server::get(IUserManager::class),
			Server::get(LoggerInterface::class),
			$c->get(IL10N::class),
			$this->activityManager,
			Server::get(SessionMapper::class),
			$this->sessionService,
			Server::get(QuotaService::class),
			Server::get(IDBConnection::class),
			Server::get(IRootFolder::class),
			Server::get(IAppManager::class),
			Server::get(IURLGenerator::class),
			Server::get(IManager::class),
			'test'
		);

		$this->pageController2 = new OldPageController(
			Application::APP_ID,
			$this->request,
			Server::get(IConfig::class),
			Server::get(IUserManager::class),
			Server::get(LoggerInterface::class),
			$c->get(IL10N::class),
			$this->activityManager,
			Server::get(SessionMapper::class),
			$this->sessionService,
			Server::get(QuotaService::class),
			Server::get(IDBConnection::class),
			Server::get(IRootFolder::class),
			Server::get(IAppManager::class),
			Server::get(IURLGenerator::class),
			Server::get(IManager::class),
			'test2'
		);

		$this->logController = new LogController(
			Application::APP_ID,
			$this->request,
			Server::get(IConfig::class),
			$this->appConfig,
			Server::get(IManager::class),
			Server::get(IUserManager::class),
			$c->get(IL10N::class),
			Server::get(LoggerInterface::class),
			$this->activityManager,
			Server::get(SessionMapper::class),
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
			'test'
		);

		$this->logController2 = new LogController(
			Application::APP_ID,
			$this->request,
			Server::get(IConfig::class),
			$this->appConfig,
			Server::get(IManager::class),
			Server::get(IUserManager::class),
			$c->get(IL10N::class),
			Server::get(LoggerInterface::class),
			$this->activityManager,
			Server::get(SessionMapper::class),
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
			'test2'
		);

		$this->utilsController = new UtilsController(
			Application::APP_ID,
			$this->request,
			Server::get(IConfig::class),
			Server::get(IAppConfig::class),
			Server::get(IDBConnection::class),
			Server::get(ToolsService::class),
			Server::get(TileServerMapper::class),
			'test'
		);
	}

	public static function tearDownAfterClass(): void {
		$userManager = Server::get(IUserManager::class);
		$user = $userManager->get('test');
		$user->delete();
		$user = $userManager->get('test2');
		$user->delete();
		$user = $userManager->get('test3');
		$user->delete();
	}

	protected function tearDown(): void {
		// in case there was a failure and session was not deleted
		$this->pageController->deleteSession($this->testSessionToken);
		$this->pageController->deleteSession($this->testSessionToken2);
		$this->pageController->deleteSession($this->testSessionToken3);
		$this->pageController->deleteSession($this->testSessionToken4);
		$this->pageController->deleteSession($this->testSessionToken5);
		$this->pageController->deleteSession($this->testSessionToExportToken);
		$this->pageController->deleteSession($this->testSessionQuota);
	}

	public function testQuota() {
		$oldQuota = $this->appConfig->getValueInt(Application::APP_ID, 'pointQuota', lazy: true);
		$this->appConfig->setValueInt(Application::APP_ID, 'pointQuota', 0, lazy: true);

		$resp = $this->utilsController->deleteOptionsValues();
		$resp = $this->pageController->createSession('quotaSession');
		$data = $resp->getData();
		$token = $data['token'];
		$this->testSessionQuota = $token;
		$done = $data['done'];
		$this->assertEquals(1, $done);

		// log
		$now = new \DateTime();
		$timestamp = $now->getTimestamp();
		$resp = $this->logController->addPoint(
			$token, 'dev1', 45.5, 3.4, 111, $timestamp - 10, 100, 80, 12, 'test', 2, 180
		);
		$data = $resp->getData();
		$done = $data['done'];
		$pointid = $data['pointid'];
		$devid1 = $data['deviceid'];
		$resp = $this->logController->addPoint(
			$token, 'dev2', 45.5, 3.4, 111, $timestamp - 11, 100, 80, 12, 'test', 2, 180
		);
		$data = $resp->getData();
		$done = $data['done'];
		$devid2 = $data['deviceid'];
		$this->appConfig->setValueInt(Application::APP_ID, 'pointQuota', 300, lazy: true);
		for ($i = 9; $i > 0; $i--) {
			$resp = $this->logController->addPoint(
				$token, 'dev1', 45.5, 3.4, 111, $timestamp - $i, 100, 80, 12, 'test', 2, 180
			);
			$resp = $this->logController->addPoint(
				$token, 'dev2', 45.5, 3.4, 111, $timestamp - $i - 1, 100, 80, 12, 'test', 2, 180
			);
		}
		// number of points
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);
		$deviceid = null;
		$this->assertEquals(10, count($respSession[$token][$devid1]));
		$this->assertEquals($timestamp - 1, $respSession[$token][$devid1][9][3]);
		$this->assertEquals(10, count($respSession[$token][$devid2]));
		$this->assertEquals($timestamp - 2, $respSession[$token][$devid2][9][3]);

		$this->appConfig->setValueInt(Application::APP_ID, 'pointQuota', 15, lazy: true);

		// test when user chose to block new points
		$resp = $this->utilsController->saveOptionValue(['quotareached' => 'block']);
		$resp = $this->logController->addPoint(
			$token, 'dev1', 45.5, 3.4, 111, $timestamp, 100, 80, 12, 'test', 2, 180
		);
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(10, count($respSession[$token][$devid1]));
		$this->assertEquals(10, count($respSession[$token][$devid2]));
		$this->assertEquals($timestamp - 1, $respSession[$token][$devid1][9][3]);

		$resp = $this->utilsController->saveOptionValue(['quotareached' => 'rotatedev']);
		$resp = $this->logController->addPoint(
			$token, 'dev1', 45.5, 3.4, 111, $timestamp, 100, 80, 12, 'test', 2, 180
		);
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		// dev1 points were deleted to match quota
		$this->assertEquals(5, count($respSession[$token][$devid1]));
		$this->assertEquals(10, count($respSession[$token][$devid2]));
		$this->assertEquals($timestamp, $respSession[$token][$devid1][4][3]);

		$resp = $this->utilsController->saveOptionValue(['quotareached' => 'rotateglob']);
		$resp = $this->logController->addPoint(
			$token, 'dev1', 45.5, 3.4, 111, $timestamp + 1, 100, 80, 12, 'test', 2, 180
		);
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(6, count($respSession[$token][$devid1]));
		$this->assertEquals(9, count($respSession[$token][$devid2]));
		$this->assertEquals($timestamp + 1, $respSession[$token][$devid1][5][3]);
		// first point of dev2 should have been deleted
		$this->assertEquals($timestamp - 10, $respSession[$token][$devid2][0][3]);

		$resp = $this->pageController->deleteSession($token);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$resp = $this->utilsController->deleteOptionsValues();
		$this->appConfig->setValueInt(Application::APP_ID, 'pointQuota', $oldQuota, lazy: true);
	}

	public function testImportIsSubjectToThePointQuota(): void {
		$oldQuota = $this->appConfig->getValueInt(Application::APP_ID, 'pointQuota', 0, lazy: true);
		$this->appConfig->setValueInt(Application::APP_ID, 'pointQuota', 3, lazy: true);
		$userFolder = Server::get(IRootFolder::class)->getUserFolder('test');
		$pointMapper = Server::get(PointMapper::class);
		$sessionMapper = Server::get(SessionMapper::class);

		$points = '';
		for ($i = 0; $i < 5; $i++) {
			$points .= '<trkpt lat="1.0" lon="2.0"><time>2024-01-01T00:00:0' . $i . 'Z</time></trkpt>';
		}
		$userFolder->newFile('/quotaImport.gpx')->putContent('<gpx version="1.1"><trk><name>imported</name><trkseg>' . $points . '</trkseg></trk></gpx>');

		try {
			// an existing session holding the 3 oldest points of the user
			$resp = $this->pageController->createSession('quotaImportOld');
			$oldToken = $resp->getData()['token'];
			$this->testSessionToken5 = $oldToken;
			$timestamp = (new \DateTime())->getTimestamp();
			for ($i = 0; $i < 3; $i++) {
				$resp = $this->logController->addPoint($oldToken, 'olddev', 1.0, 2.0, null, $timestamp - 100 + $i, null, null, null, 'test', null, null);
				$this->assertEquals(1, $resp->getData()['done']);
			}
			$oldDeviceId = (int)$resp->getData()['deviceid'];
			$importedSessionExists = static function () use ($sessionMapper): bool {
				try {
					$sessionMapper->getUserSessionByName('test', 'quotaImport');
					return true;
				} catch (\OCP\AppFramework\Db\DoesNotExistException) {
					return false;
				}
			};

			// the user blocks new points: both import paths are refused and leave nothing behind
			$this->utilsController->saveOptionValue(['quotareached' => 'block']);
			try {
				$this->sessionService->importSession('test', '/quotaImport.gpx');
				$this->fail('The import should have been refused');
			} catch (QuotaExceededException) {
				$this->addToAssertionCount(1);
			}
			$this->assertFalse($importedSessionExists());
			$this->assertEquals(3, $pointMapper->countPointsPerUser('test'));

			$resp = $this->pageController->importSession('/quotaImport.gpx');
			$this->assertEquals(7, $resp->getData()['done']);
			$this->assertFalse($importedSessionExists());
			$this->assertEquals(3, $pointMapper->countPointsPerUser('test'));

			// the user deletes their oldest points instead: the import makes room for its own points
			$this->utilsController->saveOptionValue(['quotareached' => 'rotateglob']);
			$session = $this->sessionService->importSession('test', '/quotaImport.gpx');
			$this->testSessionToken4 = $session->getToken();
			$devices = $this->deviceMapper->findBySessionId($session->getId());
			$this->assertCount(1, $devices);
			$this->assertEquals(5, $this->deviceMapper->countPointsPerDevice($devices[0]->getId()));
			$this->assertEquals(0, $this->deviceMapper->countPointsPerDevice($oldDeviceId));
		} finally {
			$this->utilsController->deleteOptionsValues();
			$this->appConfig->setValueInt(Application::APP_ID, 'pointQuota', $oldQuota, lazy: true);
			$userFolder->get('/quotaImport.gpx')->delete();
		}
	}

	public function testUtils() {
		// DELETE OPTIONS VALUES
		$resp = $this->utilsController->deleteOptionsValues();
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// SET OPTIONS
		$resp = $this->utilsController->saveOptionValue(['lala' => 'lolo']);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// GET OPTIONS
		$resp = $this->utilsController->getOptionsValues();
		$data = $resp->getData();
		$values = $data['values'];
		$this->assertEquals($values['lala'], 'lolo');

		// ADD TILE SERVER
		// $resp = $this->utilsController->deleteTileServer('serv', 'tile');
		// $data = $resp->getData();
		// $done = $data['done'];
		// $this->assertEquals($done, 1);

		$resp = $this->utilsController->addTileServer(
			1, 'serv', 'https://tile.server/x/y/z', 'tile',
		);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
		$data = $resp->getData();
		$tsId = $data->jsonSerialize()['id'];

		$resp = $this->utilsController->addTileServer(
			1, 'serv', 'https://tile.server/x/y/z', 'tile',
		);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
		$data = $resp->getData();
		$tsId2 = $data->jsonSerialize()['id'];

		$resp = $this->utilsController->deleteTileServer($tsId);
		$data = $resp->getData();
		$this->assertEquals($data, 1);

		// SQL INJECTION
		// TODO find something else than deleting options
		//$resp = $this->utilsController->deleteTileServer('serv', 'tile; DELETE FROM oc_phonetrack_options WHERE 1');
		//$data = $resp->getData();
		//$done = $data['done'];
		//$this->assertEquals($done, 1);

		//$resp = $this->utilsController->getOptionsValues();
		//$data = $resp->getData();
		//$values = $data['values'];
		//$this->assertEquals($values['lala'], 'lolo');
	}

	public function testLog() {
		// CLEAR OPTIONS
		$resp = $this->utilsController->deleteOptionsValues();
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// CREATE SESSION
		$resp = $this->pageController->createSession('logSession');
		$data = $resp->getData();
		$token = $data['token'];
		$this->testSessionToken4 = $token;
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// LOG
		$this->logController->logOsmand($token, 'dev1', 44.4, 3.33, 450, 60, 10, 200, 199);
		$this->logController->logGpsloggerGet($token, 'dev1', 44.5, 3.34, 460, 55, 10, 200, 198);
		$this->logController->logOwntracks($token, 44.6, 3.35, 'dev1', 'dev1', 197, 470, 200, 50);
		$this->logController->logUlogger($token, 44.7, 3.36, 480, 'dev1', 200, 196, 'addpos');
		$this->logController->logTraccar($token, 44.6, 3.35, 470, 'dev1', 'id', 200, 195, 45, 2, 180);
		$gprmc = '$GPRMC,081836,A,3751.65,S,14507.36,E,000.0,360.0,130998,011.3,E*62';
		$this->logController->logOpengts($token, $gprmc, 'dev1', 'dev1', 195, 40);
		$this->logController->logGpsloggerPost($token, 'dev1', 44.5, 3.34, 200, 490, 35, 10, 199);
		$this->logController->logGet($token, 'dev1', 44.5, 3.344, 499, 25, 10, 200, 198, 2, 180);

		$this->logController->logOpengtsPost($token, 'dev1', 'id', 'dev', 44.5, 3.344, 25, $gprmc);

		// get deviceid
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);
		$deviceid = null;
		foreach ($respSession[$token] as $k => $v) {
			$deviceid = $k;
		}

		// test get device owner
		$owner = $this->deviceMapper->getSessionOwnerOfDevice($deviceid);
		$this->assertEquals('test', $owner);

		// save options
		$resp = $this->utilsController->saveOptionValue([
			'autoexportpath' => '/plop',
			'hourmin' => '',
			'minutemin' => '',
			'secondmin' => '',
			'hourmax' => '',
			'minutemax' => '',
			'secondmax' => '',
			'lastdays' => '3',
			'lasthours' => '4',
			'lastmins' => '3',
			'accuracymin' => '',
			'accuracymax' => '',
			'elevationmin' => '',
			'elevationmax' => '',
			'batterymin' => '',
			'batterymax' => '',
			'satellitesmin' => '',
			'satellitesmax' => '',
			'datemin' => 8000,
			'datemax' => 1516748400,
			'applyfilters' => 'false',
			'activeSessions' => '{"' . $token . '":{"' . $deviceid . '":{"zoom":false,"line":true,"point":true},"2":{"zoom":false,"line":true,"point":true},"582":{"zoom":false,"line":true,"point":false}}}'
		]);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// TRACK
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);
		foreach ($respSession[$token] as $k => $v) {
			$pointList = $v;
			$this->assertEquals(count($pointList), 8);
			$this->assertEquals($pointList[0][7], 60);
		}

		// STRESS LOG
		// empty sessionid
		$this->logController->logOsmand('', 'dev1', 44.4, 3.33, 450, 60, 10, 200, 199);
		$resp = $this->pageController->getSessions();
		$data = $resp->getData();
		$this->assertEquals(count($data['sessions']), 1);
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);
		foreach ($respSession[$token] as $k => $v) {
			$pointList = $v;
			$this->assertEquals(count($pointList), 8);
			$this->assertEquals($pointList[0][7], 60);
		}

		// empty lat
		try {
			$this->logController->logOsmand($token, 'dev1', '', 3.33, 450, 60, 10, 200, 199);
		} catch (Exception|Throwable $e) {
		}
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);
		foreach ($respSession[$token] as $k => $v) {
			$pointList = $v;
			$this->assertEquals(count($pointList), 8);
			$this->assertEquals($pointList[0][7], 60);
		}

		// empty lon
		try {
			$this->logController->logOsmand($token, 'dev1', 4.44, '', 450, 60, 10, 200, 199);
		} catch (Exception|Throwable $e) {
		}
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);
		foreach ($respSession[$token] as $k => $v) {
			$pointList = $v;
			$this->assertEquals(count($pointList), 8);
			$this->assertEquals($pointList[0][7], 60);
		}

		// empty timestamp
		$this->logController->logOsmand($token, 'dev1', 4.44, 3.33, null, 60, 10, 200, 199);
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);
		foreach ($respSession[$token] as $k => $v) {
			$pointList = $v;
			$this->assertEquals(count($pointList), 8);
			$this->assertEquals($pointList[0][7], 60);
		}

		// empty battery, sat, acc, alt and too big timestamp
		$this->logController->logOsmand($token, 'dev1', 4.44, 3.33, 10000000001);
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);
		foreach ($respSession[$token] as $k => $v) {
			$pointList = $v;
			$this->assertEquals(count($pointList), 9);
			$this->assertEquals($pointList[0][7], 60);
		}

		// empty user agent
		$this->logController->logPost($token, 'dev1', 4.44, 3.33, 100, 470, 60, 10, 200);
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);
		foreach ($respSession[$token] as $k => $v) {
			$pointList = $v;
			$this->assertEquals(count($pointList), 10);
			$this->assertEquals($pointList[0][7], 60);
		}

		// wrong session and logGet
		$this->logController->logOsmand($token . 'a', 'dev1', 44.4, 3.33, 450, 60, 10, 200, 199);
		$resp = $this->pageController->getSessions();
		$data = $resp->getData();
		$this->assertEquals(count($data['sessions']), 1);

		// SQL INJECTION
		// using device name
		$this->logController->logOsmand(
			$token, 'dev1; DELETE FROM oc_phonetrack_points WHERE deviceid=' . $deviceid . ';',
			44.9, 3.33, 450, 60, 10, 200, 199
		);
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);
		foreach ($respSession[$token] as $k => $v) {
			if ($k === $deviceid) {
				$pointList = $v;
				$this->assertEquals(count($pointList), 10);
				$this->assertEquals($pointList[0][7], 60);
			}
		}

		// SQL INJECTION
		// with token
		$this->logController->logOsmand(
			$token . '; DELETE FROM oc_phonetrack_points WHERE deviceid=' . $deviceid . ';', 'dev1',
			44.9, 3.33, 450, 60, 10, 200, 199
		);
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);
		foreach ($respSession[$token] as $k => $v) {
			if ($k === $deviceid) {
				$pointList = $v;
				$this->assertEquals(count($pointList), 10);
				$this->assertEquals($pointList[0][7], 60);
			}
		}

		// CHECK NAME RESERVATION
		$resp = $this->pageController->addNameReservation($token, 'resName');
		$data = $resp->getData();
		$done = $data['done'];
		$reservToken = $data['nametoken'];
		$this->assertEquals($done, 1);

		// then try to log with another user (simulates not logged in), it should not work
		$this->logController2->logOsmand($token, 'resName', 4.44, 3.33, 500, 60, 10, 200, 199);
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession[$token]), 2);

		// but if you try to log with reserved name (not name token) and you're logged in as the ower : it should work
		$this->logController->logOsmand($token, 'resName', 4.44, 3.33, 500, 60, 10, 200, 199);
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession[$token]), 3);

		// then try to log with name token, this should work also
		$this->logController->logOsmand($token, $reservToken, 4.44, 3.33, 500, 60, 10, 200, 199);
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession[$token]), 3);

		// empty deviceid => log works, device name is 'unknown'
		$this->logController->logOsmand($token, '', 44.4, 3.33, 450, 60, 10, 200, 199);
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);
		$this->assertEquals(count($respSession[$token]), 4);

		// no device name but one tid
		$this->logController->logOwntracks($token, 44.6, 3.35, '', 'dev1', 197, 470, 200, 50);

		// no device name but one tid
		$this->logController->logPost($token, 'dev1', 44.6, 3.35, 197, 470, 200, 50, 10, 'browser');

		// GPRMC
		$gprmc = '$GPRMC,081839,A,3751.65,S,14507.36,W,000.0,360.0,130998,011.3,E*62';
		$this->logController->logOpengts($token, $gprmc, 'dev1', 'dev1', 195, 40);

		// log multiple
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$nbPoints = count($respSession[$token][$deviceid]);

		$points = [
			[43.65339660644531, 3.8572182655334473, 1547460652, '', 20, '43.0', '0', 'PhoneTrack\/0.0.6', '0.0', '0.0'],
			[43.65339660644532, 3.8572182655334473, 1547460653, '', 20, '43.0', '0', 'PhoneTrack\/0.0.6', '0.0', '0.0'],
			[43.65339660644533, 3.8572182655334473, 1547460654, '', 20, '43.0', '0', 'PhoneTrack\/0.0.6', '0.0', '0.0'],
			[43.65339660644534, 3.8572182655334473, 1547460655, '', 20, '43.0', '0', 'PhoneTrack\/0.0.6', '0.0', '0.0'],
		];
		$this->appConfig->setValueInt(Application::APP_ID, 'pointQuota', 300, lazy: true);
		$this->logController->logPostMultiple($token, 'dev1', $points);

		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];

		$this->assertEquals($nbPoints + 4, count($respSession[$token][$deviceid]));
	}

	public function testPage() {
		// CLEAR OPTIONS
		$resp = $this->utilsController->deleteOptionsValues();
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// CREATE SESSION
		$resp = $this->pageController->createSession('testSession');

		$data = $resp->getData();
		$token = $data['token'];
		$this->testSessionToken = $token;
		$done = $data['done'];

		// sessions are not public by default anymore, make it public
		// for the publicWebLogTrack part of this test
		$resp = $this->pageController->setSessionPublic($token, 1);
		$this->assertEquals(1, $resp->getData()['done']);

		$this->assertEquals($done, 1);

		$resp = $this->pageController->createSession('otherSession');

		$data = $resp->getData();
		$token2 = $data['token'];
		$this->testSessionToken2 = $token2;
		$done = $data['done'];

		$this->assertEquals($done, 1);

		// sessions are not public by default anymore, make it public
		// for the public tracking part of this test
		$resp = $this->pageController->setSessionPublic($token2, 1);
		$this->assertEquals(1, $resp->getData()['done']);

		// AUTO EXPORT and AUTO PURGE
		$resp = $this->pageController->setSessionAutoExport($token, 'monthly');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$resp = $this->pageController->setSessionAutoExport($token . 'a', 'monthly');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->setSessionAutoPurge($token, 'month');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$resp = $this->pageController->setSessionAutoPurge($token . 'a', 'month');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$userFolder = Server::get(IRootFolder::class)->getUserFolder('test');
		$now = new \DateTime();
		$timestamp = $now->getTimestamp();

		// do the auto export
		$resp = $this->utilsController->saveOptionValue(['autoexportpath' => '/autoex']);
		for ($i = 10; $i >= 0; $i--) {
			$this->logController->logPost($token, 'devautoex', 4.46, 3.28, 100, $timestamp - (604800 * $i), 60, 10, 200, 'testUA');
		}
		// just get the deviceid
		$resp = $this->logController->addPoint(
			$token, 'devautoex', 45.5, 3.4, 111, $timestamp - (3 * 604700), 100, 80, 12,
			'AAAAAAAAtest', 2, 180
		);
		$data = $resp->getData();
		$done = $data['done'];
		$pointid = $data['pointid'];
		$deviceid = $data['deviceid'];
		// check number of points
		$sessions = [[$token, [$deviceid => 400], null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$pointListBeforePurge = $respSession[$token][$deviceid];
		$this->assertTrue(count($pointListBeforePurge) > 0);

		iterator_to_array($this->sessionService->cronAutoExport());

		// check number of points
		$sessions = [[$token, [$deviceid => 400], null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$pointListAfterPurge = $respSession[$token][$deviceid];
		$this->assertTrue(count($pointListAfterPurge) > 0);
		$this->assertTrue(count($pointListAfterPurge) < count($pointListBeforePurge));

		//echo $userfolder->search('.gpx')[0]->getContent();
		// check something was exported
		$this->assertEquals(count($userFolder->get('/autoex')->getDirectoryListing()), 1);
		$search = $userFolder->get('/autoex')->search('.gpx');
		$this->assertEquals(count($search), 1);
		$search[0]->delete();
		$resp = $this->pageController->setSessionAutoExport($token, 'weekly');
		// do it again to test when export dir already exists and test weekly
		iterator_to_array($this->sessionService->cronAutoExport());
		$search = $userFolder->get('/autoex')->search('.gpx');
		$this->assertEquals(count($search), 1);

		// check the auto export impersonates the user while exporting
		// and restores the session afterwards
		$recordingUserSession = new RecordingUserSession();
		$recordingSessionService = new SessionService(
			Server::get(SessionMapper::class),
			Server::get(DeviceMapper::class),
			Server::get(PublicShareMapper::class),
			Server::get(GeofenceMapper::class),
			Server::get(ProximMapper::class),
			Server::get(ShareMapper::class),
			Server::get(PointMapper::class),
			Server::get(ImportGpxService::class),
			Server::get(IUserManager::class),
			$recordingUserSession,
			Server::get(IDBConnection::class),
			Server::get(IRootFolder::class),
			Server::get(IConfig::class),
			Server::get(IAppConfig::class),
			Server::get(ISecureRandom::class),
			Server::get(LoggerInterface::class),
			Server::get(TileServerMapper::class),
		);
		iterator_to_array($recordingSessionService->cronAutoExport());
		$this->assertContains('test', $recordingUserSession->recordedUsers);
		$this->assertNull($recordingUserSession->recordedUsers[count($recordingUserSession->recordedUsers) - 1]);

		// the user session must still not be set
		$this->assertNull(Server::get(IUserSession::class)->getUser());

		$this->pageController->deleteDevice($token, $deviceid);

		// MANUAL EXPORT
		$resp = $this->pageController->createSession('sessionToExport');
		$data = $resp->getData();
		$exportToken = $data['token'];
		$this->testSessionToExportToken = $exportToken;
		for ($i = 5; $i > 0; $i--) {
			$this->logController->logPost($exportToken, 'devmanex', 4.46, 3.28, 100, $timestamp - (604800 * $i), 60, 10, 200, '');
		}
		for ($i = 5; $i > 0; $i--) {
			$this->logController->logPost($exportToken, 'devmanex2222', 4.46, 3.28, 100, $timestamp - (604800 * $i), 60, 10, 200, '');
		}
		$resp = $this->pageController->export('sessionToExport', $exportToken, '/sessionToExport.gpx');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals(true, $done);
		$this->assertEquals(true, $userFolder->nodeExists('/sessionToExport.gpx'));
		// do it again to overwrite the file
		$resp = $this->pageController->export('sessionToExport', $exportToken, '/sessionToExport.gpx');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals(true, $done);
		$this->assertEquals(true, $userFolder->nodeExists('/sessionToExport.gpx'));
		//echo $userfolder->get('/sessionToExport.gpx')->getContent();
		$userFolder->get('/sessionToExport.gpx')->delete();
		// do it again with one file per device
		$resp = $this->utilsController->saveOptionValue(['exportoneperdev' => 'true']);
		$resp = $this->pageController->export('sessionToExport', $exportToken, '/sessionToExport.gpx');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals(true, $done);
		$this->assertEquals(true, $userFolder->nodeExists('/sessionToExport_devmanex.gpx'));
		$this->assertEquals(true, $userFolder->nodeExists('/sessionToExport_devmanex2222.gpx'));

		$resp = $this->pageController->deleteSession($exportToken);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// AUTO PURGE
		$resp = $this->pageController->setSessionAutoPurge($token, 'day');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$resp = $this->pageController->setSessionAutoPurge($token . 'a', 'monthly');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		// STRESS CREATE SESSION
		$resp = $this->pageController->createSession('testSession');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);
		$resp = $this->pageController->createSession('');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		// SHARE SESSION
		$resp = $this->pageController->addUserShare($token, 'test3');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);
		$resp = $this->pageController->addUserShare($token, 'test2');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// STRESS SHARE SESSION
		$resp = $this->pageController->addUserShare($token, 'test2doesnotexist');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 4);
		$resp = $this->pageController->addUserShare($token, '');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 4);
		$resp = $this->pageController->addUserShare('dummytoken', 'test2');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);
		$resp = $this->pageController->addUserShare('', 'test2');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);
		$resp = $this->pageController->addUserShare(null, 'test2');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);
		$resp = $this->pageController->addUserShare($token, 'test2');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		// UNSHARE SESSION
		$resp = $this->pageController->deleteUserShare($token, 'test3');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// STRESS UNSHARE SESSION
		$resp = $this->pageController->deleteUserShare($token, 'test3');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);
		$resp = $this->pageController->deleteUserShare($token, null);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);
		$resp = $this->pageController->deleteUserShare($token, '');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);
		$resp = $this->pageController->deleteUserShare($token, 'dummy');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);
		$resp = $this->pageController->deleteUserShare('dummytoken', 'test2');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);
		$resp = $this->pageController->deleteUserShare(null, 'test2');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);
		$resp = $this->pageController->deleteUserShare('', 'test2');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		// ADD POINTS
		$resp = $this->logController->addPoint($token, 'testDevProx', 45.5, 3.4, 111, 456, 100, 80, 12, 'tests', 2, 180);
		$data = $resp->getData();
		$done = $data['done'];
		$deviceidProx = $data['deviceid'];
		$resp = $this->logController->addPoint($token, 'testDev', 45.5, 3.4, 111, 456, 100, 80, 12, 'tests', 2, 180);
		$data = $resp->getData();
		$done = $data['done'];
		$pointid = $data['pointid'];
		$deviceid = $data['deviceid'];
		$this->assertEquals($done, 1);
		$this->assertEquals(intval($pointid) > 0, true);
		$this->assertEquals(intval($deviceid) > 0, true);

		$resp = $this->logController->addPoint($token, 'testDev', 45.6, 3.5, 200, 460, 100, 75, 14, 'tests_uaA', 2, 180);
		$resp = $this->logController->addPoint($token, 'testDev', 45.7, 3.6, 220, 470, 100, 70, 11, 'tests_uaB', 2, 180);
		$resp = $this->logController->addPoint($token, 'testDev', 45.7, 3.6, 220, $timestamp, 100, 70, 11, 'tests_uaC', 2, 180);
		$resp = $this->logController->addPoint($token, 'testDev', 45.7, 3.6, 220, $timestamp - 3600, 100, 70, 11, 'tests_uaD', 2, 180);

		// STRESS ADD POINT
		$resp = $this->logController->addPoint($token, '', 45.5, 3.4, 111, 456, 100, 80, 12, 'tests', 2, 180);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);
		$resp = $this->logController->addPoint('', '', 45.5, 3.4, 111, 456, 100, 80, 12, 'tests', 2, 180);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);
		$resp = $this->logController->addPoint('dummytoken', 'testDev', 45.5, 3.4, 111, 456, 100, 80, 12, 'tests', 2, 180);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		// GET SESSIONS
		$resp = $this->pageController->getSessions();

		$data = $resp->getData();
		$name = $data['sessions'][1][0];

		$this->assertEquals($name, 'testSession');

		// CHECK SESSION IS SHARED WITH A USER
		$cond = (count($data['sessions'][1]) > 4
					and $data['sessions'][1][1] === $token
					and count($data['sessions'][1][5]) > 0
					and $data['sessions'][1][5]['test2'] === 'test2')
				|| (count($data['sessions'][0]) > 4
					and $data['sessions'][0][1] === $token
					and count($data['sessions'][0][5]) > 0
					and $data['sessions'][0][5]['test2'] === 'test2');
		$this->assertEquals($cond, true);

		// save options
		$resp = $this->utilsController->saveOptionValue([
			'autoexportpath' => '/plop',
			'acccirclecheck' => 'true',
			'hourmin' => '',
			'minutemin' => '',
			'secondmin' => '',
			'hourmax' => '',
			'minutemax' => '',
			'secondmax' => '',
			'lastdays' => '3',
			'lasthours' => '4',
			'lastmins' => '3',
			'accuracymin' => '',
			'accuracymax' => '',
			'elevationmin' => '',
			'elevationmax' => '',
			'batterymin' => '',
			'batterymax' => '',
			'satellitesmin' => '',
			'satellitesmax' => '',
			'datemin' => 8000,
			'datemax' => 1516748400,
			'applyfilters' => 'false',
			'activeSessions' => '{"' . $token . '":{"' . $deviceid . '":{"zoom":false,"line":true,"point":true},"2":{"zoom":false,"line":true,"point":true},"582":{"zoom":false,"line":true,"point":false}}}'
		]);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// GEOFENCE
		// device ids are received as strings in HTTP requests so they are passed as strings in the test
		$resp = $this->pageController->addGeofence($token, '' . $deviceid, 'testfence', 20.2, 21.1, 4.3, 5.2, '', '', 0, 0, 0, '', 1);
		$data = $resp->getData();
		$done = $data['done'];
		$fenceid = $data['fenceid'];
		$this->assertEquals($done, 1);

		$resp = $this->pageController->addGeofence($token, $deviceidProx, 'testfence2', 20.2, 21.1, 4.3, 5.2, 'https://dumdumdum.net/dumdum', 'https://dumdumdum.net/dumdum2', 0, 0, 1, '', 1);
		$data = $resp->getData();
		$done = $data['done'];
		$fenceid = $data['fenceid'];
		$this->assertEquals($done, 1);
		$resp = $this->pageController->addGeofence($token, $deviceidProx, 'testfence3', 20.2, 21.1, 4.3, 5.2, 'https://dumdumdum.net/dumdum?plop=1', 'https://dumdumdum.net/dumdum2?plop=2', 1, 1, 0, '', 1);

		// log with geofence
		$this->logController->logPost($token, 'testDevProx', 4.44, 3.33, 100, 470, 60, 10, 200, '');
		$this->logController->logPost($token, 'testDevProx', 20.5, 4.4, 100, 471, 60, 10, 200, '');

		$resp = $this->pageController->addGeofence($token, $deviceid, 'testfence', 20.2, 21.1, 4.3, 5.2, '', '', 0, 0, 0, '', 1);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		$resp = $this->pageController->addGeofence($token . 'a', $deviceid, 'testfence', 20.2, 21.1, 4.3, 5.2, '', '', 0, 0, 0, '', 1);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->addGeofence($token, 9876, 'testfence', 20.2, 21.1, 4.3, 5.2, '', '', 0, 0, 0, '', 1);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->deleteGeofence($token . 'a', $deviceid, $fenceid);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->deleteGeofence($token, 98765, $fenceid);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->deleteGeofence($token, '' . $deviceid, $fenceid);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// PROXIM
		$resp = $this->pageController->addProxim($token, $deviceid, $token, 'testDevProx', 400000, 1000000, 'https://dumdumdum.net/dumdum?plop=1', 'https://dumdumdum.net  /dumdum2?plop=2', 0, 0, 1, '', 1);
		$resp = $this->pageController->addProxim($token, '' . $deviceid, $token, 'testDevProx', 400000, 1000000, 'https://dumdumdum.net/dumdum?plop=1', 'https://dumdumdum.net  /dumdum2?plop=2', 1, 1, 0, '', 1);
		$data = $resp->getData();
		$done = $data['done'];
		$proxid = $data['proximid'];
		$this->assertEquals($done, 1);

		// log with proxim
		//$resp = $this->logController->addPoint($token, 'testDev', 45.7, 3.6, 220, $timestamp, 100, 70, 11, 'tests', 2, 180);
		$this->logController->logPost($token, 'testDevProx', 4.44, 3.33, 100, 470, 60, 10, 200, 'ua1');
		$this->logController->logPost($token, 'testDevProx', 45.69999, 3.5999, 100, $timestamp + 1, 60, 10, 200, 'ua2');
		$this->logController->logPost($token, 'testDevProx', 10.69999, 13.5999, 100, $timestamp + 2, 60, 10, 200, 'ua3');

		$resp = $this->pageController->addProxim($token, $deviceid, $token, 'testDevProxFake', 400, 1000, '', '', 0, 0, 0, '', 1);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 5);

		$resp = $this->pageController->addProxim($token, $deviceid, $token . 'a', 'testDevProx', 400, 1000, '', '', 0, 0, 0, '', 1);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		$resp = $this->pageController->addProxim($token . 'a', $deviceid, $token, 'testDevProx', 400, 1000, '', '', 0, 0, 0, '', 1);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->addProxim($token, 98765, $token, 'testDevProx', 400, 1000, '', '', 0, 0, 0, '', 1);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->deleteProxim($token . 'a', $deviceid, $proxid);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->deleteProxim($token, 98765, $proxid);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->deleteProxim($token, $deviceid, 98765);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 0);

		$resp = $this->pageController->deleteProxim($token, '' . $deviceid, $proxid);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// track to get geofences and proxims
		$resp = $this->pageController->addProxim($token, $deviceid, $token, 'testDevProx', 400, 1000, '', '', 0, 0, 0, '', 1);
		$resp = $this->pageController->addGeofence($token, $deviceid, 'testfence1', 44.0, 46.1, 3.3, 5.2, '', '', 0, 0, 0, '', 1);
		// no point load limit
		$resp = $this->utilsController->saveOptionValue([
			'nbpointsload' => '',
			'hourmin' => '',
			'minutemin' => '',
			'secondmin' => '',
			'hourmax' => '',
			'minutemax' => '',
			'secondmax' => '',
			'lastdays' => '3',
			'lasthours' => '4',
			'lastmins' => '3',
			'accuracymin' => '',
			'accuracymax' => '',
			'elevationmin' => '',
			'elevationmax' => '',
			'batterymin' => '',
			'batterymax' => '',
			'satellitesmin' => '',
			'satellitesmax' => '',
			'datemin' => '',
			'datemax' => '',
			'applyfilters' => 'true',
		]);
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$respgeofences = $data['geofences'];
		$respproxims = $data['proxims'];
		$this->assertEquals(true, count($respgeofences[$token][$deviceid]) > 0);
		$this->assertEquals(true, count($respproxims[$token][$deviceid]) > 0);
		// two filtered points expected
		$this->assertEquals(2, count($respSession[$token][$deviceid]));
		$resp = $this->utilsController->saveOptionValue(['nbpointsload' => '10000']);

		$resp = $this->pageController->deleteDevice($token, $deviceidProx);

		// TRACK
		$resp = $this->utilsController->saveOptionValue([
			'applyfilters' => 'false',
		]);
		$sessions = [[$token, [$deviceid => 400], [$deviceid => 1]]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$pointList = $respSession[$token][$deviceid];

		$this->assertEquals(5, count($pointList));
		$this->assertEquals($pointList[2][7], 70);
		$lastPointID = $pointList[2][0];

		// no first point
		$sessions = [[$token, [$deviceid => 400], null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$pointList = $respSession[$token][$deviceid];
		$this->assertEquals(count($pointList) > 0, true);

		// PUBLIC WEB LOG TRACK
		$sessions = [[$token, [$deviceid => 400], null]];
		$resp = $this->pageController->publicWebLogTrack($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);

		$sessions = [[$token, null, null]];
		$resp = $this->pageController->publicWebLogTrack($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);

		// set device shape
		$resp = $this->pageController->setDeviceShape($token, $deviceid, 't');
		$data = $resp->getData();
		$resp = $data['done'];
		$this->assertEquals($resp, 1);

		$resp = $this->pageController->setDeviceShape($token, 987654, 't');
		$data = $resp->getData();
		$resp = $data['done'];
		$this->assertEquals($resp, 3);

		$resp = $this->pageController->setDeviceShape($token . 'a', $deviceid, 't');
		$data = $resp->getData();
		$resp = $data['done'];
		$this->assertEquals($resp, 2);

		// set device alias
		$resp = $this->pageController->setDeviceAlias($token, $deviceid, 'superalias');
		$data = $resp->getData();
		$resp = $data['done'];
		$this->assertEquals($resp, 1);

		$resp = $this->pageController->setDeviceAlias($token, 98765, 'superalias');
		$data = $resp->getData();
		$resp = $data['done'];
		$this->assertEquals($resp, 2);

		$resp = $this->pageController->setDeviceAlias($token . 'a', $deviceid, 'superalias');
		$data = $resp->getData();
		$resp = $data['done'];
		$this->assertEquals($resp, 3);

		$resp = $this->pageController->setDeviceAlias($token, $deviceid, null);
		$data = $resp->getData();
		$resp = $data['done'];
		$this->assertEquals($resp, 4);

		$resp = $this->pageController->setDeviceAlias($token, $deviceid, '');
		$data = $resp->getData();
		$resp = $data['done'];
		$this->assertEquals($resp, 1);

		// STRESS TRACK
		$sessions = null;
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$respColors = $data['colors'];
		$respNames = $data['names'];
		$this->assertEquals(count($respSession), 0);
		$this->assertEquals(count($respColors), 0);
		$this->assertEquals(count($respNames), 0);

		$sessions = [['', null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$respColors = $data['colors'];
		$respNames = $data['names'];
		$this->assertEquals(count($respSession), 0);
		$this->assertEquals(count($respColors), 0);
		$this->assertEquals(count($respNames), 0);

		$sessions = [[$token, [$deviceid => $timestamp + 10000], [$deviceid => 1]]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$respColors = $data['colors'];
		$respNames = $data['names'];
		$this->assertEquals(count($respSession), 1);
		$this->assertEquals(count($respColors), 0);
		$this->assertEquals(count($respNames), 0);
		$this->assertEquals(count($respSession[$token]), 0);

		// UPDATE POINT
		$resp = $this->pageController->updatePoint($token, $deviceid, $lastPointID,
			45.11, 3.11, 210, 480, 99, 65, 10, 'tests_modif', 2, 180);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// STRESS UPDATE POINT
		$resp = $this->pageController->updatePoint($token, $deviceid, 666,
			45.11, 3.11, 210, 480, 99, 65, 10, 'tests_modif', 2, 180);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->updatePoint($token, 666, $lastPointID,
			45.11, 3.11, 210, 480, 99, 65, 10, 'tests_modif', 2, 180);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		$resp = $this->pageController->updatePoint('dumdum', $deviceid, $lastPointID,
			45.11, 3.11, 210, 480, 99, 65, 10, 'tests_modif', 2, 180);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 4);

		// TRACK AGAIN
		$sessions = [[$token, [$deviceid => 400], [$deviceid => 1]]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$pointList = $respSession[$token][$deviceid];

		$this->assertEquals(5, count($pointList));
		$this->assertEquals($pointList[2][7], 65);
		$this->assertEquals($pointList[2][8], 'tests_modif');
		$this->assertEquals($pointList[2][4], 99);
		$this->assertEquals($pointList[2][3], 480);
		$this->assertEquals($pointList[2][6], 210);
		$this->assertEquals($pointList[2][5], 10);

		//DELETE POINT
		$resp = $this->pageController->deletePoints($token, $deviceid, [$pointid]);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// STRESS DELETE POINT
		$resp = $this->pageController->deletePoints($token, $deviceid, [666]);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$resp = $this->pageController->deletePoints($token, $deviceid, []);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->deletePoints($token, 666, [$pointid]);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		$resp = $this->pageController->deletePoints('dumdum', $deviceid, [$pointid]);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 4);

		// TRACK AFTER DELETE POINT
		$sessions = [[$token, [$deviceid => 400], [$deviceid => 1]]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$pointList = $respSession[$token][$deviceid];

		$this->assertEquals(4, count($pointList));

		// RENAME SESSION
		$resp = $this->pageController->renameSession($token, 'renamedTestSession');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// STRESS RENAME SESSION
		$resp = $this->pageController->renameSession('dumdum', 'yeyeah');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->renameSession($token, '');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		$resp = $this->pageController->renameSession($token, null);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		// GET SESSIONS TO CHECK NAME
		$resp = $this->pageController->getSessions();

		$data = $resp->getData();
		$name = $data['sessions'][1][0];

		$this->assertEquals($name, 'renamedTestSession');

		// RENAME DEVICE
		$resp = $this->pageController->renameDevice($token, $deviceid, 'renamedTestDev');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// STRESS RENAME DEVICE
		$resp = $this->pageController->renameDevice($token, 666, 'renamedTestDev');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->renameDevice('dumdum', $deviceid, 'renamedTestDev');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		$resp = $this->pageController->renameDevice($token, $deviceid, '');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 4);

		// get device name
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$respNames = $data['names'];

		$this->assertEquals($respNames[$token][$deviceid], 'renamedTestDev');

		// REAFFECT DEVICE
		$resp = $this->pageController->reaffectDevice($token, $deviceid, $token2);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// STRESS REAFFECT DEVICE
		$resp = $this->pageController->reaffectDevice('dumdum', $deviceid, $token2);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->reaffectDevice($token, 666, $token2);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 4);

		$resp = $this->pageController->reaffectDevice($token, $deviceid, 'dumdum');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 5);

		// create session with a device with same name
		$resp = $this->pageController->createSession('stressReaffect');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);
		$stressReafToken = $data['token'];
		$this->testSessionToken3 = $stressReafToken;
		$resp = $this->logController->addPoint($stressReafToken, 'renamedTestDev', 25.6, 2.5, 100, 560, 100, 35, 4, 'testsReaf', 2, 180);

		$resp = $this->pageController->reaffectDevice($token2, $deviceid, $stressReafToken);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		$resp = $this->pageController->deleteSession($stressReafToken);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// get device name to check reaffect
		$sessions = [[$token2, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$respNames = $data['names'];

		$this->assertEquals($respNames[$token2][$deviceid], 'renamedTestDev');

		// SET DEVICE COLOR
		$resp = $this->pageController->setDeviceColor($token2, $deviceid, '#96ff00');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// STRESS SET DEVICE COLOR
		$resp = $this->pageController->setDeviceColor('dumdum', $deviceid, '#96ff00');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->setDeviceColor($token2, 666, '#96ff00');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		// get device color
		$sessions = [[$token2, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$respNames = $data['names'];
		$respColors = $data['colors'];

		$this->assertEquals($respColors[$token2][$deviceid], '#96ff00');

		// TRACK PUBLIC SESSION
		// get second session's public token
		$resp = $this->pageController->getSessions();

		$data = $resp->getData();
		$sharetoken2 = null;
		foreach ($data['sessions'] as $s) {
			$name = $s[0];
			if ($name == 'otherSession') {
				$sharetoken2 = $s[2];
			}
		}

		$this->assertEquals(($sharetoken2 !== null), true);

		// PUBLIC VIEW TRACK
		$sessions = [[$sharetoken2, null, null]];
		$resp = $this->pageController->publicViewTrack($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$respNames = $data['names'];
		$respColors = $data['colors'];
		$pointList = $respSession[$sharetoken2][$deviceid];

		$this->assertEquals(4, count($pointList));

		// API
		$resp = $this->pageController->APIgetLastPositionsPublic($sharetoken2);
		$data = $resp->getData();
		$this->assertGreaterThan(0, count($data[$sharetoken2]));
		$this->assertEquals($timestamp, $data[$sharetoken2]['renamedTestDev']['timestamp']);

		// SET SESSION PRIVATE
		$resp = $this->pageController->setSessionPublic($token2, 0);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// STRESS SET SESSION PRIVATE
		$resp = $this->pageController->setSessionPublic('dumdum', 0);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->setSessionPublic($token2, 33);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		// CHECK PUBLIC VIEW TRACK ON PRIVATE SESSION
		$sessions = [[$sharetoken2, null, null]];
		$resp = $this->pageController->publicViewTrack($sessions);
		$data = $resp->getData();
		$sessions = $data['sessions'];
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
		$this->assertArrayHasKey($sharetoken2, $sessions);
		$this->assertIsArray($sessions[$sharetoken2]);
		$this->assertEquals(0, count($sessions[$sharetoken2]));

		// API
		$resp = $this->pageController->APIgetLastPositionsPublic($sharetoken2);
		$this->assertEquals(Http::STATUS_NOT_FOUND, $resp->getStatus());

		// ADD PUBLIC SHARE
		$resp = $this->pageController->addPublicShare($token2 . 'a');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		$resp = $this->pageController->addPublicShare($token2);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);
		$publictoken1 = $data['sharetoken'];
		$this->assertEquals(strlen($publictoken1) > 0, true);

		// SET device restriction for this public share
		$resp = $this->pageController->setPublicShareDevice($token2, $publictoken1, 'plop');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$resp = $this->pageController->setPublicShareDevice($token2 . 'a', $publictoken1, 'plop2');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->setPublicShareDevice($token2, $publictoken1, '');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// set public share last pos only
		$resp = $this->pageController->setPublicShareLastOnly($token2, $publictoken1, 1);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$resp = $this->pageController->setPublicShareLastOnly($token2, $publictoken1, 0);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$resp = $this->pageController->setPublicShareLastOnly($token2, $publictoken1 . 'a', 1);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		$resp = $this->pageController->setPublicShareLastOnly($token2 . 'a', $publictoken1, 1);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		// set public share geofencify
		$resp = $this->pageController->setPublicShareGeofencify($token2, $publictoken1, 0);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$resp = $this->pageController->setPublicShareGeofencify($token2, $publictoken1, 1);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$resp = $this->pageController->setPublicShareGeofencify($token2, $publictoken1 . 'a', 1);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		$resp = $this->pageController->setPublicShareGeofencify($token2 . 'a', $publictoken1, 1);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		// we want to geofencify
		$resp = $this->logController->addPoint($token2, 'todelDev', 45.6, 4.5, 100, 560, 100, 35, 4, 'tests', 2, 180);
		$data = $resp->getData();
		$geodeviceid = $data['deviceid'];
		$resp = $this->logController->addPoint($token2, 'todelDev', 44.6, 4.8, 100, 562, 100, 35, 4, 'tests', 2, 180);
		$resp = $this->pageController->addGeofence($token2, $geodeviceid, 'testfence1', 44.0, 46.0, 3.0, 5.0, '', '', 0, 0, 0, '', 1);

		$sessions = [[$publictoken1, null, null]];
		$resp = $this->pageController->publicViewTrack($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$pointList = $respSession[$publictoken1][$geodeviceid];
		$this->assertEquals(2, count($pointList));
		// coordinates are simplified to geofence center !
		$this->assertEquals(45.0, $pointList[0][1]);
		$this->assertEquals(4.0, $pointList[0][2]);

		// we want last position only
		$resp = $this->pageController->setPublicShareLastOnly($token2, $publictoken1, 1);
		$sessions = [[$publictoken1, [$geodeviceid => 400], [$geodeviceid => 100]]];
		$resp = $this->pageController->publicViewTrack($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$pointList = $respSession[$publictoken1][$geodeviceid];
		$this->assertEquals(1, count($pointList));
		$resp = $this->pageController->setPublicShareLastOnly($token2, $publictoken1, 0);

		// watch this public share
		$resp = $this->pageController->publicSessionWatch($publictoken1);

		// remove geofencify
		$resp = $this->pageController->setPublicShareGeofencify($token2, $publictoken1, 0);

		$resp = $this->pageController->addPublicShare($token2);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);
		$publictoken2 = $data['sharetoken'];
		$this->assertEquals(strlen($publictoken2) > 0, true);

		$resp = $this->utilsController->saveOptionValue([
			'autoexportpath' => '/plop',
			'hourmin' => '',
			'minutemin' => '',
			'secondmin' => '',
			'hourmax' => '',
			'minutemax' => '',
			'secondmax' => '',
			'lastdays' => '3',
			'lasthours' => '4',
			'lastmins' => '3',
			'accuracymin' => '',
			'accuracymax' => '',
			'elevationmin' => '',
			'elevationmax' => '',
			'batterymin' => '',
			'batterymax' => '',
			'satellitesmin' => '',
			'satellitesmax' => '',
			'datemin' => 8000,
			'datemax' => 1516748400,
			'applyfilters' => 'true',
			'activeSessions' => '{"9500c72c6825c160bab732df219dec6a":{"1":{"zoom":false,"line":true,"point":true},"2":{"zoom":false,"line":true,"point":true},"582":{"zoom":false,"line":true,"point":false}}}'
		]);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// to improve coverage, add share when there are filters
		$resp = $this->pageController->addPublicShare($token2);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);
		$publictoken3 = $data['sharetoken'];
		$this->assertEquals(strlen($publictoken3) > 0, true);

		$resp = $this->utilsController->deleteOptionsValues();
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// DELETE PUBLIC SHARE
		$resp = $this->pageController->deletePublicShare($token2, $publictoken2);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$resp = $this->pageController->deletePublicShare($token2 . 'a', $publictoken2);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		// CHECK PUBLIC SHARE
		$resp = $this->pageController->getSessions();

		$data = $resp->getData();
		$checkpublictoken = null;
		foreach ($data['sessions'] as $s) {
			$name = $s[0];
			if ($name === 'otherSession') {
				if (count($s[7]) > 0) {
					$checkpublictoken = $s[7][0]['token'];
				}
			}
		}
		$this->assertEquals($checkpublictoken === $publictoken1, true);

		// for coverage of publicViewTrack
		$resp = $this->pageController->addNameReservation($token2, 'plop');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// PUBLIC VIEW TRACK FOR PUBLIC SHARE
		$sessions = [[$publictoken1, [$deviceid => 10], null]];
		$resp = $this->pageController->publicViewTrack($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$respNames = $data['names'];
		$respColors = $data['colors'];
		$pointList = $respSession[$publictoken1][$deviceid];
		$this->assertEquals(4, count($pointList));

		$resp = $this->pageController->setPublicShareDevice($token2, $publictoken1, 'renamedTestDev');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$sessions = [[$publictoken1, [$deviceid => 10], null]];
		$resp = $this->pageController->publicViewTrack($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$respNames = $data['names'];
		$respColors = $data['colors'];
		$pointList = $respSession[$publictoken1][$deviceid];
		$this->assertEquals(4, count($pointList));

		$resp = $this->pageController->setPublicShareDevice($token2, $publictoken1, '');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// DELETE DEVICE
		// create a device
		$resp = $this->logController->addPoint($token, 'delDev', 25.6, 2.5, 100, 560, 100, 35, 4, 'tests', 2, 180);
		$data = $resp->getData();
		$deldeviceid = $data['deviceid'];
		$resp = $this->logController->addPoint($token, 'delDev', 25.7, 2.6, 120, 570, 100, 30, 11, 'tests', 2, 180);

		// get sessions to check device is there
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$respNames = $data['names'];
		$respColors = $data['colors'];

		$cond = array_key_exists($token, $data['names']) && array_key_exists($deldeviceid, $data['names'][$token]);
		$this->assertEquals($cond, true);
		$this->assertEquals($data['names'][$token][$deldeviceid], 'delDev');

		// actually delete
		$resp = $this->pageController->deleteDevice($token, $deldeviceid);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// stress delete
		$resp = $this->pageController->deleteDevice('dumdum', $deldeviceid);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);
		$resp = $this->pageController->deleteDevice($token, 666);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		// check if the device is gone
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$respNames = $data['names'];
		$respColors = $data['colors'];

		$cond = (!array_key_exists($token, $data['names'])) || (!array_key_exists($deldeviceid, $data['names'][$token]));
		$this->assertEquals(true, $cond);

		// NAME RESERVATION
		$resp = $this->pageController->addNameReservation($token, 'resName');
		$data = $resp->getData();
		$done = $data['done'];
		$nameToken = $data['nametoken'];
		$this->assertEquals($done, 1);

		// reserved name should not be given
		$sessions = [[$token, null, null]];
		$resp = $this->pageController->publicWebLogTrack($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$respNames = $data['names'];
		$this->assertEquals(1, count($respSession));
		$this->assertEquals(true, array_key_exists($token, $respNames));
		$this->assertEquals(false, in_array('resName', $respNames[$token]));

		// coverage on publicWebLogTrack
		$resp = $this->logController->addPoint(
			$token, 'todelll', 45.5, 3.4, null, 500, null, null, null, null, 2, 180
		);
		$data = $resp->getData();
		$deviceidtodelll = $data['deviceid'];
		$sessions = [[$token, [$deviceidtodelll => 200], [$deviceidtodelll => 100]]];
		$resp = $this->pageController->publicWebLogTrack($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$respNames = $data['names'];
		$this->assertEquals(1, count($respSession[$token][$deviceidtodelll]));

		// add point with reservation token
		$resp = $this->logController->addPoint(
			$token, $nameToken, 45.5, 3.4, null, 10000000001, null, null, null, null, 2, 180
		);
		$data = $resp->getData();
		$this->assertEquals(1, $data['done']);

		// STRESS NAME RESERVATION
		$resp = $this->pageController->addNameReservation($token, '');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 4);

		$resp = $this->pageController->addNameReservation('dumdum', 'lala');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		$resp = $this->pageController->addNameReservation($token, 'resName');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		// CHECK NAME RESERVATION
		$resp = $this->pageController->getSessions();

		$data = $resp->getData();
		$reservedList = null;
		foreach ($data['sessions'] as $s) {
			$name = $s[0];
			if ($name == 'renamedTestSession') {
				$reservedList = $s[6];
			}
		}

		$cond = ($reservedList !== null and count($reservedList) > 0 and $reservedList[0]['name'] === 'resName');
		$this->assertEquals($cond, true);

		// REMOVE NAME RESERVATION
		$resp = $this->pageController->deleteNameReservation($token, 'resName');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// STRESS REMOVE NAME RESERVATION
		$resp = $this->pageController->deleteNameReservation($token, '');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 5);

		$resp = $this->pageController->deleteNameReservation('dumdum', 'resName');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 4);

		$resp = $this->pageController->deleteNameReservation($token, 'idontexist');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->deleteNameReservation($token, 'resName');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 3);

		// CHECK REMOVE NAME RESERVATION
		$resp = $this->pageController->getSessions();

		$data = $resp->getData();
		$reservedList = null;
		foreach ($data['sessions'] as $s) {
			$name = $s[0];
			if ($name == 'renamedTestSession') {
				$reservedList = $s[6];
			}
		}

		$cond = ($reservedList !== null and count($reservedList) === 0);
		$this->assertEquals($cond, true);

		// CREATE SESSION for user2 and share it with user1
		$resp = $this->pageController2->createSession('super');
		$data = $resp->getData();
		$tokenu2 = $data['token'];
		$this->testSessionToken5 = $tokenu2;
		$done = $data['done'];
		$this->assertEquals($done, 1);
		for ($i = 5; $i > 0; $i--) {
			$this->logController2->logPost($tokenu2, 'devmanex', 4.46, 3.28, 100, $timestamp - (604800 * $i), 60, 10, 200, '');
		}

		$resp = $this->pageController2->addUserShare($tokenu2, 'test');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$resp = $this->pageController->getSessions();
		$data = $resp->getData();
		$this->assertEquals(count($data['sessions']), 3);

		// find share token of shared session
		$sname = '';
		$stoken = '';
		foreach ($data['sessions'] as $ses) {
			if ($ses[0] === 'super') {
				$sname = $ses[0];
				$stoken = $ses[1];
			}
		}
		$this->assertEquals($stoken === '', false);

		// test export with session shared
		$resp = $this->pageController->export('super', $stoken, '/super.gpx');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals(true, $done);
		$this->assertEquals(true, $userFolder->nodeExists('/super.gpx'));
		$userFolder->get('/super.gpx')->delete();

		// TRACK AND FIND SHARED SESSION
		$sessions = [[$stoken, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);

		// DELETE SHARED SESSION

		$resp = $this->pageController2->deleteSession($tokenu2);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$resp = $this->pageController->getSessions();
		$data = $resp->getData();
		$this->assertEquals(count($data['sessions']), 2);

		// OPTIONS
		$resp = $this->utilsController->saveOptionValue([
			'autoexportpath' => '/plop',
			'hourmin' => '',
			'minutemin' => '',
			'secondmin' => '',
			'hourmax' => '',
			'minutemax' => '',
			'secondmax' => '',
			'lastdays' => '3',
			'lasthours' => '',
			'lastmins' => '',
			'accuracymin' => '',
			'accuracymax' => '',
			'elevationmin' => '',
			'elevationmax' => '',
			'batterymin' => '',
			'batterymax' => '',
			'satellitesmin' => '',
			'satellitesmax' => '',
			'datemin' => 1515798000,
			'datemax' => 1516748400,
			'applyfilters' => 'true',
			'activeSessions' => '{"9500c72c6825c160bab732df219dec6a":{"1":{"zoom":false,"line":true,"point":true},"2":{"zoom":false,"line":true,"point":true},"582":{"zoom":false,"line":true,"point":false}}}',
		]);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);

		$resp = $this->utilsController->saveOptionValue([
			'autoexportpath' => '/plop',
			'hourmin' => '',
			'minutemin' => '',
			'secondmin' => '',
			'hourmax' => '',
			'minutemax' => '',
			'secondmax' => '',
			'lastdays' => '',
			'lasthours' => '',
			'lastmins' => '',
			'accuracymin' => '',
			'accuracymax' => '',
			'elevationmin' => '',
			'elevationmax' => '',
			'batterymin' => '',
			'batterymax' => '',
			'satellitesmin' => '',
			'satellitesmax' => '',
			'datemin' => '',
			'datemax' => 1516748400,
			'applyfilters' => 'true',
			'activeSessions' => '{"9500c72c6825c160bab732df219dec6a":{"1":{"zoom":false,"line":true,"point":true},"2":{"zoom":false,"line":true,"point":true},"582":{"zoom":false,"line":true,"point":false}}}'
		]);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		$sessions = [[$token, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(count($respSession), 1);

		$resp = $this->utilsController->deleteOptionsValues();
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// PUBLIC VIEW PAGE
		$resp = $this->pageController->getSessions();
		$data = $resp->getData();
		$publicviewtoken = $data['sessions'][0][2];

		$resp = $this->pageController->publicSessionWatch('');
		$this->assertEquals(Http::STATUS_FORBIDDEN, $resp->getStatus());
		$resp = $this->pageController->publicSessionWatch('blabla');
		$this->assertEquals(Http::STATUS_FORBIDDEN, $resp->getStatus());

		$resp = $this->pageController->publicSessionWatch($publicviewtoken);

		// COVERAGE OF addNameReservation
		$resp = $this->logController->addPoint(
			$token, 'futurRes', 45.5, 3.4, null, 10000000001, null, null, null, null, 2, 180
		);
		$resp = $this->logController->addPoint(
			$token, 'futurRes', 45.5, 3.4, null, 10000000001, null, null, null, 'browser', 2, 180
		);
		$resp = $this->pageController->addNameReservation($token, 'futurRes');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// SQL injection with deleteSession
		$resp = $this->pageController->deleteSession('aaa ; DELETE FROM oc_phonetrack_sessions WHERE 1');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		// check sessions are still there
		$resp = $this->pageController->getSessions();
		$data = $resp->getData();
		$this->assertEquals(count($data['sessions']) > 0, true);

		// DELETE SESSION
		$resp = $this->pageController->deleteSession($token);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 1);

		// STRESS DELETE SESSION
		$resp = $this->pageController->deleteSession('dumdum');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->deleteSession(null);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		$resp = $this->pageController->deleteSession('');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals($done, 2);

		// JUST to increase coverage
		$resp = $this->utilsController->addTileServer(
			1, 'serv', 'https://tile.server/x/y/z', 'tile',
		);
		$data = $resp->getData();
		$tsId = $data->jsonSerialize()['id'];
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());

		// INDEX
		$resp = $this->pageController->index();

		$resp = $this->utilsController->deleteTileServer($tsId);
		$data = $resp->getData();
		$this->assertEquals($data, 1);

		// PUBLIC WEB LOG with non existent session
		$resp = $this->pageController->publicWebLog('', '');
		$this->assertEquals(Http::STATUS_FORBIDDEN, $resp->getStatus());

		$resp = $this->utilsController->saveOptionValue([
			'applyfilters' => 'false',
		]);

		// IMPORT
		$txt = '<?xml version="1.0" encoding="UTF-8" standalone="no" ?>
<gpx xmlns="http://www.topografix.com/GPX/1/1" xmlns:gpxx="http://www.garmin.com/xmlschemas/GpxExtensions/v3" xmlns:wptx1="http://www.garmin.com/xmlschemas/WaypointExtension/v1" xmlns:gpxtpx="http://www.garmin.com/xmlschemas/TrackPointExtension/v1" creator="PhoneTrack Nextcloud app 0.3.8" version="1.1" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:schemaLocation="http://www.topografix.com/GPX/1/1 http://www.topografix.com/GPX/1/1/gpx.xsd http://www.garmin.com/xmlschemas/GpxExtensions/v3 http://www8.garmin.com/xmlschemas/GpxExtensionsv3.xsd http://www.garmin.com/xmlschemas/WaypointExtension/v1 http://www8.garmin.com/xmlschemas/WaypointExtensionv1.xsd http://www.garmin.com/xmlschemas/TrackPointExtension/v1 http://www.garmin.com/xmlschemas/TrackPointExtensionv1.xsd">
<metadata>
 <time>2018-11-13T19:37:45Z</time>
 <name>plop</name>
 <desc>4 devices</desc>
</metadata>
<trk>
 <name>fff</name>
 <trkseg>
  <trkpt lat="47.544715" lon="-2.944336">
   <time>2018-09-13T10:29:41Z</time>
   <extensions>
	 <useragent>Manually added</useragent>
   </extensions>
  </trkpt>
  <trkpt lat="50.063003" lon="11.99707">
   <time>2018-09-13T10:29:45Z</time>
   <extensions>
	 <useragent>Manually added</useragent>
   </extensions>
  </trkpt>
 </trkseg>
</trk>
<trk>
 <name>poulpe</name>
 <trkseg>
  <trkpt lat="-1.406109" lon="-29.53125">
   <time>2018-11-12T15:43:57Z</time>
   <extensions>
	 <useragent>Ajouté manuellement</useragent>
   </extensions>
  </trkpt>
  <trkpt lat="-9.795678" lon="7.734375">
   <time>2018-11-12T15:43:59Z</time>
   <extensions>
	 <useragent>Ajouté manuellement</useragent>
   </extensions>
  </trkpt>
 </trkseg>
</trk>
<trk>
 <name>aaaa</name>
 <trkseg>
  <trkpt lat="-40.497955" lon="32.695313">
   <time>2018-11-08T23:17:01Z</time>
   <extensions>
	 <useragent>Ajouté manuellement</useragent>
   </extensions>
  </trkpt>
  <trkpt lat="-52.312872" lon="33.398438">
   <time>2018-11-08T23:18:41Z</time>
   <extensions>
	 <useragent>Ajouté manuellement</useragent>
   </extensions>
  </trkpt>
 </trkseg>
</trk>
</gpx>';
		$userFolder->newFile('session.gpx')->putContent($txt);
		$resp = $this->pageController->importSession('/session.gpx');
		$data = $resp->getData();
		$done = $data['done'];
		$tokenImp = $data['token'];
		$this->assertEquals(1, $done);

		$resp = $this->pageController->importSession('/dumdum.gpx');
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals(4, $done);

		$resp = $this->pageController->deleteSession($tokenImp);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals(1, $done);

		$txt = '<?xml version="1.0" encoding="UTF-8" standalone="no" ?>
<gpx xmlns="http://www.topografix.com/GPX/1/1" xmlns:gpxx="http://www.garmin.com/xmlschemas/GpxExtensions/v3" xmlns:wptx1="http://www.garmin.com/xmlschemas/WaypointExtension/v1" xmlns:gpxtpx="http://www.garmin.com/xmlschemas/TrackPointExtension/v1" creator="PhoneTrack Nextcloud app 0.3.8" version="1.1" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:schemaLocation="http://www.topografix.com/GPX/1/1 http://www.topografix.com/GPX/1/1/gpx.xsd http://www.garmin.com/xmlschemas/GpxExtensions/v3 http://www8.garmin.com/xmlschemas/GpxExtensionsv3.xsd http://www.garmin.com/xmlschemas/WaypointExtension/v1 http://www8.garmin.com/xmlschemas/WaypointExtensionv1.xsd http://www.garmin.com/xmlschemas/TrackPointExtension/v1 http://www.garmin.com/xmlschemas/TrackPointExtensionv1.xsd">
<metadata>
 <time>2018-11-13T19:37:45Z</time>
 <name>plop</name>
 <desc>4 devices</desc>
</metadata>
</gpx>';
		$userFolder->newFile('session2.gpx')->putContent($txt);
		$resp = $this->pageController->importSession('/session2.gpx');
		$data = $resp->getData();
		$done = $data['done'];
		$tokenImp = $data['token'];
		$this->assertEquals(6, $done);

		$txt = '<?xml version="1.0"';
		$userFolder->newFile('session3.gpx')->putContent($txt);
		$resp = $this->pageController->importSession('/session3.gpx');
		$data = $resp->getData();
		$done = $data['done'];
		$tokenImp = $data['token'];
		$this->assertEquals(5, $done);

		$txt = '<?xml version="1.0" encoding="UTF-8" standalone="no" ?>
<gpx xmlns="http://www.topografix.com/GPX/1/1" xmlns:gpxx="http://www.garmin.com/xmlschemas/GpxExtensions/v3" xmlns:wptx1="http://www.garmin.com/xmlschemas/WaypointExtension/v1" xmlns:gpxtpx="http://www.garmin.com/xmlschemas/TrackPointExtension/v1" creator="PhoneTrack Nextcloud app 0.3.8" version="1.1" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:schemaLocation="http://www.topografix.com/GPX/1/1 http://www.topografix.com/GPX/1/1/gpx.xsd http://www.garmin.com/xmlschemas/GpxExtensions/v3 http://www8.garmin.com/xmlschemas/GpxExtensionsv3.xsd http://www.garmin.com/xmlschemas/WaypointExtension/v1 http://www8.garmin.com/xmlschemas/WaypointExtensionv1.xsd http://www.garmin.com/xmlschemas/TrackPointExtension/v1 http://www.garmin.com/xmlschemas/TrackPointExtensionv1.xsd">
<metadata>
 <time>2018-11-13T19:37:45Z</time>
 <name>plop</name>
 <desc>4 devices</desc>
</metadata>
<trk>
 <name></name>
 <trkseg>
  <trkpt lat="-40.497955" lon="32.695313">
   <time>2018-11-08T23:17:01Z</time>
   <extensions>
	 <useragent>Ajouté manuellement</useragent>
   </extensions>
  </trkpt>
  <trkpt lat="-52.312872" lon="33.398438">
   <time>2018-11-08T23:18:41Z</time>
   <extensions>
	 <useragent>Ajouté manuellement</useragent>
   </extensions>
  </trkpt>
 </trkseg>
</trk>
</gpx>';
		$userFolder->newFile('session4.gpx')->putContent($txt);
		$resp = $this->pageController->importSession('/session4.gpx');
		$data = $resp->getData();
		$done = $data['done'];
		$tokenImp = $data['token'];
		$this->assertEquals(1, $done);
		$resp = $this->pageController->deleteSession($tokenImp);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals(1, $done);

		$txt = '<?xml version="1.0" encoding="UTF-8" standalone="no" ?>
<gpx xmlns="http://www.topografix.com/GPX/1/1" xmlns:gpxx="http://www.garmin.com/xmlschemas/GpxExtensions/v3" xmlns:wptx1="http://www.garmin.com/xmlschemas/WaypointExtension/v1" xmlns:gpxtpx="http://www.garmin.com/xmlschemas/TrackPointExtension/v1" creator="PhoneTrack Nextcloud app 0.3.8" version="1.1" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:schemaLocation="http://www.topografix.com/GPX/1/1 http://www.topografix.com/GPX/1/1/gpx.xsd http://www.garmin.com/xmlschemas/GpxExtensions/v3 http://www8.garmin.com/xmlschemas/GpxExtensionsv3.xsd http://www.garmin.com/xmlschemas/WaypointExtension/v1 http://www8.garmin.com/xmlschemas/WaypointExtensionv1.xsd http://www.garmin.com/xmlschemas/TrackPointExtension/v1 http://www.garmin.com/xmlschemas/TrackPointExtensionv1.xsd">
<metadata>
 <time>2018-11-13T19:37:45Z</time>
 <name>plop</name>
 <desc>4 devices</desc>
</metadata>
<trk>
 <trkseg>
  <trkpt lat="-40.497955" lon="32.695313">
   <extensions>
	 <useragent>Ajouté manuellement</useragent>
   </extensions>
  </trkpt>
  <trkpt lat="-52.312872" lon="33.398438">
  <ele>1000</ele>
  <speed>33</speed>
  <course>2.2</course>
  <sat>10</sat>
   <extensions>
	 <useragent>PUA</useragent>
	 <accuracy>5</accuracy>
	 <batterylevel>99</batterylevel>
   </extensions>
  </trkpt>
 </trkseg>
</trk>
</gpx>';
		$userFolder->newFile('session5.gpx')->putContent($txt);
		$resp = $this->pageController->importSession('/session5.gpx');
		$data = $resp->getData();
		$done = $data['done'];
		$tokenImp = $data['token'];
		$this->assertEquals(1, $done);
		// test imported data
		$sessions = [[$tokenImp, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(1, count($respSession));
		foreach ($respSession[$tokenImp] as $k => $v) {
			$deviceid = $k;
		}
		$this->assertEquals(2, count($respSession[$tokenImp][$deviceid]));
		$this->assertEquals(-40.497955, floatval($respSession[$tokenImp][$deviceid][0][1]));
		$this->assertEquals(32.695313, floatval($respSession[$tokenImp][$deviceid][0][2]));
		$this->assertEquals(1, intval($respSession[$tokenImp][$deviceid][0][3]));
		$this->assertEquals(2, intval($respSession[$tokenImp][$deviceid][1][3]));
		$this->assertEquals(null, $respSession[$tokenImp][$deviceid][0][6]);
		$this->assertEquals(5, intval($respSession[$tokenImp][$deviceid][1][4]));
		$this->assertEquals(10, intval($respSession[$tokenImp][$deviceid][1][5]));
		$this->assertEquals(1000, intval($respSession[$tokenImp][$deviceid][1][6]));
		$this->assertEquals(99, intval($respSession[$tokenImp][$deviceid][1][7]));
		$this->assertEquals('PUA', $respSession[$tokenImp][$deviceid][1][8]);
		$this->assertEquals(33, intval($respSession[$tokenImp][$deviceid][1][9]));
		$this->assertEquals(2.2, floatval($respSession[$tokenImp][$deviceid][1][10]));

		$resp = $this->pageController->deleteSession($tokenImp);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals(1, $done);

		// google timeline KML import
		$txt = "<?xml version='1.0' encoding='UTF-8'?>
<kml xmlns='http://www.opengis.net/kml/2.2' xmlns:gx='http://www.google.com/kml/ext/2.2'>
	<Document>
		<Placemark>
			<open>1</open>
			<gx:Track>
				<altitudeMode>clampToGround</altitudeMode>
				<when>2018-11-18T18:30:26Z</when>
				<gx:coord>2.9686009 49.3479701 161</gx:coord>
				<when>2018-11-18T18:28:26Z</when>
				<gx:coord>7.686009 41.3377692701 161</gx:coord>
				<when>2015-04-21T11:50:45Z</when>
				<gx:coord>3.1501378 41.3440766 0</gx:coord>
				<when>2015-04-21T11:49:45Z</when>
				<gx:coord>2.1401223 42.4540966 0</gx:coord>
				<when>2015-04-21T11:48:45Z</when>
				<gx:coord>1.15011444499999 47.353084199999996 0</gx:coord>
			</gx:Track>
			<gx:Track id='lala'>
				<altitudeMode>clampToGround</altitudeMode>
				<when>2018-11-18T18:30:26Z</when>
				<gx:coord>2.9686009 49.3479701 161</gx:coord>
				<when>2018-11-18T18:28:26Z</when>
				<gx:coord>7.686009 41.3377692701 161</gx:coord>
				<when>2015-04-21T11:50:45Z</when>
				<gx:coord>3.1501378 41.3440766 0</gx:coord>
				<when>2015-04-21T11:49:45Z</when>
				<gx:coord>2.1401223 42.4540966 0</gx:coord>
				<when>2015-04-21T11:48:45Z</when>
				<gx:coord>1.15011444499999 47.353084199999996 0</gx:coord>
			</gx:Track>
		</Placemark>
	</Document>
</kml>";
		$userFolder->newFile('sessionTL.kml')->putContent($txt);
		$resp = $this->pageController->importSession('/sessionTL.kml');
		$data = $resp->getData();
		$done = $data['done'];
		$tokenImp = $data['token'];
		$this->assertEquals(1, $done);
		// test imported data
		$sessions = [[$tokenImp, null, null]];
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$respSession = $data['sessions'];
		$this->assertEquals(1, count($respSession));
		$this->assertEquals(2, count($respSession[$tokenImp]));

		$resp = $this->pageController->deleteSession($tokenImp);
		$data = $resp->getData();
		$done = $data['done'];
		$this->assertEquals(1, $done);

		$txt = "<?xml version='1.0'";
		$userFolder->newFile('sessionTLwrong.kml')->putContent($txt);
		$resp = $this->pageController->importSession('/sessionTLwrong.kml');
		$data = $resp->getData();
		$done = $data['done'];
		$tokenImp = $data['token'];
		$this->assertEquals(5, $done);

		$txt = "<?xml version='1.0' encoding='UTF-8'?>
<kml xmlns='http://www.opengis.net/kml/2.2' xmlns:gx='http://www.google.com/kml/ext/2.2'>
	<Document>
		<Placemark>
			<open>1</open>
		</Placemark>
	</Document>
</kml>";
		$userFolder->newFile('sessionTLempty.kml')->putContent($txt);
		$resp = $this->pageController->importSession('/sessionTLempty.kml');
		$data = $resp->getData();
		$done = $data['done'];
		$tokenImp = $data['token'];
		$this->assertEquals(6, $done);
	}

	public function testExportWithNewUiFilters() {
		$config = Server::get(IConfig::class);
		$userFolder = Server::get(IRootFolder::class)->getUserFolder('test');

		$resp = $this->pageController->createSession('sessionExportNewUiFilters');
		$data = $resp->getData();
		$token = $data['token'];

		$timestamp = time();
		$recentTs = $timestamp - 3600;
		$oldTs = $timestamp - (86400 * 10);
		$resp = $this->logController->logPost($token, 'devmanexnewui', 4.46, 3.28, 100, $recentTs, 60, 10, 4, '');
		$this->assertEquals(1, $resp->getData()['done']);
		$resp = $this->logController->logPost($token, 'devmanexnewui', 4.5, 3.3, 110, $oldTs, 61, 11, 3, '');
		$this->assertEquals(1, $resp->getData()['done']);

		// enable the new UI filters, only the recent point is in the time range
		$config->setUserValue('test', Application::APP_ID, 'applyfilters', 'true');
		$config->setUserValue('test', Application::APP_ID, 'timestampmin', (string)($timestamp - (86400 * 5)));
		try {
			// export with the new UI filters: only the recent point is exported
			$resp = $this->pageController->export('sessionExportNewUiFilters', $token, '/sessionExportNewUiFilters.gpx', '', null, true);
			$this->assertEquals(true, $resp->getData()['done']);
			$content = $userFolder->get('/sessionExportNewUiFilters.gpx')->getContent();
			$this->assertEquals(1, substr_count($content, '<trkpt'));
			$this->assertStringContainsString('<ele>100.00</ele>', $content);
			$this->assertStringNotContainsString('<ele>110.00</ele>', $content);

			// without the flag, the legacy filter storage is used
			// no legacy filter value is set, so all points are exported
			$resp = $this->pageController->export('sessionExportNewUiFilters', $token, '/sessionExportNewUiFilters.gpx');
			$this->assertEquals(true, $resp->getData()['done']);
			$content = $userFolder->get('/sessionExportNewUiFilters.gpx')->getContent();
			$this->assertEquals(2, substr_count($content, '<trkpt'));

			// filters disabled: the flag must not apply any filter
			$config->setUserValue('test', Application::APP_ID, 'applyfilters', 'false');
			$resp = $this->pageController->export('sessionExportNewUiFilters', $token, '/sessionExportNewUiFilters.gpx', '', null, true);
			$this->assertEquals(true, $resp->getData()['done']);
			$content = $userFolder->get('/sessionExportNewUiFilters.gpx')->getContent();
			$this->assertEquals(2, substr_count($content, '<trkpt'));
		} finally {
			foreach (['applyfilters', 'timestampmin'] as $key) {
				$config->deleteUserValue('test', Application::APP_ID, $key);
			}
			$this->pageController->deleteSession($token);
		}
	}

	public function testOwntracksFriendsRequirePublicSessionAndSessionToken(): void {
		$resp = $this->pageController->createSession('owntracksFriends');
		$data = $resp->getData();
		$token = $data['token'];
		$this->testSessionToken = $token;

		$timestamp = (new \DateTime())->getTimestamp();
		$resp = $this->logController->addPoint($token, 'devA', 1.0, 2.0, null, $timestamp - 10, null, null, null, 'test', null, null);
		$this->assertEquals(1, $resp->getData()['done']);
		$resp = $this->logController->addPoint($token, 'devB', 3.0, 4.0, null, $timestamp - 10, null, null, null, 'test', null, null);
		$this->assertEquals(1, $resp->getData()['done']);

		// new sessions are not public: no friends data
		$resp = $this->logController->logPost($token, 'devC', 5.0, 6.0, null, $timestamp, null, null, null, 'Owntracks');
		$this->assertEquals(1, $resp->getData()['done']);
		$this->assertEquals([], $resp->getData()['friends']);

		// a public session gives friends to a device logging with the session token
		$resp = $this->pageController->setSessionPublic($token, 1);
		$this->assertEquals(1, $resp->getData()['done']);
		$resp = $this->logController->logPost($token, 'devC', 5.0, 6.0, null, $timestamp, null, null, null, 'Owntracks');
		$this->assertNotEmpty($resp->getData()['friends']);

		// a share token does not give friends, even on a public session
		$resp = $this->pageController->addUserShare($token, 'test2');
		$this->assertEquals(1, $resp->getData()['done']);
		$shareToken = Server::get(ShareMapper::class)->findBySessionTokenAndUser('test2', $token)->getSharetoken();
		$resp = $this->logController->logPost($shareToken, 'devC', 5.0, 6.0, null, $timestamp, null, null, null, 'Owntracks');
		$this->assertEquals(1, $resp->getData()['done']);
		$this->assertEquals([], $resp->getData()['friends']);
	}

	public function testAddGeofenceRejectsInvalidWebhookUrl(): void {
		$resp = $this->pageController->addGeofence(
			'sometoken', 1, 'fence', 1, 2, 3, 4,
			'file:///etc/passwd', '', 0, 0, 0, '', 0
		);
		$this->assertEquals(5, $resp->getData()['done']);

		$resp = $this->pageController->addProxim(
			'sometoken', 1, 'sometoken2', 'dev', 10, 20,
			'javascript:alert(1)', '', 0, 0, 0, '', 0
		);
		$this->assertEquals(5, $resp->getData()['done']);
	}

	public function testAddGeofenceRejectsInvalidEmailList(): void {
		$resp = $this->pageController->addGeofence(
			'sometoken', 1, 'fence', 1, 2, 3, 4,
			'https://example.com/hook', '', 0, 0, 1, 'not-an-email', 0
		);
		$this->assertEquals(6, $resp->getData()['done']);
	}

	public function testCleanupUserDeletesTileServers(): void {
		$mapper = Server::get(TileServerMapper::class);
		$mapper->createTileServer('test', 0, 'cleanupTest', 'https://tiles.example.com/{z}/{x}/{y}.png', null);
		$this->assertNotEmpty($mapper->getTileServersOfUser('test'));

		$this->sessionService->cleanupUser('test');
		$this->assertEquals([], $mapper->getTileServersOfUser('test'));
	}

	public function testSaveOptionValueRejectsInvalidKeysAndValues(): void {
		// non-scalar value
		$resp = $this->utilsController->saveOptionValue(['junk' => ['array']]);
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $resp->getStatus());

		// too long value
		$resp = $this->utilsController->saveOptionValue(['junk' => str_repeat('a', 5000)]);
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $resp->getStatus());

		// too long key
		$resp = $this->utilsController->saveOptionValue([str_repeat('k', 100) => 'v']);
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $resp->getStatus());

		// valid values are stored
		$resp = $this->utilsController->saveOptionValue(['validkey' => 'value', 'boolkey' => true]);
		$this->assertEquals(Http::STATUS_OK, $resp->getStatus());
		$this->assertEquals('value', $this->utilsController->getOptionsValues()->getData()['values']['validkey']);
		$this->assertEquals('true', $this->utilsController->getOptionsValues()->getData()['values']['boolkey']);
		$this->utilsController->deleteOptionsValues();
	}

	public function testDeviceQuotaBlocksDeviceCreationFromLogging(): void {
		$this->appConfig->setValueInt(Application::APP_ID, 'maxDevicesPerSession', 2, lazy: true);
		try {
			$resp = $this->pageController->createSession('deviceQuota');
			$data = $resp->getData();
			$token = $data['token'];
			$this->testSessionToken = $token;

			$timestamp = (new \DateTime())->getTimestamp();
			$resp = $this->logController->addPoint($token, 'devA', 1.0, 2.0, null, $timestamp - 2, null, null, null, 'test', null, null);
			$this->assertEquals(1, $resp->getData()['done']);
			$resp = $this->logController->addPoint($token, 'devB', 1.0, 2.0, null, $timestamp - 1, null, null, null, 'test', null, null);
			$this->assertEquals(1, $resp->getData()['done']);
			// a third device is refused
			$resp = $this->logController->addPoint($token, 'devC', 1.0, 2.0, null, $timestamp, null, null, null, 'test', null, null);
			$this->assertEquals(3, $resp->getData()['done']);
			// existing devices still work
			$resp = $this->logController->addPoint($token, 'devA', 1.0, 2.0, null, $timestamp, null, null, null, 'test', null, null);
			$this->assertEquals(1, $resp->getData()['done']);
		} finally {
			$this->appConfig->deleteKey(Application::APP_ID, 'maxDevicesPerSession');
		}
	}

	public function testTrackDoesNotReturnSessionsOfOtherUsers(): void {
		$resp = $this->pageController->createSession('sessionOwnedByTest');
		$data = $resp->getData();
		$token = $data['token'];
		$this->testSessionToken = $token;

		$timestamp = (new \DateTime())->getTimestamp();
		$resp = $this->logController->addPoint(
			$token, 'dev1', 45.5, 3.4, 111, $timestamp, 100, 80, 12, 'test', 2, 180
		);
		$this->assertEquals(1, $resp->getData()['done']);

		// a user who is not the owner and not a sharee must not get anything,
		// even with the session token
		$sessions = [[$token, null, null]];
		$resp = $this->pageController2->track($sessions);
		$data = $resp->getData();
		$this->assertArrayNotHasKey($token, $data['sessions']);
		$this->assertArrayNotHasKey($token, $data['names']);

		// the owner still gets the points
		$resp = $this->pageController->track($sessions);
		$data = $resp->getData();
		$this->assertGreaterThan(0, count($data['sessions'][$token]));
	}

	public function testAPIGetSessionsDoesNotLeakOwnerCredentialsToSharee(): void {
		$resp = $this->pageController->createSession('sessionSharedApi');
		$data = $resp->getData();
		$token = $data['token'];
		$this->testSessionToken = $token;
		$publicViewToken = $data['publicviewtoken'];

		$timestamp = (new \DateTime())->getTimestamp();
		$resp = $this->logController->addPoint($token, 'sharedDev', 1.0, 2.0, null, $timestamp, null, null, null, 'test', null, null);
		$this->assertEquals(1, $resp->getData()['done']);
		$deviceId = (int)$resp->getData()['deviceid'];

		// a reserved name and an alert configuration belong to the owner
		$resp = $this->pageController->addNameReservation($token, 'sharedDev');
		$this->assertEquals(1, $resp->getData()['done']);
		$nameToken = $resp->getData()['nametoken'];
		$resp = $this->pageController->addGeofence($token, $deviceId, 'fence', 1, 2, 3, 4, '', '', 0, 0, 1, 'someone@example.com', 0);
		$this->assertEquals(1, $resp->getData()['done']);

		$resp = $this->pageController->addUserShare($token, 'test2');
		$this->assertEquals(1, $resp->getData()['done']);
		$shareToken = Server::get(ShareMapper::class)->findBySessionTokenAndUser('test2', $token)->getSharetoken();

		$findSession = static fn (array $sessions, string $token): array => array_values(array_filter($sessions, static fn (array $s) => $s[1] === $token));
		$findDevice = static fn (array $devices, int $deviceId): array => array_values(array_filter($devices, static fn (array $d) => (int)$d[0] === $deviceId));

		// the sharee gets the session without the owner's credentials and alert settings
		$shared = $findSession($this->pageController2->APIgetSessions()->getData(), $shareToken);
		$this->assertCount(1, $shared);
		$this->assertSame('', $shared[0][2]);
		$this->assertNotContains($publicViewToken, $shared[0]);
		$sharedDevice = $findDevice($shared[0][3], $deviceId);
		$this->assertCount(1, $sharedDevice);
		$this->assertNull($sharedDevice[0][4]);
		$this->assertSame([], $sharedDevice[0][5]);
		$this->assertSame([], $sharedDevice[0][6]);

		// the owner still gets everything
		$owned = $findSession($this->pageController->APIgetSessions()->getData(), $token);
		$this->assertCount(1, $owned);
		$this->assertSame($publicViewToken, $owned[0][2]);
		$ownedDevice = $findDevice($owned[0][3], $deviceId);
		$this->assertCount(1, $ownedDevice);
		$this->assertSame($nameToken, $ownedDevice[0][4]);
		$this->assertCount(1, $ownedDevice[0][5]);
	}

	public function testExportDoesNotExportSessionsOfOtherUsers(): void {
		$resp = $this->pageController->createSession('sessionExportForeign');
		$data = $resp->getData();
		$token = $data['token'];
		$this->testSessionToken = $token;

		$timestamp = (new \DateTime())->getTimestamp();
		$resp = $this->logController->addPoint(
			$token, 'dev1', 45.5, 3.4, 111, $timestamp, 100, 80, 12, 'test', 2, 180
		);
		$this->assertEquals(1, $resp->getData()['done']);

		// a user who is not the owner must not be able to export the session,
		// even with the session token
		$resp = $this->pageController2->export('foreignExport', $token, '/foreignExport.gpx');
		$data = $resp->getData();
		$this->assertEquals(false, $data['done']);
		$userFolder2 = Server::get(IRootFolder::class)->getUserFolder('test2');
		$this->assertFalse($userFolder2->nodeExists('/foreignExport.gpx'));

		// the owner still can
		$resp = $this->pageController->export('ownExport', $token, '/ownExport.gpx');
		$this->assertEquals(true, $resp->getData()['done']);
		$userFolder = Server::get(IRootFolder::class)->getUserFolder('test');
		$this->assertTrue($userFolder->nodeExists('/ownExport.gpx'));
		$userFolder->get('/ownExport.gpx')->delete();
	}

	public function testGpxExportEscapesDeviceNameAndUserAgent(): void {
		$resp = $this->pageController->createSession('sessionExportXml');
		$data = $resp->getData();
		$token = $data['token'];
		$this->testSessionToken = $token;

		$timestamp = (new \DateTime())->getTimestamp();
		// device name and user agent come from the public logging endpoints
		$resp = $this->logController->addPoint(
			$token, '<img src=x onerror=alert(1)>', 45.5, 3.4, 111, $timestamp, 100, 80, 12, '</useragent><b>injected</b>', 2, 180
		);
		$this->assertEquals(1, $resp->getData()['done']);

		$resp = $this->pageController->export('xmlExport', $token, '/xmlExport.gpx');
		$this->assertEquals(true, $resp->getData()['done']);
		$content = Server::get(IRootFolder::class)->getUserFolder('test')->get('/xmlExport.gpx')->getContent();
		$this->assertStringContainsString('<name>&lt;img src=x onerror=alert(1)&gt;</name>', $content);
		$this->assertStringContainsString('<useragent>&lt;/useragent&gt;&lt;b&gt;injected&lt;/b&gt;</useragent>', $content);
		$this->assertStringNotContainsString('<img', $content);
		$this->assertStringNotContainsString('<b>injected</b>', $content);

		Server::get(IRootFolder::class)->getUserFolder('test')->get('/xmlExport.gpx')->delete();
	}

}
