<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Controller;

use OCA\PhoneTrack\AppInfo\Application;
use OCA\PhoneTrack\Db\TileServerMapper;
use OCA\PhoneTrack\Service\ToolsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;

class UtilsController extends Controller {

	private string $dbDoubleQuotes;

	public function __construct(
		string $appName,
		IRequest $request,
		private IConfig $config,
		private IAppConfig $appConfig,
		private IDBConnection $dbConnection,
		private ToolsService $toolsService,
		private TileServerMapper $tileServerMapper,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
		$dbType = $config->getSystemValue('dbtype');
		if ($dbType === 'pgsql') {
			$this->dbDoubleQuotes = '"';
		} else {
			$this->dbDoubleQuotes = '';
		}
	}

	/*
	 * quote and choose string escape function depending on database used
	 */
	private function db_quote_escape_string($str) {
		return $this->dbConnection->quote($str ?? '');
	}

	/**
	 * Add one tile server to the DB for current user
	 */
	#[NoAdminRequired]
	public function oldAddTileServer(string $servername, string $serverurl, string $type, string $token = '',
		string $layers = '', string $version = '', string $tformat = '', string $opacity = '', bool $transparent = false,
		int $minzoom = 1, int $maxzoom = 18, string $attribution = '') {
		// first we check it does not already exist
		$sqlts = '
			SELECT servername
			FROM *PREFIX*phonetrack_tileserver
			WHERE ' . $this->dbDoubleQuotes . 'user' . $this->dbDoubleQuotes . '=' . $this->db_quote_escape_string($this->userId) . '
				  AND servername=' . $this->db_quote_escape_string($servername) . '
				  AND type=' . $this->db_quote_escape_string($type) . ' ;';
		$req = $this->dbConnection->prepare($sqlts);
		$req->execute();
		$ts = null;
		while ($row = $req->fetch()) {
			$ts = $row['servername'];
			break;
		}
		$req->closeCursor();

		// then if not, we insert it
		if ($ts === null) {
			$sql = '
				INSERT INTO *PREFIX*phonetrack_tileserver
				(' . $this->dbDoubleQuotes . 'user' . $this->dbDoubleQuotes . ', type, servername, url, token, layers, version, format, opacity, transparent, minzoom, maxzoom, attribution)
				VALUES ('
					. $this->db_quote_escape_string($this->userId) . ','
					. $this->db_quote_escape_string($type) . ','
					. $this->db_quote_escape_string($servername) . ','
					. $this->db_quote_escape_string($serverurl) . ','
					. $this->db_quote_escape_string($token) . ','
					. $this->db_quote_escape_string($layers) . ','
					. $this->db_quote_escape_string($version) . ','
					. $this->db_quote_escape_string($tformat) . ','
					. $this->db_quote_escape_string($opacity) . ','
					. $this->db_quote_escape_string($transparent) . ','
					. $this->db_quote_escape_string($minzoom) . ','
					. $this->db_quote_escape_string($maxzoom) . ','
					. $this->db_quote_escape_string($attribution) . '
				) ;';
			$req = $this->dbConnection->prepare($sql);
			$req->execute();
			$req->closeCursor();
			$ok = 1;
		} else {
			$ok = 0;
		}

		return new DataResponse(['done' => $ok]);
	}

	/**
	 * Delete one tile server entry from DB for current user
	 */
	#[NoAdminRequired]
	public function oldDeleteTileServer($servername, $type) {
		$sqldel = '
			DELETE FROM *PREFIX*phonetrack_tileserver
			WHERE ' . $this->dbDoubleQuotes . 'user' . $this->dbDoubleQuotes . '=' . $this->db_quote_escape_string($this->userId) . '
				  AND servername=' . $this->db_quote_escape_string($servername) . '
				  AND type=' . $this->db_quote_escape_string($type) . ' ;';
		$req = $this->dbConnection->prepare($sqldel);
		$req->execute();
		$req->closeCursor();

		return new DataResponse(['done' => 1]);
	}

	/**
	 * Delete user options
	 */
	#[NoAdminRequired]
	public function deleteOptionsValues() {
		$keys = $this->config->getUserKeys($this->userId, Application::APP_ID);
		foreach ($keys as $key) {
			$this->config->deleteUserValue($this->userId, Application::APP_ID, $key);
		}
		return new DataResponse(['done' => 1]);
	}

