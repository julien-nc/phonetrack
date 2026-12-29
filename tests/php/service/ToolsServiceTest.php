<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Service;

use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ToolsServiceTest extends TestCase {

	private ICrypto $crypto;
	private IConfig|MockObject $config;
	private IAppManager|MockObject $appManager;
	private ToolsService $toolsService;

	protected function setUp(): void {
		parent::setUp();
		$this->crypto = \OC::$server->get(ICrypto::class);
		$this->config = $this->createMock(IConfig::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->toolsService = new ToolsService($this->crypto, $this->config, $this->appManager);
	}

	public function testDecryptUserValueReturnsOriginalValue(): void {
		$clearValue = 'my maptiler api key';
		$encrypted = $this->crypto->encrypt($clearValue);

		$this->assertSame($clearValue, $this->toolsService->decryptUserValue($encrypted));
	}

	public function testDecryptUserValueFallsBackToRawValue(): void {
		$clearValue = 'clear text value stored by an older app version';

		$this->assertSame($clearValue, $this->toolsService->decryptUserValue($clearValue));
	}

	public function testDecryptUserValueFallsBackOnGarbage(): void {
		$garbage = 'not-valid-ciphertext';

		$this->assertSame($garbage, $this->toolsService->decryptUserValue($garbage));
	}

	public function testGetEncryptedUserValueWithoutUser(): void {
		$this->assertSame('', $this->toolsService->getEncryptedUserValue(null, 'maptiler_api_key'));
	}

	public function testGetEncryptedUserValueWithEmptyStoredValue(): void {
		$this->config->method('getUserValue')
			->willReturn('');

		$this->assertSame('', $this->toolsService->getEncryptedUserValue('user', 'maptiler_api_key'));
	}

	public function testGetEncryptedUserValueDecryptsStoredValue(): void {
		$clearValue = 'my maptiler api key';
		$this->config->method('getUserValue')
			->willReturn($this->crypto->encrypt($clearValue));

		$this->assertSame($clearValue, $this->toolsService->getEncryptedUserValue('user', 'maptiler_api_key'));
	}

	public function testGetEncryptedUserValueFallsBackToClearStoredValue(): void {
		$clearValue = 'clear text value stored by an older app version';
		$this->config->method('getUserValue')
			->willReturn($clearValue);

		$this->assertSame($clearValue, $this->toolsService->getEncryptedUserValue('user', 'maptiler_api_key'));
	}

	public static function emailListProvider(): array {
		return [
			[null, true],
			['', true],
			['me@example.com', true],
			[' me@example.com , you@example.com ', true],
			['me@example.com,you@example.com,them@example.com', true],
			['me@example.com,you@example.com,them@example.com,other@example.com', false],
			['not-an-email', false],
			['me@example.com,junk', false],
		];
	}

	#[DataProvider('emailListProvider')]
	public function testIsValidEmailList(?string $list, bool $expected): void {
		$this->assertSame($expected, ToolsService::isValidEmailList($list));
	}
}
