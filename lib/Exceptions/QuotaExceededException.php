<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Exceptions;

/**
 * Thrown when storing points would exceed the point quota of the user
 * and the user chose to block new points.
 */
class QuotaExceededException extends \Exception {
	public function __construct() {
		parent::__construct('quota_reached');
	}
}
