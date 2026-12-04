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

	/**
	 * Format a distance expressed in meters for display in the given unit,
	 * mirroring the metersToDistance() JS helper
	 */
	public function formatDistance(float $meters, string $unit): string {
		switch ($unit) {
			case 'imperial':
				$miles = $meters * self::METERSTOMILES;
				if ($miles < 1) {
					return number_format($meters * self::METERSTOFOOT, 2, '.', '') . ' ft';
				}
				return number_format($miles, 2, '.', '') . ' mi';
			case 'nautical':
				return number_format($meters * self::METERSTONAUTICALMILES, 2, '.', '') . ' nmi';
			default:
				if ($meters > 1000) {
					return number_format($meters / 1000, 2, '.', '') . ' km';
				}
				return number_format($meters, 2, '.', '') . ' m';
		}
	}
}
