<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Db;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TileServerMapperTest extends TestCase {

	public static function attributionProvider(): array {
		return [
			[null, null],
			['', ''],
			['© OSM contributors', '© OSM contributors'],
			['<br>line', '<br>line'],
			['<b>bold</b>', '<b>bold</b>'],
			['<a href="https://osm.org/copyright">OSM</a>', '<a href="https://osm.org/copyright">OSM</a>'],
			// unsafe href dropped, text kept
			['<a href="javascript:alert(1)">OSM</a>', '<a>OSM</a>'],
			// non-anchor tags stripped
			['<img src=x onerror=alert(1)>hi', 'hi'],
			['<script>alert(1)</script>ok', 'alert(1)ok'],
			// other attributes dropped
			['<a href="https://a.b" onclick="alert(1)">a</a>', '<a href="https://a.b">a</a>'],
		];
	}

	#[DataProvider('attributionProvider')]
	public function testSanitizeAttribution(?string $input, ?string $expected): void {
		$this->assertSame($expected, TileServerMapper::sanitizeAttribution($input));
	}
}
