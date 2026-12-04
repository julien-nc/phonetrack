<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Notification;

use OCA\PhoneTrack\AppInfo\Application;
use OCA\PhoneTrack\Service\UnitsService;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Server;
use PHPUnit\Framework\TestCase;

class NotifierTest extends TestCase {

	private const USER_1 = 'pt_notifier_test';

	private IConfig $config;
	private Notifier $notifier;

	protected function setUp(): void {
		$this->config = Server::get(IConfig::class);
		$this->notifier = new Notifier(
			Server::get(IFactory::class),
			Server::get(IURLGenerator::class),
			Server::get(UnitsService::class),
		);
		$this->config->deleteUserValue(self::USER_1, Application::APP_ID, 'distance_unit');
	}

	protected function tearDown(): void {
		$this->config->deleteUserValue(self::USER_1, Application::APP_ID, 'distance_unit');
	}

	private function createNotification(string $subject, array $subjectParameters): INotification {
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn(Application::APP_ID);
		$notification->method('getSubject')->willReturn($subject);
		$notification->method('getSubjectParameters')->willReturn($subjectParameters);
		$notification->method('getUser')->willReturn(self::USER_1);
		$notification->method('setParsedSubject')->willReturnSelf();
		$notification->method('setIcon')->willReturnSelf();
		$notification->method('setLink')->willReturnSelf();
		return $notification;
	}

	public function testCloseProximNotificationUsesMetricByDefault(): void {
		$notification = $this->createNotification('close_proxim', ['device1', 200, 'device2']);
		$notification->expects($this->once())
			->method('setParsedSubject')
			->with('Device "device1" is now closer than 200.00 m to "device2".');
		$this->notifier->prepare($notification, 'en');
	}

	public function testCloseProximNotificationUsesRecipientUnit(): void {
		$this->config->setUserValue(self::USER_1, Application::APP_ID, 'distance_unit', 'imperial');
		$notification = $this->createNotification('close_proxim', ['device1', 200, 'device2']);
		$notification->expects($this->once())
			->method('setParsedSubject')
			->with('Device "device1" is now closer than 656.17 ft to "device2".');
		$this->notifier->prepare($notification, 'en');
	}

	public function testFarProximNotificationUsesRecipientUnit(): void {
		$this->config->setUserValue(self::USER_1, Application::APP_ID, 'distance_unit', 'nautical');
		$notification = $this->createNotification('far_proxim', ['device1', 2000, 'device2']);
		$notification->expects($this->once())
			->method('setParsedSubject')
			->with('Device "device1" is now farther than 1.08 nmi from "device2".');
		$this->notifier->prepare($notification, 'en');
	}
}
