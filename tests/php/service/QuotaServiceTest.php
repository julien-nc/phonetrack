<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Service;

use OCA\PhoneTrack\Db\DeviceMapper;
use OCA\PhoneTrack\Db\PointMapper;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\Notification\IAction;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class QuotaServiceTest extends TestCase {

	private const USER = 'quotauser';
	private const DEVICE = 7;

	private QuotaService $quotaService;

	/** @var PointMapper&MockObject */
	private $pointMapper;

	/** @var DeviceMapper&MockObject */
	private $deviceMapper;

	/** @var IManager&MockObject */
	private $notificationManager;

	/** @var INotification&MockObject */
	private $notification;

	private int $quota = 10;

	/** what the user chose to do once the quota is reached */
	private string $userChoice = 'block';

	/** number of points the user already has */
	private int $userPointCount = 0;

	/** number of points the device already has */
	private int $devicePointCount = 0;

	protected function setUp(): void {
		/** @var PointMapper&MockObject $pointMapper */
		$pointMapper = $this->createMock(PointMapper::class);
		/** @var DeviceMapper&MockObject $deviceMapper */
		$deviceMapper = $this->createMock(DeviceMapper::class);
		/** @var IAppConfig&MockObject $appConfig */
		$appConfig = $this->createMock(IAppConfig::class);
		/** @var IConfig&MockObject $config */
		$config = $this->createMock(IConfig::class);
		/** @var IManager&MockObject $notificationManager */
		$notificationManager = $this->createMock(IManager::class);
		/** @var INotification&MockObject $notification */
		$notification = $this->createMock(INotification::class);
		/** @var IAction&MockObject $action */
		$action = $this->createMock(IAction::class);

		$appConfig->method('getValueInt')->willReturnCallback(function (string $app, string $key, int $default) {
			return $key === 'pointQuota' ? $this->quota : $default;
		});
		$config->method('getSystemValue')->with('dbtype')->willReturn('mysql');
		$config->method('getUserValue')->willReturnCallback(function () {
			return $this->userChoice;
		});
		$pointMapper->method('countPointsPerUser')->with(self::USER)->willReturnCallback(function () {
			return $this->userPointCount;
		});
		$deviceMapper->method('countPointsPerDevice')->with(self::DEVICE)->willReturnCallback(function () {
			return $this->devicePointCount;
		});

		$action->method('setLabel')->willReturnSelf();
		$action->method('setLink')->willReturnSelf();
		$notification->method('createAction')->willReturn($action);
		foreach (['setApp', 'setUser', 'setDateTime', 'setObject', 'addAction'] as $method) {
			$notification->method($method)->willReturnSelf();
		}
		$notificationManager->method('createNotification')->willReturn($notification);

		$this->pointMapper = $pointMapper;
		$this->deviceMapper = $deviceMapper;
		$this->notificationManager = $notificationManager;
		$this->notification = $notification;

		$this->quotaService = new QuotaService(
			$appConfig,
			$config,
			$notificationManager,
			$this->createMock(IURLGenerator::class),
			$pointMapper,
			$deviceMapper,
		);
	}

	private function check(int $nbPointsToInsert = 1): bool {
		return $this->quotaService->checkQuota(self::DEVICE, self::USER, 'mydevice', 'mysession', $nbPointsToInsert);
	}

	public function testUnlimitedQuotaDoesNotCountThePoints(): void {
		$this->quota = 0;
		$this->pointMapper->expects($this->never())->method('countPointsPerUser');

		$this->assertTrue($this->check(1000));
	}

	public function testPointsUnderTheQuotaAreAccepted(): void {
		$this->userPointCount = 5;
		$this->notificationManager->expects($this->never())->method('notify');

		$this->assertTrue($this->check(3));
	}

	public function testReachingTheQuotaNotifiesTheUserOnce(): void {
		$this->userPointCount = 9;
		$this->notification->expects($this->once())->method('setSubject')
			->with('quota_reached', [10, 'mydevice', 'mysession'])
			->willReturnSelf();
		$this->notification->expects($this->once())->method('setUser')->with(self::USER)->willReturnSelf();
		$this->notificationManager->expects($this->once())->method('notify')->with($this->notification);

		$this->assertTrue($this->check(1));
	}

	public function testABatchCrossingTheQuotaIsNotified(): void {
		// 8 + 5 points reach and cross the quota of 10
		$this->userPointCount = 8;
		$this->notificationManager->expects($this->once())->method('notify');

		$this->assertFalse($this->check(5));
	}

	public function testBlockedPointsAreNeitherStoredNorNotified(): void {
		// the user is already at the quota: the notification was sent when it was reached
		$this->userPointCount = 10;
		$this->notificationManager->expects($this->never())->method('notify');
		$this->pointMapper->expects($this->never())->method('deleteFirstPointsOfDevice');
		$this->pointMapper->expects($this->never())->method('deleteFirstPointsOfUser');

		$this->assertFalse($this->check(1));
	}

	public function testDeviceRotationDeletesTheOldestPointsOfTheDevice(): void {
		$this->userChoice = 'rotatedev';
		$this->userPointCount = 10;
		$this->devicePointCount = 5;
		$this->pointMapper->expects($this->once())->method('deleteFirstPointsOfDevice')->with(self::DEVICE, 3, 'mysql');
		$this->pointMapper->expects($this->never())->method('deleteFirstPointsOfUser');

		$this->assertTrue($this->check(3));
	}

	public function testDeviceRotationFallsBackToTheOldestPointsOfTheUser(): void {
		$this->userChoice = 'rotatedev';
		$this->userPointCount = 10;
		$this->devicePointCount = 1;
		$this->pointMapper->expects($this->once())->method('deleteFirstPointsOfDevice')->with(self::DEVICE, 1, 'mysql');
		$this->pointMapper->expects($this->once())->method('deleteFirstPointsOfUser')->with(self::USER, 2, 'mysql');

		$this->assertTrue($this->check(3));
	}

	public function testGlobalRotationDeletesTheOldestPointsOfTheUser(): void {
		$this->userChoice = 'rotateglob';
		$this->userPointCount = 10;
		$this->devicePointCount = 5;
		$this->pointMapper->expects($this->never())->method('deleteFirstPointsOfDevice');
		$this->pointMapper->expects($this->once())->method('deleteFirstPointsOfUser')->with(self::USER, 4, 'mysql');

		$this->assertTrue($this->check(4));
	}

	public function testRotationNeverDeletesAnythingUnderTheQuota(): void {
		$this->userChoice = 'rotateglob';
		$this->userPointCount = 2;
		$this->pointMapper->expects($this->never())->method('deleteFirstPointsOfUser');

		$this->assertTrue($this->check(8));
	}
}
