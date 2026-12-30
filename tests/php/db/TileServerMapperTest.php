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
			['<a href=javascript:alert(1)>a</a>', '<a>a</a>'],
			// entities encoded in the href can't break out of the attribute
			['<a href="https://a.b/&quot; onclick=&quot;alert(1)">a</a>', '<a href="https://a.b/&amp;quot; onclick=&amp;quot;alert(1)">a</a>'],
			// event handlers are dropped on every allowed tag, not only on anchors
			['<i onmouseover="alert(1)">x</i>', '<i>x</i>'],
			['<b onclick=alert(1)>bold</b>', '<b>bold</b>'],
			['<br onmouseover="alert(1)">', '<br>'],
			['<em style="color:red" onfocus="alert(1)">e</em>', '<em>e</em>'],
			['<strong onmouseover=alert(1)>s</strong onmouseover=alert(1)>', '<strong>s</strong>'],
			['<B ONMOUSEOVER=alert(1)>x</B >', '<b>x</b>'],
			// the text around the tags is escaped, entities are kept
			['a < b > c', 'a &lt; b &gt; c'],
			['&copy; 2026 <a href="https://osm.org">OSM</a> &amp; others', '&copy; 2026 <a href="https://osm.org">OSM</a> &amp; others'],
			['<a title="x" href="https://osm.org">OSM</a>', '<a href="https://osm.org">OSM</a>'],
		];
	}

	#[DataProvider('attributionProvider')]
	public function testSanitizeAttribution(?string $input, ?string $expected): void {
		$this->assertSame($expected, TileServerMapper::sanitizeAttribution($input));
	}
}
