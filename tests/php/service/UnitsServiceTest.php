<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Service;

use OCA\PhoneTrack\AppInfo\Application;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\TestCase;

class UnitsServiceTest extends TestCase {

	private const USER_1 = 'pt_units_test';

	private IConfig $config;
	private UnitsService $unitsService;

	protected function setUp(): void {
		$this->config = Server::get(IConfig::class);
		$this->unitsService = Server::get(UnitsService::class);
		$this->deleteUserValues();
	}

	protected function tearDown(): void {
		$this->deleteUserValues();
	}

	private function deleteUserValues(): void {
		$this->config->deleteUserValue(self::USER_1, Application::APP_ID, 'distance_unit');
	}

	public function testGetDistanceUnitReturnsConfiguredUnit(): void {
		$this->config->setUserValue(self::USER_1, Application::APP_ID, 'distance_unit', 'nautical');
		$this->assertEquals('nautical', $this->unitsService->getDistanceUnit(self::USER_1));
	}

	public function testGetDistanceUnitDefaultsToMetric(): void {
		$this->assertEquals('metric', $this->unitsService->getDistanceUnit(self::USER_1));
	}

	public function testGetDistanceUnitIgnoresInvalidValue(): void {
		$this->config->setUserValue(self::USER_1, Application::APP_ID, 'distance_unit', 'furlongs');
		$this->assertEquals('metric', $this->unitsService->getDistanceUnit(self::USER_1));
	}

	public function testFormatDistanceMetric(): void {
		$this->assertEquals('500.00 m', $this->unitsService->formatDistance(500.0, 'metric'));
		$this->assertEquals('1000.00 m', $this->unitsService->formatDistance(1000.0, 'metric'));
		$this->assertEquals('2.00 km', $this->unitsService->formatDistance(2000.0, 'metric'));
	}

	public function testFormatDistanceImperial(): void {
		$this->assertEquals('1640.42 ft', $this->unitsService->formatDistance(500.0, 'imperial'));
		$this->assertEquals('1.24 mi', $this->unitsService->formatDistance(2000.0, 'imperial'));
	}

	public function testFormatDistanceNautical(): void {
		$this->assertEquals('1.08 nmi', $this->unitsService->formatDistance(2000.0, 'nautical'));
	}

	public function testFormatDistanceDefaultsToMetric(): void {
		$this->assertEquals('2.00 km', $this->unitsService->formatDistance(2000.0, 'furlongs'));
	}
}