	private const MAX_OPTION_KEY_COUNT = 300;
	private const MAX_OPTION_KEY_LENGTH = 64;
	private const MAX_OPTION_VALUE_LENGTH = 4096;

	/**
	 * Option keys and values come from the clients, they are stored as is
	 * in the preferences and loaded on every page load: keep them scalar,
	 * short and limited in number.
	 * @return string|null null when the key or value must be rejected
	 */
	private function sanitizeOption(string $key, mixed $value): ?string {
		if ($key === '' || strlen($key) > self::MAX_OPTION_KEY_LENGTH) {
			return null;
		}
		if (is_bool($value)) {
			$value = $value ? 'true' : 'false';
		}
		if (!is_string($value) && !is_int($value) && !is_float($value)) {
			return null;
		}
		$value = (string)$value;
		if (strlen($value) > self::MAX_OPTION_VALUE_LENGTH) {
			return null;
		}
		return $value;
	}

	private function canStoreOptionKey(string $key): bool {
		$keys = $this->config->getUserKeys($this->userId, Application::APP_ID);
		if (in_array($key, $keys, true)) {
			return true;
		}
		return count($keys) < self::MAX_OPTION_KEY_COUNT;
	}

	/**
	 * Save options values to the DB for current user
	 */
	#[NoAdminRequired]
	public function saveOptionValue(array $options) {
		if (count($options) > self::MAX_OPTION_KEY_COUNT) {
			return new DataResponse(['error' => 'too_many_options'], Http::STATUS_BAD_REQUEST);
		}
		$cleanOptions = [];
		foreach ($options as $key => $value) {
			$cleanValue = $this->sanitizeOption((string)$key, $value);
			if ($cleanValue === null || !$this->canStoreOptionKey((string)$key)) {
				return new DataResponse(['error' => 'invalid_option'], Http::STATUS_BAD_REQUEST);
			}
			$cleanOptions[(string)$key] = $cleanValue;
		}
		foreach ($cleanOptions as $key => $value) {
			$this->config->setUserValue($this->userId, Application::APP_ID, $key, $value);
		}
		return new DataResponse(['done' => true]);
	}

	/**
	 * Save options values to the DB for current user
	 */
	#[NoAdminRequired]
	public function saveOptionValues(array $values): DataResponse {
		if (count($values) > self::MAX_OPTION_KEY_COUNT) {
			return new DataResponse(['error' => 'too_many_options'], Http::STATUS_BAD_REQUEST);
		}
		$cleanValues = [];
		foreach ($values as $key => $value) {
			if ($value === true || $value === false) {
				$value = $value ? '1' : '0';
			}
			$cleanValue = $this->sanitizeOption((string)$key, $value);
			if ($cleanValue === null || !$this->canStoreOptionKey((string)$key)) {
				return new DataResponse(['error' => 'invalid_option'], Http::STATUS_BAD_REQUEST);
			}
			$cleanValues[(string)$key] = $cleanValue;
		}
		foreach ($cleanValues as $key => $value) {
			if ($key === 'maptiler_api_key' && $value !== '') {
				$this->toolsService->setEncryptedUserValue($this->userId, $key, $value);
			} else {
				$this->config->setUserValue($this->userId, Application::APP_ID, $key, $value);
			}
		}

		return new DataResponse('');
	}

	/**
	 * get options values from the config for current user
	 */
	#[NoAdminRequired]
	public function getOptionsValues() {
		$ov = [];
		$keys = $this->config->getUserKeys($this->userId, Application::APP_ID);
		foreach ($keys as $key) {
			$value = $this->config->getUserValue($this->userId, Application::APP_ID, $key);
			$ov[$key] = $value;
		}
		return new DataResponse(['values' => $ov]);
	}

	/**
	 * Set admin config values
	 *
	 * @param array $values
	 * @return DataResponse
	 * @throws AppConfigTypeConflictException
	 */
	public function setAdminConfig(array $values): DataResponse {
		foreach ($values as $key => $value) {
			if (in_array($key, ['maptiler_api_key'], true)) {
				return new DataResponse([], Http::STATUS_BAD_REQUEST);
			} elseif (is_int($value)) {
				try {
					$this->appConfig->setValueInt(Application::APP_ID, $key, $value, lazy: true);
				} catch (AppConfigTypeConflictException) {
					$this->appConfig->deleteKey(Application::APP_ID, $key);
					$this->appConfig->setValueInt(Application::APP_ID, $key, $value, lazy: true);
				}
			} else {
				// consider anything else as string
				try {
					$this->appConfig->setValueString(Application::APP_ID, $key, $value, lazy: true);
				} catch (AppConfigTypeConflictException) {
					$this->appConfig->deleteKey(Application::APP_ID, $key);
					$this->appConfig->setValueString(Application::APP_ID, $key, $value, lazy: true);
				}
			}
		}
		return new DataResponse('');
	}

