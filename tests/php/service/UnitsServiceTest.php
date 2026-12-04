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
}
