<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Service;

use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class WebhookServiceTest extends TestCase {

	private IClient|MockObject $client;
	private ICache|MockObject $cache;
	private WebhookService $webhookService;

	protected function setUp(): void {
		parent::setUp();

		$clientService = $this->createMock(IClientService::class);
		$this->client = $this->createMock(IClient::class);
		$clientService->method('newClient')->willReturn($this->client);

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$this->cache = $this->createMock(ICache::class);
		$cacheFactory->method('createLocal')->willReturn($this->cache);

		$this->webhookService = new WebhookService(
			$clientService,
			$this->createMock(LoggerInterface::class),
			$cacheFactory,
		);
	}

	public static function urlProvider(): array {
		return [
			['https://example.com/hook', true],
			['http://example.com/hook', true],
			['https://user:pass@example.com/hook', true],
			['', false],
			['ftp://example.com/hook', false],
			['file:///etc/passwd', false],
			['/relative/path', false],
			['https:///nohost', false],
			// no NUL byte or control character
			["https://example.com/\0hook", false],
		];
	}

	#[DataProvider('urlProvider')]
	public function testIsValidUrl(string $url, bool $expected): void {
		$this->assertSame($expected, WebhookService::isValidUrl($url));
	}

	public function testSendRequestCallsTheClientForAValidUrl(): void {
		$this->cache->method('get')->willReturn(null);
		$this->client->expects($this->once())
			->method('request')
			->with('GET', 'https://example.com/hook');
		$this->webhookService->sendRequest('https://example.com/hook');
	}

	public function testSendRequestDoesNotCallTheClientForAnInvalidUrl(): void {
		$this->client->expects($this->never())->method('request');
		$this->webhookService->sendRequest('file:///etc/passwd');
		$this->webhookService->sendRequest('');
	}

	public function testSendRequestIsThrottledPerUrl(): void {
		$this->cache->method('get')->willReturnOnConsecutiveCalls(null, true, null);
		$this->client->expects($this->exactly(2))->method('request');
		$this->webhookService->sendRequest('https://example.com/hook');
		// second call within the interval: throttled
		$this->webhookService->sendRequest('https://example.com/hook');
		// another URL: not throttled
		$this->webhookService->sendRequest('https://example.com/other');
	}
}
