<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Service;

use OCP\Http\Client\IClientService;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Fetch the webhook URLs configured on geofences and proximity alerts.
 *
 * These URLs are stored by authenticated users and requested by the server,
 * possibly on behalf of an anonymous logging device. They must be validated
 * and fetched through the Nextcloud HTTP client so the local address and
 * redirect protections apply.
 */
class WebhookService {

	private const MAX_URL_LENGTH = 2048;
	private const MIN_INTERVAL_SECONDS = 60;

	private ICache $throttleCache;

	public function __construct(
		private IClientService $clientService,
		private LoggerInterface $logger,
		ICacheFactory $cacheFactory,
	) {
		$this->throttleCache = $cacheFactory->createLocal('phonetrack_webhooks');
	}

	/**
	 * Only absolute http(s) URLs with a host are accepted.
	 */
	public static function isValidUrl(string $url): bool {
		if ($url === '' || strlen($url) > self::MAX_URL_LENGTH) {
			return false;
		}
		if (preg_match('/[\x00-\x1f\x7f]/', $url) === 1) {
			return false;
		}
		$parts = parse_url($url);
		if (!is_array($parts)) {
			return false;
		}
		$scheme = strtolower($parts['scheme'] ?? '');
		if (!in_array($scheme, ['http', 'https'], true)) {
			return false;
		}
		return isset($parts['host']) && $parts['host'] !== '';
	}

	/**
	 * Request a webhook URL. The response body is discarded on purpose:
	 * webhook targets are not trusted and must not be able to exhaust
	 * the PHP memory limit.
	 */
	public function sendRequest(string $url, bool $isPost = false): void {
		if (!$this->isValidUrl($url)) {
			$this->logger->warning('Ignored PhoneTrack webhook with an invalid URL', ['app' => 'phonetrack']);
			return;
		}

		// one request per URL and interval, a logging device could otherwise
		// trigger the same webhook for every point it sends
		$throttleKey = sha1(($isPost ? 'p' : 'g') . $url);
		if ($this->throttleCache->get($throttleKey) === true) {
			return;
		}
		$this->throttleCache->set($throttleKey, true, self::MIN_INTERVAL_SECONDS);

		$options = [
			'timeout' => 5,
			'connect_timeout' => 3,
			// the redirect targets are checked by the Nextcloud client,
			// not following them at all is the safest option
			'allow_redirects' => false,
			// do not download the body
			'stream' => true,
		];

		try {
			$response = $this->clientService->newClient()->request($isPost ? 'POST' : 'GET', $url, $options);
			$body = $response->getBody();
			if (is_resource($body)) {
				fclose($body);
			}
		} catch (Throwable $e) {
			$this->logger->warning('Error during PhoneTrack webhook request', ['exception' => $e]);
		}
	}
}