	/**
	 * Set sensitive admin config values
	 *
	 * @param array $values
	 * @return DataResponse
	 * @throws AppConfigTypeConflictException
	 */
	#[PasswordConfirmationRequired]
	public function setSensitiveAdminConfig(array $values): DataResponse {
		foreach ($values as $key => $value) {
			if ($key === 'maptiler_api_key') {
				$this->appConfig->setValueString(Application::APP_ID, $key, $value, lazy: true, sensitive: true);
			} else {
				$this->appConfig->setValueString(Application::APP_ID, $key, $value, lazy: true);
			}
		}
		return new DataResponse('');
	}

	/**
	 * @param int $type
	 * @param string $name
	 * @param string $url
	 * @param string|null $attribution
	 * @param int|null $min_zoom
	 * @param int|null $max_zoom
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function addTileServer(int $type, string $name, string $url, ?string $attribution = null,
		?int $min_zoom = null, ?int $max_zoom = null): DataResponse {
		try {
			$tileServer = $this->tileServerMapper->createTileServer($this->userId, $type, $name, $url, $attribution, $min_zoom, $max_zoom);
			return new DataResponse($tileServer);
		} catch (\OCP\DB\Exception $e) {
			return new DataResponse($e->getMessage(), Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $id
	 * @param int $type
	 * @param string $name
	 * @param string $url
	 * @param string|null $attribution
	 * @param int|null $min_zoom
	 * @param int|null $max_zoom
	 * @return DataResponse
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 */
	#[NoAdminRequired]
	public function updateTileServer(
		int $id, int $type, string $name, string $url,
		?string $attribution = null, ?int $min_zoom = null, ?int $max_zoom = null,
	): DataResponse {
		try {
			$updatedTs = $this->tileServerMapper->updateTileServer($id, $this->userId, $type, $name, $url, $attribution, $min_zoom, $max_zoom);
			return new DataResponse($updatedTs);
		} catch (\OCP\DB\Exception $e) {
			return new DataResponse($e->getMessage(), Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $id
	 * @return DataResponse
	 */
	#[NoAdminRequired]
	public function deleteTileServer(int $id): DataResponse {
		try {
			$this->tileServerMapper->deleteTileserver($id, $this->userId);
			return new DataResponse(1);
		} catch (\OCP\DB\Exception $e) {
			return new DataResponse($e->getMessage(), Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $type
	 * @param string $name
	 * @param string $url
	 * @param string|null $attribution
	 * @param int|null $min_zoom
	 * @param int|null $max_zoom
	 * @return DataResponse
	 */
	public function adminAddTileServer(int $type, string $name, string $url, ?string $attribution = null,
		?int $min_zoom = null, ?int $max_zoom = null): DataResponse {
		try {
			$tileServer = $this->tileServerMapper->createTileServer(null, $type, $name, $url, $attribution, $min_zoom, $max_zoom);
			return new DataResponse($tileServer);
		} catch (\OCP\DB\Exception $e) {
			return new DataResponse($e->getMessage(), Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $id
	 * @param int $type
	 * @param string $name
	 * @param string $url
	 * @param string|null $attribution
	 * @param int|null $min_zoom
	 * @param int|null $max_zoom
	 * @return DataResponse
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 */
	public function adminUpdateTileServer(
		int $id, int $type, string $name, string $url,
		?string $attribution = null, ?int $min_zoom = null, ?int $max_zoom = null,
	): DataResponse {
		try {
			$updatedTs = $this->tileServerMapper->updateTileServer($id, null, $type, $name, $url, $attribution, $min_zoom, $max_zoom);
			return new DataResponse($updatedTs);
		} catch (\OCP\DB\Exception $e) {
			return new DataResponse($e->getMessage(), Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $id
	 * @return DataResponse
	 */
	public function adminDeleteTileServer(int $id): DataResponse {
		try {
			$this->tileServerMapper->deleteTileserver($id, null);
			return new DataResponse(1);
		} catch (\OCP\DB\Exception $e) {
			return new DataResponse($e->getMessage(), Http::STATUS_BAD_REQUEST);
		}
	}
}
