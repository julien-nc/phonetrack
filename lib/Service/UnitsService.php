<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Service;

use OCA\PhoneTrack\AppInfo\Application;
use OCP\IConfig;

class UnitsService {

	public const DISTANCE_UNITS = ['metric', 'imperial', 'nautical'];

	public const METERSTOMILES = 0.0006213711;
	public const METERSTOFOOT = 3.28084;
	public const METERSTONAUTICALMILES = 0.000539957;

	public function __construct(
		private IConfig $config,
	) {
	}

	/**
	 * Get the distance unit configured by a user, defaulting to metric
	 */
	public function getDistanceUnit(string $userId): string {
		$unit = $this->config->getUserValue($userId, Application::APP_ID, 'distance_unit');
		return in_array($unit, self::DISTANCE_UNITS, true) ? $unit : 'metric';
	}
}
