<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Service;

use PHPUnit\Framework\TestCase;

class MapServiceTest extends TestCase {

	public function testSanitizeTileSubdomainAcceptsKnownSubdomains(): void {
		foreach (['a', 'b', 'c'] as $subdomain) {
			$this->assertSame($subdomain, MapService::sanitizeTileSubdomain($subdomain));
		}
	}

	public function testSanitizeTileSubdomainRejectsHostInjections(): void {
		foreach ([null, '', 'd', 'evil.com/x#', 'example.com/?', 'AB', 'a.b'] as $value) {
			$this->assertMatchesRegularExpression('/^[a-c]$/', MapService::sanitizeTileSubdomain($value));
		}
	}
}
