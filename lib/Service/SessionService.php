<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Service;

use DateTime;
use Exception as GlobalException;
use OC\User\NoUserException;
use OCA\PhoneTrack\AppInfo\Application;
use OCA\PhoneTrack\Db\Device;
use OCA\PhoneTrack\Db\DeviceMapper;
use OCA\PhoneTrack\Db\GeofenceMapper;
use OCA\PhoneTrack\Db\Point;
use OCA\PhoneTrack\Db\PointMapper;
use OCA\PhoneTrack\Db\ProximMapper;
use OCA\PhoneTrack\Db\PublicShare;
use OCA\PhoneTrack\Db\PublicShareMapper;
use OCA\PhoneTrack\Db\Session;
use OCA\PhoneTrack\Db\SessionMapper;
use OCA\PhoneTrack\Db\Share;
use OCA\PhoneTrack\Db\ShareMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;
use stdClass;

class SessionService {

	private string $appVersion;

	public function __construct(
		private SessionMapper $sessionMapper,
		private DeviceMapper $deviceMapper,
		private PublicShareMapper $publicShareMapper,
		private GeofenceMapper $geofenceMapper,
		private ProximMapper $proximMapper,
		private ShareMapper $shareMapper,
		private PointMapper $pointMapper,
		private ImportGpxService $importGpxService,
		private IUserManager $userManager,
		private IUserSession $userSession,
		private IDBConnection $db,
		private IRootFolder $root,
		private IConfig $config,
		private IAppConfig $appConfig,
		private ISecureRandom $secureRandom,
		private LoggerInterface $logger,
	) {
		$this->appVersion = $this->appConfig->getValueString(Application::APP_ID, 'installed_version');
	}

	/**
	 * Generate a random token with a CSPRNG.
	 * All tokens exposed in URLs or used as access credentials
	 * (session, public view, share and device name tokens) must use this.
	 */
	public function generateToken(): string {
		return $this->secureRandom->generate(40, ISecureRandom::CHAR_ALPHANUMERIC);
	}

	private function db_quote_escape_string($str) {
		return $this->db->quote($str ?? '');
	}

	public function findUsers($id) {
		$userIds = [];
		// get owner with mapper
		$session = $this->sessionMapper->find($id);
		$userIds[] = $session->getUser();

		// get user shares from session token
		$token = $session->getToken();
		$qb = $this->db->getQueryBuilder();
		$qb->select('username')
			->from('phonetrack_shares', 's')
			->where(
				$qb->expr()->eq('session_token', $qb->createNamedParameter($token, IQueryBuilder::PARAM_STR))
			);
		$req = $qb->executeQuery();
		while ($row = $req->fetch()) {
			if (!in_array($row['username'], $userIds)) {
				$userIds[] = $row['username'];
			}
		}
		$req->closeCursor();

		return $userIds;
	}

	private function getOrCreateExportDir(string $userId): Folder {
		$userFolder = $this->root->getUserFolder($userId);

		$dirPath = $this->config->getUserValue($userId, Application::APP_ID, 'autoexportpath', '/PhoneTrack_export');

		if (!$userFolder->nodeExists($dirPath)) {
			return $userFolder->newFolder($dirPath);
		}

		$dir = $userFolder->get($dirPath);
		if ($dir instanceof Folder && $dir->isCreatable()) {
			return $dir;
		}
		throw new \Exception('Impossible to create export directory');
	}

	/**
	 * purge points of sessions with an auto purge value
	 * triggered by the NC cron job, after the auto export
	 *
	 * the purge boundary is the min timestamp of the auto export window
	 * of the same period, so the previous and the current period
	 * are always kept
	 */
	private function cronAutoPurge() {
		$periods = $this->getPeriodWindows();
		foreach (['day' => 'daily', 'week' => 'weekly', 'month' => 'monthly'] as $s => $exportType) {
			$this->purgePointsOfSessionsWithAutopurge($s, $periods[$exportType]['min']);
		}
	}

	private function purgePointsOfSessionsWithAutopurge(string $autopurgeValue, int $timestamp) {
		// get all sessions with this auto purge value
		$sessions = $this->sessionMapper->findByAutoPurge($autopurgeValue);

		$deviceIds = [];
		foreach ($sessions as $session) {
			$sessionDevices = $this->deviceMapper->findBySessionId($session->getId());
			foreach ($sessionDevices as $device) {
				$deviceIds[] = $device->getId();
			}
		}

		foreach ($deviceIds as $deviceId) {
			$this->deviceMapper->deletePointsOlderThan($deviceId, $timestamp);
		}
	}

	/**
	 * compute the min/max timestamps and export file suffixes
	 * of the last day, week and month, in the server timezone
	 * used by both the auto export and the auto purge so their ranges always match
	 */
	private function getPeriodWindows(): array {
		$dtz = ini_get('date.timezone');
		if ($dtz === '') {
			$dtz = 'UTC';
		}
		date_default_timezone_set($dtz);

		// last day
		$now = new DateTime();
		// get beginning of today
		$dateMaxDay = new DateTime($now->format('Y-m-d'));
		$maxDayTimestamp = $dateMaxDay->getTimestamp();
		$minDayTimestamp = $maxDayTimestamp - (24 * 60 * 60);
		$dailySuffix = '_daily_' . $dateMaxDay->modify('-1 day')->format('Y-m-d');

		// last week
		$now = new DateTime();
		while (intval($now->format('N')) !== 1) {
			$now->modify('-1 day');
		}
		$dateWeekMax = new DateTime($now->format('Y-m-d'));
		$maxWeekTimestamp = $dateWeekMax->getTimestamp();
		$minWeekTimestamp = $maxWeekTimestamp - (7 * 24 * 60 * 60);
		$weeklySuffix = '_weekly_' . $dateWeekMax->modify('-7 day')->format('Y-m-d');

		// last month
		$now = new DateTime();
		while (intval($now->format('d')) !== 1) {
			$now->modify('-1 day');
		}
		$dateMonthMax = new DateTime($now->format('Y-m-d'));
		$maxMonthTimestamp = $dateMonthMax->getTimestamp();
		$now->modify('-1 day');
		while (intval($now->format('d')) !== 1) {
			$now->modify('-1 day');
		}
		$dateMonthMin = new DateTime($now->format('Y-m-d'));
		$minMonthTimestamp = $dateMonthMin->getTimestamp();
		$monthlySuffix = '_monthly_' . $dateMonthMin->format('Y-m');

		date_default_timezone_set('UTC');

		return [
			'daily' => [
				'min' => $minDayTimestamp,
				'max' => $maxDayTimestamp,
				'suffix' => $dailySuffix,
			],
			'weekly' => [
				'min' => $minWeekTimestamp,
				'max' => $maxWeekTimestamp,
				'suffix' => $weeklySuffix,
			],
			'monthly' => [
				'min' => $minMonthTimestamp,
				'max' => $maxMonthTimestamp,
				'suffix' => $monthlySuffix,
			],
		];
	}

	/**
	 * auto export
	 * triggered by NC cron job
	 *
	 * export sessions
	 */
	public function cronAutoExport(): \Generator {
		$userNames = [];

		$periods = $this->getPeriodWindows();

		$phonetrackUserIds = $this->sessionMapper->getUserIds();

		foreach ($phonetrackUserIds as $userId) {
			$userSessions = $this->sessionMapper->findByUser($userId);
			$candidateUserSessions = array_filter($userSessions, static function (Session $session) {
				return $session->getAutoexport() !== 'no';
			});
			$candidateUserSessions = array_values($candidateUserSessions);
			// if there is no session with autoexport enabled: skip this user
			if (count($candidateUserSessions) === 0) {
				continue;
			}

			$user = $this->userManager->get($userId);
			// if the user does not exist: skip this user
			if ($user === null) {
				continue;
			}

			$userFolder = $this->root->getUserFolder($userId);

			// impersonate the user so the files activity hooks
			// consider them the file creator instead of falling
			// back to a "remote account"
			$this->userSession->setUser($user);
			try {
				foreach ($candidateUserSessions as $session) {
					$dbname = $session->getName();
					$dbtoken = $session->getToken();
					$dbexportType = $session->getAutoexport();
					// export if autoexport is set
					if ($dbexportType !== 'no') {
						$exportType = match ($dbexportType) {
							'weekly', 'monthly' => $dbexportType,
							default => 'daily',
						};
						$period = $periods[$exportType];
						$suffix = $period['suffix'];
						$filters = [
							'timestamp' => [
								'min' => $period['min'],
								'max' => $period['max'],
							],
						];
						$dir = $this->getOrCreateExportDir($userId);
						// check if file already exists
						$exportName = $dbname . $suffix . '.gpx';

						$rel_path = str_replace($userFolder->getPath(), '', $dir->getPath());
						$exportPath = $rel_path . '/' . $exportName;
						if (!$dir->nodeExists($exportName)) {
							[$done, $warning] = $this->exportSession($dbname, $dbtoken, $exportPath, $userId, $filters);
							if ($warning === 1) {
								yield "Not exporting session $dbname of $userId in '$exportPath', no points";
							} else {
								yield "Exporting session $dbname of $userId in '$exportPath'";
							}
						} else {
							yield "Cannot export session $dbname of $userId in '$exportPath', file already exists";
						}
					}
				}
			} finally {
				$this->userSession->setUser(null);
			}
		}
		// we run the auto purge method AFTER the auto export
		// to avoid deleting data before it has been eventually exported
		$this->cronAutoPurge();
		return [];
	}

	/**
	 * @param Device $device
	 * @param string $userId
	 * @param string $target
	 * @param array|null $filters
	 * @return string the actual export path
	 * @throws Exception
	 * @throws InvalidPathException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws LockedException
	 * @throws NoUserException
	 */
	public function exportDevice(Device $device, string $userId, string $target, ?array $filters = null): string {
		if (str_ends_with($target, '/')) {
			$target .= $device->getName();
		}
		$userFolder = $this->root->getUserFolder($userId);
		$gpxHeader = $this->generateGpxHeader($device->getName());
		if (!str_ends_with($target, '.gpx')) {
			$target .= '.gpx';
		}
		if (!$userFolder->nodeExists($target)) {
			$file = $userFolder->newFile($target);
		} else {
			$file = $userFolder->get($target);
			if (!($file instanceof File)) {
				throw new \Exception('Target node is not a file');
			}
		}
		$fd = $file->fopen('w');
		fwrite($fd, $gpxHeader);

		$nbPoints = $this->deviceMapper->countPointsPerDevice($device->getId(), $filters);
		$chunks = $this->getDeviceAsGpxTrk($device->getId(), $device->getName(), $filters, $nbPoints);
		foreach ($chunks as $chunk) {
			fwrite($fd, $chunk);
		}

		fwrite($fd, '</gpx>');
		fclose($fd);
		$file->touch();
		return $target;
	}

	public function exportSession(string $name, string $token, string $target, string $username = '', ?array $filters = null, bool $useNewUiFilters = false): array {
		date_default_timezone_set('UTC');
		$done = false;
		$warning = 0;
		$userFolder = null;
		if ($username !== '') {
			$userFolder = $this->root->getUserFolder($username);
			$userId = $username;
		} else {
			return [false, 0];
		}
		// get options to know if we should export one file per device
		$ofpd = $this->config->getUserValue($userId, Application::APP_ID, 'exportoneperdev', 'false');
		$oneFilePerDevice = ($ofpd === 'true');

		$path = $target;
		if (str_contains($path, '..')) {
			throw new InvalidPathException('Invalid path');
		}
		$cleanPath = $path;
		$cleanPath = str_replace(['../', '..\\'], '', $path);
		if (str_ends_with($cleanPath, '/')) {
			$cleanPath .= $name;
		}
		if (!str_ends_with($cleanPath, '.gpx') && !str_ends_with($cleanPath, '.GPX')) {
			$cleanPath .= '.gpx';
		}

		$file = null;
		$filePossible = false;
		$dirPath = dirname($cleanPath);
		$newFileName = basename($cleanPath);
		if ($oneFilePerDevice) {
			if ($userFolder->nodeExists($dirPath)) {
				$dir = $userFolder->get($dirPath);
				if ($dir instanceof Folder && $dir->isCreatable()) {
					$filePossible = true;
				}
			}
		} else {
			if ($userFolder->nodeExists($cleanPath)) {
				$dir = $userFolder->get($dirPath);
				$file = $userFolder->get($cleanPath);
				if ($file instanceof File && $file->isUpdateable()) {
					$filePossible = true;
				}
			} else {
				if ($userFolder->nodeExists($dirPath)) {
					$dir = $userFolder->get($dirPath);
					if ($dir instanceof Folder && $dir->isCreatable()) {
						$filePossible = true;
					}
				}
			}
		}
		if (!$dir instanceof Folder) {
			throw new GlobalException('Export directory is not a directory');
		}

		if ($filePossible) {
			// check if session exists and is owned by this user
			$sessionToken = null;
			$sessionId = null;
			try {
				$dbSession = $this->sessionMapper->findByToken($token, $userId);
				$sessionToken = $token;
				$sessionId = $dbSession->getId();
			} catch (DoesNotExistException $e) {
			}

			// if not, check it is a shared session
			if ($sessionToken === null) {
				$isShared = $this->sessionMapper->isSharedWith($token, $userId);
				if ($isShared) {
					$sessionToken = $isShared['session_token'];
					$sessionId = $isShared['session_id'];
				}
			}

			// session exists
			if ($sessionToken !== null) {
				// indexed by track name
				$coords = [];
				// get list of all devices which have points in this session (without filters)
				$devices = $this->deviceMapper->getDevicesWithPointsInSession($sessionId);

				// get the coords for each device
				$result[$name] = [];

				// get filters
				if ($filters === null) {
					$filters = $useNewUiFilters
						? $this->getCurrentFiltersNewUi($userId)
						: $this->getCurrentFilters2($userId);
				}

				// check if there are points in this session (with filters)
				$sessionPointNumber = $this->sessionMapper->countPointsPerSession($sessionId, $filters);
				if ($sessionPointNumber > 0) {
					// check if all devices of this session (not filtered) have points
					if ($this->deviceMapper->countDevicesPerSession($sessionId) > count($devices)) {
						$warning = 2;
					}
					// one file for the whole session
					if (!$oneFilePerDevice) {
						$gpxHeader = $this->generateGpxHeader($name, count($devices));
						if (!$dir->nodeExists($newFileName)) {
							$file = $dir->newFile($newFileName);
						} else {
							$file = $dir->get($newFileName);
							if (!$file instanceof File) {
								throw new Exception('Export file is not a file');
							}
						}
						$fd = $file->fopen('w');
						fwrite($fd, $gpxHeader);
					}
					foreach ($devices as $device) {
						$deviceId = $device->getId();
						$deviceName = $device->getName();

						// check if there are coords for this device (with filters)
						$nbPoints = $this->deviceMapper->countPointsPerDevice($deviceId, $filters);
						if ($nbPoints > 0) {
							// generate a file for this device if needed
							if ($oneFilePerDevice) {
								$gpxHeader = $this->generateGpxHeader($name);
								// generate file name for this device
								$devFileName = str_replace(['.gpx', '.GPX'], '_' . $deviceName . '.gpx', $newFileName);
								if (!$dir->nodeExists($devFileName)) {
									$file = $dir->newFile($devFileName);
								} else {
									$file = $dir->get($devFileName);
									if (!$file instanceof File) {
										throw new Exception('Export file is not a file');
									}
								}
								$fd = $file->fopen('w');
								fwrite($fd, $gpxHeader);
							}

							$chunks = $this->getDeviceAsGpxTrk($deviceId, $deviceName, $filters, $nbPoints);
							foreach ($chunks as $chunk) {
								fwrite($fd, $chunk);
							}

							if ($oneFilePerDevice) {
								fwrite($fd, '</gpx>');
								fclose($fd);
								$file->touch();
							}
						} else {
							$warning = 2;
						}
					}
					if (!$oneFilePerDevice) {
						fwrite($fd, '</gpx>');
						fclose($fd);
						$file->touch();
					}
				} else {
					$warning = 1;
				}
				$done = true;
			}
		}

		return [$done, $warning];
	}

	public function getSessionGpxData(Session $session, string $userId, bool $useNewUiFilters = false): \Generator {
		$sessionId = $session->getId();
		$devices = $this->deviceMapper->getDevicesWithPointsInSession($sessionId);

		$filters = $useNewUiFilters
			? $this->getCurrentFiltersNewUi($userId)
			: $this->getCurrentFilters2($userId);

		// check if there are points in this session (with filters)
		$sessionPointNumber = $this->sessionMapper->countPointsPerSession($sessionId, $filters);
		if ($sessionPointNumber === 0) {
			return '';
		}
		// one file for the whole session
		yield $this->generateGpxHeader($session->getName(), count($devices));
		foreach ($devices as $device) {
			$deviceId = $device->getId();
			$deviceName = $device->getName();

			// check if there are coords for this device (with filters)
			$nbPoints = $this->deviceMapper->countPointsPerDevice($deviceId, $filters);
			if ($nbPoints > 0) {
				$chunks = $this->getDeviceAsGpxTrk($deviceId, $deviceName, $filters, $nbPoints);
				foreach ($chunks as $chunk) {
					yield $chunk;
				}
			}
		}
		yield '</gpx>';
		return [];
	}

	public function getCurrentFilters($userId) {
		$filters = null;
		$options = [];
		$keys = $this->config->getUserKeys($userId, Application::APP_ID);
		foreach ($keys as $key) {
			$value = $this->config->getUserValue($userId, Application::APP_ID, $key);
			$options[$key] = $value;
		}
		if (array_key_exists('applyfilters', $options) && $options['applyfilters'] === 'true') {
			$filters = [];
			if (array_key_exists('datemin', $options) && $options['datemin'] !== '') {
				$hourmin = (array_key_exists('hourmin', $options) && $options['hourmin'] !== '') ? (int)$options['hourmin'] : 0;
				$minutemin = (array_key_exists('minutemin', $options) && $options['minutemin'] !== '') ? (int)$options['minutemin'] : 0;
				$secondmin = (array_key_exists('secondmin', $options) && $options['secondmin'] !== '') ? (int)$options['secondmin'] : 0;
				$filters['tsmin'] = ((int)$options['datemin']) + (3600 * $hourmin) + (60 * $minutemin) + $secondmin;
			} else {
				if (array_key_exists('hourmin', $options) && $options['hourmin'] !== ''
					&& array_key_exists('minutemin', $options) && $options['minutemin'] !== ''
					&& array_key_exists('secondmin', $options) && $options['secondmin'] !== ''
				) {
					$dtz = ini_get('date.timezone');
					if ($dtz === '') {
						$dtz = 'UTC';
					}
					date_default_timezone_set($dtz);
					$now = new DateTime();
					$y = $now->format('Y');
					$m = $now->format('m');
					$d = $now->format('d');
					$h = (int)$options['hourmin'];
					$mi = (int)$options['minutemin'];
					$s = (int)$options['secondmin'];
					$dmin = new DateTime($y . '-' . $m . '-' . $d . ' ' . $h . ':' . $mi . ':' . $s);
					$filters['tsmin'] = $dmin->getTimestamp();
				}
			}
			if (array_key_exists('datemax', $options) && $options['datemax'] !== '') {
				$hourmax = (array_key_exists('hourmax', $options) && $options['hourmax'] !== '')   ? (int)$options['hourmax'] : 23;
				$minutemax = (array_key_exists('minutemax', $options) && $options['minutemax'] !== '') ? (int)$options['minutemax'] : 59;
				$secondmax = (array_key_exists('secondmax', $options) && $options['secondmax'] !== '') ? (int)$options['secondmax'] : 59;
				$filters['tsmax'] = ((int)$options['datemax']) + (3600 * $hourmax) + (60 * $minutemax) + $secondmax;
			} else {
				if (array_key_exists('hourmax', $options) && $options['hourmax'] !== ''
					&& array_key_exists('minutemax', $options) && $options['minutemax'] !== ''
					&& array_key_exists('secondmax', $options) && $options['secondmax'] !== ''
				) {
					$dtz = ini_get('date.timezone');
					if ($dtz === '') {
						$dtz = 'UTC';
					}
					date_default_timezone_set($dtz);
					$now = new DateTime();
					$y = $now->format('Y');
					$m = $now->format('m');
					$d = $now->format('d');
					$h = (int)$options['hourmax'];
					$mi = (int)$options['minutemax'];
					$s = (int)$options['secondmax'];
					$dmax = new DateTime($y . '-' . $m . '-' . $d . ' ' . $h . ':' . $mi . ':' . $s);
					$filters['tsmax'] = $dmax->getTimestamp();
				}
			}
			date_default_timezone_set('UTC');
			$lastTS = new DateTime();
			$lastTS = $lastTS->getTimestamp();
			$lastTSset = false;
			if (array_key_exists('lastdays', $options) && $options['lastdays'] !== '') {
				$lastTS = $lastTS - (24 * 3600 * (int)$options['lastdays']);
				$lastTSset = true;
			}
			if (array_key_exists('lasthours', $options) && $options['lasthours'] !== '') {
				$lastTS = $lastTS - (3600 * (int)$options['lasthours']);
				$lastTSset = true;
			}
			if (array_key_exists('lastmins', $options) && $options['lastmins'] !== '') {
				$lastTS = $lastTS - (60 * (int)$options['lastmins']);
				$lastTSset = true;
			}
			if ($lastTSset && (!array_key_exists('tsmin', $filters) || $lastTS > $filters['tsmin'])) {
				$filters['tsmin'] = $lastTS;
			}
			foreach ([
				'elevationmin', 'elevationmax', 'accuracymin', 'accuracymax', 'satellitesmin', 'satellitesmax',
				'batterymin', 'batterymax', 'speedmax', 'speedmin', 'bearingmax', 'bearingmin', 'lastdays',
				'lasthours', 'lastmins',
			] as $k) {
				if (array_key_exists($k, $options) && $options[$k] !== '') {
					$filters[$k] = (int)$options[$k];
				}
			}
		}

		return $filters;
	}

	/**
	 * @param string $userId
	 * @return array|null
	 * @throws \Exception
	 */
	public function getCurrentFilters2(string $userId): ?array {
		$filters = null;
		$options = [];
		$keys = $this->config->getUserKeys($userId, Application::APP_ID);
		foreach ($keys as $key) {
			$value = $this->config->getUserValue($userId, Application::APP_ID, $key);
			$options[$key] = $value;
		}
		if (isset($options['applyfilters']) && $options['applyfilters'] === 'true') {
			$filters = [];
			$filters['timestamp'] = [];
			if (isset($options['datemin']) && $options['datemin'] !== '') {
				$hourmin = (isset($options['hourmin']) && $options['hourmin'] !== '') ? (int)$options['hourmin'] : 0;
				$minutemin = (isset($options['minutemin']) && $options['minutemin'] !== '') ? (int)$options['minutemin'] : 0;
				$secondmin = (isset($options['secondmin']) && $options['secondmin'] !== '') ? (int)$options['secondmin'] : 0;
				$filters['timestamp']['min'] = ((int)$options['datemin']) + (3600 * $hourmin) + (60 * $minutemin) + $secondmin;
			} else {
				if (isset($options['hourmin']) && $options['hourmin'] !== ''
					&& isset($options['minutemin']) && $options['minutemin'] !== ''
					&& isset($options['secondmin']) && $options['secondmin'] !== ''
				) {
					$dtz = ini_get('date.timezone');
					if ($dtz === '') {
						$dtz = 'UTC';
					}
					date_default_timezone_set($dtz);
					$now = new DateTime();
					$y = $now->format('Y');
					$m = $now->format('m');
					$d = $now->format('d');
					$h = (int)$options['hourmin'];
					$mi = (int)$options['minutemin'];
					$s = (int)$options['secondmin'];
					$dmin = new DateTime($y . '-' . $m . '-' . $d . ' ' . $h . ':' . $mi . ':' . $s);
					$filters['timestamp']['min'] = $dmin->getTimestamp();
				}
			}
			if (isset($options['datemax']) && $options['datemax'] !== '') {
				$hourmax = (isset($options['hourmax']) && $options['hourmax'] !== '')   ? (int)$options['hourmax'] : 23;
				$minutemax = (isset($options['minutemax']) && $options['minutemax'] !== '') ? (int)$options['minutemax'] : 59;
				$secondmax = (isset($options['secondmax']) && $options['secondmax'] !== '') ? (int)$options['secondmax'] : 59;
				$filters['timestamp']['max'] = ((int)$options['datemax']) + (3600 * $hourmax) + (60 * $minutemax) + $secondmax;
			} else {
				if (isset($options['hourmax']) && $options['hourmax'] !== ''
					&& isset($options['minutemax']) && $options['minutemax'] !== ''
					&& isset($options['secondmax']) && $options['secondmax'] !== ''
				) {
					$dtz = ini_get('date.timezone');
					if ($dtz === '') {
						$dtz = 'UTC';
					}
					date_default_timezone_set($dtz);
					$now = new DateTime();
					$y = $now->format('Y');
					$m = $now->format('m');
					$d = $now->format('d');
					$h = (int)$options['hourmax'];
					$mi = (int)$options['minutemax'];
					$s = (int)$options['secondmax'];
					$dmax = new DateTime($y . '-' . $m . '-' . $d . ' ' . $h . ':' . $mi . ':' . $s);
					$filters['timestamp']['max'] = $dmax->getTimestamp();
				}
			}
			date_default_timezone_set('UTC');
			$lastTS = new DateTime();
			$lastTS = $lastTS->getTimestamp();
			$lastTSset = false;
			if (isset($options['lastdays']) && $options['lastdays'] !== '') {
				$lastTS = $lastTS - (24 * 3600 * (int)$options['lastdays']);
				$lastTSset = true;
			}
			if (isset($options['lasthours']) && $options['lasthours'] !== '') {
				$lastTS = $lastTS - (3600 * (int)$options['lasthours']);
				$lastTSset = true;
			}
			if (isset($options['lastmins']) && $options['lastmins'] !== '') {
				$lastTS = $lastTS - (60 * (int)$options['lastmins']);
				$lastTSset = true;
			}
			if ($lastTSset && (!isset($filters['timestamp']['min']) || $lastTS > $filters['timestamp']['min'])) {
				$filters['timestamp']['min'] = $lastTS;
			}
			foreach (['accuracy', 'satellites', 'speed', 'bearing'] as $k) {
				$minKey = $k . 'min';
				if (isset($options[$minKey]) && $options[$minKey] !== '') {
					$filters[$k]['min'] = (int)$options[$minKey];
				}
				$maxKey = $k . 'max';
				if (isset($options[$maxKey]) && $options[$maxKey] !== '') {
					$filters[$k]['max'] = (int)$options[$maxKey];
				}
			}
			if (isset($options['elevationmin']) && $options['elevationmin'] !== '') {
				$filters['altitude']['min'] = (int)$options['elevationmin'];
			}
			if (isset($options['elevationmax']) && $options['elevationmax'] !== '') {
				$filters['altitude']['max'] = (int)$options['elevationmax'];
			}
			if (isset($options['batterymin']) && $options['batterymin'] !== '') {
				$filters['batterylevel']['min'] = (int)$options['batterymin'];
			}
			if (isset($options['batterymax']) && $options['batterymax'] !== '') {
				$filters['batterylevel']['max'] = (int)$options['batterymax'];
			}
		}

		return $filters;
	}

	/**
	 * Get the point filters saved by the new UI.
	 * They are stored as flat settings (timestampmin, altitudemin, lastdays, ...)
	 * and returned in the nested format expected by the point DB queries.
	 * The last day/hour/min filters define a rolling min timestamp,
	 * computed from a fresh "now" each time this is called.
	 *
	 * @param string $userId
	 * @return array|null null when filters are disabled
	 */
	public function getCurrentFiltersNewUi(string $userId): ?array {
		$applyFilters = $this->config->getUserValue($userId, Application::APP_ID, 'applyfilters');
		if ($applyFilters !== 'true') {
			return null;
		}

		$filters = [];

		foreach (['timestamp', 'satellites'] as $key) {
			foreach (['min', 'max'] as $minMax) {
				$value = $this->config->getUserValue($userId, Application::APP_ID, $key . $minMax);
				if ($value !== '') {
					$filters[$key][$minMax] = (int)$value;
				}
			}
		}
		foreach (['altitude', 'accuracy', 'speed', 'bearing', 'batterylevel'] as $key) {
			foreach (['min', 'max'] as $minMax) {
				$value = $this->config->getUserValue($userId, Application::APP_ID, $key . $minMax);
				if ($value !== '') {
					$filters[$key][$minMax] = (float)$value;
				}
			}
		}

		$lastTS = time();
		$lastTSset = false;
		foreach (['lastdays' => 24 * 3600, 'lasthours' => 3600, 'lastmins' => 60] as $key => $unitSeconds) {
			$value = $this->config->getUserValue($userId, Application::APP_ID, $key);
			if ($value !== '') {
				$lastTS -= $unitSeconds * (int)$value;
				$lastTSset = true;
			}
		}
		if ($lastTSset && (!isset($filters['timestamp']['min']) || $lastTS > $filters['timestamp']['min'])) {
			$filters['timestamp']['min'] = $lastTS;
		}

		return $filters;
	}

	/**
	 * Escape a value written inside the generated GPX document.
	 * Device names and user agents come from the logging endpoints and are
	 * free-form, they must not be able to alter the XML structure.
	 */
	private function escapeXml(string $value): string {
		return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
	}

	/**
	 * @param string $name
	 * @param int $nbdev
	 * @return string
	 */
	private function generateGpxHeader(string $name, int $nbdev = 0): string {
		date_default_timezone_set('UTC');
		$dt = new DateTime();
		$date = $dt->format('Y-m-d\TH:i:s\Z');
		$gpxText = '<?xml version="1.0" encoding="UTF-8" standalone="no" ?>' . "\n";
		$gpxText .= '<gpx xmlns="http://www.topografix.com/GPX/1/1"'
			. ' xmlns:gpxx="http://www.garmin.com/xmlschemas/GpxExtensions/v3"'
			. ' xmlns:wptx1="http://www.garmin.com/xmlschemas/WaypointExtension/v1"'
			. ' xmlns:gpxtpx="http://www.garmin.com/xmlschemas/TrackPointExtension/v1"'
			. ' creator="PhoneTrack Nextcloud app '
			. $this->appVersion . '" version="1.1"'
			. ' xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"'
			. ' xsi:schemaLocation="http://www.topografix.com/GPX/1/1'
			. ' http://www.topografix.com/GPX/1/1/gpx.xsd'
			. ' http://www.garmin.com/xmlschemas/GpxExtensions/v3'
			. ' http://www8.garmin.com/xmlschemas/GpxExtensionsv3.xsd'
			. ' http://www.garmin.com/xmlschemas/WaypointExtension/v1'
			. ' http://www8.garmin.com/xmlschemas/WaypointExtensionv1.xsd'
			. ' http://www.garmin.com/xmlschemas/TrackPointExtension/v1'
			. ' http://www.garmin.com/xmlschemas/TrackPointExtensionv1.xsd">' . "\n";
		$gpxText .= '<metadata>' . "\n" . ' <time>' . $date . '</time>' . "\n";
		$gpxText .= ' <name>' . $this->escapeXml($name) . '</name>' . "\n";
		if ($nbdev > 0) {
			$gpxText .= ' <desc>' . $nbdev . ' device' . ($nbdev > 1 ? 's' : '') . '</desc>' . "\n";
		}
		$gpxText .= '</metadata>' . "\n";
		return $gpxText;
	}

	/**
	 * @param int $deviceId
	 * @param string $deviceName
	 * @param array|null $filters
	 * @param int $nbPoints
	 * @return \Generator
	 * @throws Exception
	 */
	private function getDeviceAsGpxTrk(int $deviceId, string $deviceName, ?array $filters, int $nbPoints): \Generator {
		$gpxText = '<trk>' . "\n" . ' <name>' . $this->escapeXml($deviceName) . '</name>' . "\n";
		$gpxText .= ' <trkseg>' . "\n";
		yield $gpxText;

		$chunkSize = 10000;
		$pointIndex = 0;

		while ($pointIndex < $nbPoints) {

			$points = $this->deviceMapper->getDevicePoints($deviceId, $filters, $chunkSize, $pointIndex);

			foreach ($points as $point) {
				$gpxText = '';
				$epoch = $point['timestamp'];
				$date = '';
				if (is_numeric($epoch)) {
					$epoch = (int)$epoch;
					$dt = new DateTime('@' . $epoch);
					$date = $dt->format('Y-m-d\TH:i:s\Z');
				}
				$lat = $point['lat'];
				$lon = $point['lon'];
				$alt = $point['altitude'];
				$acc = $point['accuracy'];
				$bat = $point['batterylevel'];
				$ua = $point['useragent'];
				$sat = $point['satellites'];
				$speed = $point['speed'];
				$bearing = $point['bearing'];

				$gpxExtension = '';
				$gpxText .= '  <trkpt lat="' . $lat . '" lon="' . $lon . '">' . "\n";
				$gpxText .= '   <time>' . $date . '</time>' . "\n";
				if (is_numeric($alt)) {
					$gpxText .= '   <ele>' . sprintf('%.2f', floatval($alt)) . '</ele>' . "\n";
				}
				if (is_numeric($speed) && floatval($speed) >= 0) {
					$gpxExtension .= '     <speed>' . sprintf('%.3f', floatval($speed)) . '</speed>' . "\n";
				}
				if (is_numeric($bearing) && floatval($bearing) >= 0 && floatval($bearing) <= 360) {
					$gpxExtension .= '     <course>' . sprintf('%.3f', floatval($bearing)) . '</course>' . "\n";
				}
				if (is_numeric($sat) && intval($sat) >= 0) {
					$gpxText .= '   <sat>' . intval($sat) . '</sat>' . "\n";
				}
				if (is_numeric($acc) && intval($acc) >= 0) {
					$gpxExtension .= '     <accuracy>' . sprintf('%.2f', floatval($acc)) . '</accuracy>' . "\n";
				}
				if (is_numeric($bat) && intval($bat) >= 0) {
					$gpxExtension .= '     <batterylevel>' . sprintf('%.2f', floatval($bat)) . '</batterylevel>' . "\n";
				}
				if ($ua !== '') {
					$gpxExtension .= '     <useragent>' . $this->escapeXml($ua) . '</useragent>' . "\n";
				}
				if ($gpxExtension !== '') {
					$gpxText .= '   <extensions>' . "\n" . $gpxExtension;
					$gpxText .= '   </extensions>' . "\n";
				}
				$gpxText .= '  </trkpt>' . "\n";
				yield $gpxText;
			}
			$pointIndex = $pointIndex + $chunkSize;
			//$this->logger->info('EXPORT MEM USAGE '.memory_get_usage(), ['app' => $this->appName]);
		}
		$gpxText = ' </trkseg>' . "\n";
		$gpxText .= '</trk>' . "\n";
		yield $gpxText;

		return [];
	}

	/**
	 * with whom is this session shared ?
	 */
	public function getUserShares(string $sessionId): array {
		$ncUserList = $this->getUserList();
		$sharesToDelete = [];
		$sharedWith = [];
		$sqlchk = '
			SELECT username
			FROM *PREFIX*phonetrack_shares
			WHERE session_token=' . $this->db_quote_escape_string($sessionId) . ' ;';
		$req = $this->db->prepare($sqlchk);
		$res = $req->execute();
		while ($row = $res->fetch()) {
			$userId = $row['username'];
			if (array_key_exists($userId, $ncUserList)) {
				$userName = $ncUserList[$userId];
				$sharedWith[$userId] = $userName;
			} else {
				$sharesToDelete[] = $userId;
			}
		}
		$res->closeCursor();

		// delete useless shares (with unexisting users)
		foreach ($sharesToDelete as $uid) {
			$sqlDel = '
				DELETE FROM *PREFIX*phonetrack_shares
				WHERE session_token=' . $this->db_quote_escape_string($sessionId) . '
					AND username=' . $this->db_quote_escape_string($uid) . ' ;';
			$req = $this->db->prepare($sqlDel);
			$res = $req->execute();
			$res->closeCursor();
		}

		return $sharedWith;
	}

	public function getReservedNames(string $token): array {
		$result = [];

		$qb = $this->db->getQueryBuilder();
		$qb->select('name', 'nametoken')
			->from('phonetrack_devices', 'd')
			->where(
				$qb->expr()->eq('session_token', $qb->createNamedParameter($token, IQueryBuilder::PARAM_STR))
			);
		$req = $qb->executeQuery();
		while ($row = $req->fetch()) {
			$dbdevicename = $row['name'];
			$dbnametoken = $row['nametoken'];
			if ($dbnametoken !== '' && $dbnametoken !== null) {
				$result[] = [
					'token' => $dbnametoken,
					'name' => $dbdevicename,
				];
			}
		}
		$req->closeCursor();

		return $result;
	}

	/**
	 * get the public shares for a session
	 */
	public function getPublicShares(string $sessionId): array {
		$shares = [];
		$sqlGet = '
			SELECT *
			FROM *PREFIX*phonetrack_pubshares
			WHERE session_token=' . $this->db_quote_escape_string($sessionId) . ' ;';
		$req = $this->db->prepare($sqlGet);
		$res = $req->execute();
		while ($row = $res->fetch()) {
			$shares[] = [
				'token' => $row['sharetoken'],
				'filters' => $row['filters'],
				'devicename' => $row['devicename'],
				'lastposonly' => $row['lastposonly'],
				'geofencify' => $row['geofencify'],
			];
		}
		$res->closeCursor();

		return $shares;
	}

	public function getDevices(string $sessionToken): array {
		$devices = [];
		$sqlGet = '
			SELECT id, name, alias, color, nametoken, shape
			FROM *PREFIX*phonetrack_devices
			WHERE session_token=' . $this->db_quote_escape_string($sessionToken) . '
			ORDER BY LOWER(name) ASC ;';
		$req = $this->db->prepare($sqlGet);
		$res = $req->execute();
		while ($row = $res->fetch()) {
			$dbId = $row['id'];
			$dbName = $row['name'];
			$dbAlias = $row['alias'];
			$dbColor = $row['color'];
			$dbNameToken = $row['nametoken'];
			$dbShape = $row['shape'];
			$geofences = $this->getGeofences($dbId);
			$proxims = $this->getProxims($dbId);
			$oneDev = [$dbId, $dbName, $dbAlias, $dbColor, $dbNameToken, $geofences, $proxims, $dbShape];
			$devices[] = $oneDev;
		}
		$res->closeCursor();

		return $devices;
	}

	public function getUserList(?string $currentUserId = null): array {
		$userNames = [];
		try {
			foreach ($this->userManager->search('') as $u) {
				if ($currentUserId === null || $u->getUID() !== $currentUserId) {
					$userNames[$u->getUID()] = $u->getDisplayName();
				}
			}
		} catch (\Throwable $t) {
		}
		return $userNames;
	}

	public function getGeofences(int $deviceId): array {
		$geofences = [];
		$sqlfences = '
			SELECT id, name, latmin, latmax, lonmin,
				   lonmax, urlenter, urlleave,
				   urlenterpost, urlleavepost,
				   sendemail, emailaddr, sendnotif
			FROM *PREFIX*phonetrack_geofences
			WHERE deviceid=' . $this->db_quote_escape_string($deviceId) . ' ;';
		$req = $this->db->prepare($sqlfences);
		$res = $req->execute();
		while ($row = $res->fetch()) {
			$fence = [];
			foreach ($row as $k => $v) {
				$fence[$k] = $v;
			}
			$geofences[] = $fence;
		}
		$res->closeCursor();
		return $geofences;
	}

	public function getProxims(int $deviceId): array {
		$proxims = [];
		$sqlproxims = '
			SELECT *PREFIX*phonetrack_proxims.id AS id, deviceid2, lowlimit, highlimit,
				urlclose, urlfar,
				urlclosepost, urlfarpost,
				sendemail, emailaddr, sendnotif,
				*PREFIX*phonetrack_devices.name AS dname2,
				*PREFIX*phonetrack_sessions.name AS sname2
			FROM *PREFIX*phonetrack_proxims
			INNER JOIN *PREFIX*phonetrack_devices ON deviceid2=*PREFIX*phonetrack_devices.id
			INNER JOIN *PREFIX*phonetrack_sessions ON *PREFIX*phonetrack_devices.session_token=*PREFIX*phonetrack_sessions.token
			WHERE deviceid1=' . $this->db_quote_escape_string($deviceId) . ' ;';
		$req = $this->db->prepare($sqlproxims);
		$res = $req->execute();
		while ($row = $res->fetch()) {
			$proxim = [];
			foreach ($row as $k => $v) {
				$proxim[$k] = $v;
			}
			$proxims[] = $proxim;
		}
		$res->closeCursor();
		return $proxims;
	}

	public function serializeSession(Session $session, bool $isForPublicPage = false): array {
		$json = $session->jsonSerialize();
		if ($isForPublicPage) {
			unset($json['publicviewtoken']);
			unset($json['token']);
			unset($json['user']);
		} else {
			$json['shares'] = $this->getSessionShares($session->getToken());
			$json['public_shares'] = $this->publicShareMapper->findBySessionId($session->getId());
		}
		$json['devices'] = [];
		$devices = $this->deviceMapper->findBySessionId($session->getId());
		foreach ($devices as $device) {
			$jsonDevice = $device->jsonSerialize();

			if ($isForPublicPage) {
				unset($jsonDevice['session_id']);
				unset($jsonDevice['nametoken']);
			}
			unset($jsonDevice['session_token']);

			// geofences and proximity alerts are not sent to public visitors,
			// they only contain alert settings like webhook URLs and email addresses
			if (!$isForPublicPage) {
				// geofences
				$geofences = $this->geofenceMapper->findByDeviceId($device->getId());
				$jsonDevice['geofences'] = [];
				foreach ($geofences as $geofence) {
					$jsonDevice['geofences'][$geofence->getId()] = $geofence->jsonSerialize();
				}
				if (empty($jsonDevice['geofences'])) {
					$jsonDevice['geofences'] = new stdClass();
				}

				// proximity alerts
				$proxims = $this->proximMapper->findByDeviceId1($device->getId());
				$jsonDevice['proxims'] = [];
				foreach ($proxims as $proxim) {
					$jsonDevice['proxims'][$proxim->getId()] = $proxim->jsonSerialize();
				}
				if (empty($jsonDevice['proxims'])) {
					$jsonDevice['proxims'] = new stdClass();
				}
			}

			// points
			$jsonDevice['points'] = [];

			$json['devices'][$device->getId()] = $jsonDevice;
		}
		if (empty($json['devices'])) {
			$json['devices'] = new stdClass();
		}
		return $json;
	}

	public function getSessions2(string $userId): array {
		$sessions = $this->sessionMapper->findByUser($userId);
		$sessions = array_map(function (Session $session) {
			return $this->serializeSession($session);
		}, $sessions);

		// sessions shared with current user
		$sessionTokenToShareToken = [];
		$qb = $this->db->getQueryBuilder();
		$qb->select('session_token', 'sharetoken')
			->from('phonetrack_shares')
			->where(
				$qb->expr()->eq('username', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR))
			);
		$req = $qb->executeQuery();
		while ($row = $req->fetch()) {
			$sessionTokenToShareToken[$row['session_token']] = $row['sharetoken'];
		}
		$req->closeCursor();

		$sharedSessions = $this->sessionMapper->getSessionsByToken(array_keys($sessionTokenToShareToken));
		$sharedSessions = array_map(function (Session $session) use ($sessionTokenToShareToken) {
			$json = $this->serializeSession($session);
			$json['token'] = $sessionTokenToShareToken[$json['token']];
			unset($json['shares']);
			// a sharee only gets view access: no public view token, no public
			// share tokens, no device name token and no alert configuration
			unset($json['publicviewtoken'], $json['public_shares']);
			if (is_array($json['devices'])) {
				foreach ($json['devices'] as $deviceId => $device) {
					unset($json['devices'][$deviceId]['nametoken']);
					$json['devices'][$deviceId]['geofences'] = new stdClass();
					$json['devices'][$deviceId]['proxims'] = new stdClass();
				}
			}
			return $json;
		}, $sharedSessions);

		return array_merge($sessions, $sharedSessions);
	}

	private function getSessionShares(string $sessionToken): array {
		$userIdToName = [];
		$jsonShares = [];

		$shares = $this->shareMapper->findBySessionToken($sessionToken);
		foreach ($shares as $share) {
			if (array_key_exists($share->getUsername(), $userIdToName)) {
				$name = $userIdToName[$share->getUsername()];
			} else {
				$user = $this->userManager->get($share->getUsername());
				if ($user !== null) {
					$userIdToName[$user->getUID()] = $user->getDisplayName();
					$name = $user->getDisplayName();
				} else {
					$this->shareMapper->delete($share);
					continue;
				}
			}
			$jsonShare = $share->jsonSerialize();
			$jsonShare['display_name'] = $name;
			$jsonShare['type'] = 'u';
			$jsonShares[] = $jsonShare;
		}

		return $jsonShares;
	}

	public function getDevicePointsCombined(
		int $deviceId, ?int $minTimestamp = null, ?int $maxTimestamp = null, int $maxPoints = 1000,
		?int $minSatellites = null, ?int $maxSatellites = null,
		?int $minAltitude = null, ?int $maxAltitude = null,
		?int $minAccuracy = null, ?int $maxAccuracy = null,
		?int $minBatteryLevel = null, ?int $maxBatteryLevel = null,
		?int $minSpeed = null, ?int $maxSpeed = null,
		?int $minBearing = null, ?int $maxBearing = null,
		?int $recentMaxTimestamp = null, ?int $oldMinTimestamp = null,
	): array {
		$points = [
			'before' => [],
			'after' => [],
		];
		// get recent points in priority
		if ($minTimestamp !== null) {
			$points['after'] = $this->pointMapper->getDevicePoints(
				$deviceId, $minTimestamp, $recentMaxTimestamp, $maxPoints,
				$minSatellites, $maxSatellites,
				$minAltitude, $maxAltitude,
				$minAccuracy, $maxAccuracy,
				$minBatteryLevel, $maxBatteryLevel,
				$minSpeed, $maxSpeed,
				$minBearing, $maxBearing,
			);
		}
		if ($maxTimestamp !== null) {
			// get maxPoints - the number of recent points
			$remaining = $maxPoints - count($points['after']);
			if ($remaining > 0) {
				$points['before'] = $this->pointMapper->getDevicePoints(
					$deviceId, $oldMinTimestamp, $maxTimestamp, $remaining,
					$minSatellites, $maxSatellites,
					$minAltitude, $maxAltitude,
					$minAccuracy, $maxAccuracy,
					$minBatteryLevel, $maxBatteryLevel,
					$minSpeed, $maxSpeed,
					$minBearing, $maxBearing,
				);
			}
		}
		return $points;
	}

	/**
	 * Replace each point by the center of the nearest geofence containing it.
	 * Points outside every geofence of the device are dropped.
	 * @param Point[] $points
	 * @return Point[]
	 */
	public function geofencifyPoints(int $deviceId, array $points): array {
		$geofences = $this->geofenceMapper->findByDeviceId($deviceId);
		if (empty($geofences)) {
			return [];
		}
		$result = [];
		foreach ($points as $point) {
			$lat = $point->getLat();
			$lon = $point->getLon();
			$nearest = null;
			$nearestDist = null;
			foreach ($geofences as $geofence) {
				if ($lat >= $geofence->getLatmin()
					&& $lat <= $geofence->getLatmax()
					&& $lon >= $geofence->getLonmin()
					&& $lon <= $geofence->getLonmax()) {
					$dist = ToolsService::distance(
						($geofence->getLatmin() + $geofence->getLatmax()) / 2,
						($geofence->getLonmin() + $geofence->getLonmax()) / 2,
						$lat, $lon,
					);
					if ($nearest === null || $dist < $nearestDist) {
						$nearest = $geofence;
						$nearestDist = $dist;
					}
				}
			}
			if ($nearest !== null) {
				$point->setLat(($nearest->getLatmin() + $nearest->getLatmax()) / 2);
				$point->setLon(($nearest->getLonmin() + $nearest->getLonmax()) / 2);
				$point->setAccuracy(null);
				$point->setSatellites(null);
				$point->setAltitude(null);
				$point->setBatterylevel(null);
				$point->setSpeed(null);
				$point->setBearing(null);
				$result[] = $point;
			}
		}
		return $result;
	}

	public function createSession(string $userId, string $name): Session {
		// check if session name is not already used
		try {
			$session = $this->sessionMapper->getUserSessionByName($userId, $name);
			throw new \Exception('already_exists');
		} catch (DoesNotExistException $e) {
		}

		// determine token
		$token = $this->generateToken();
		$publicViewToken = $this->generateToken();

		return $this->sessionMapper->createSession($userId, $name, $token, $publicViewToken, false);
	}

	/**
	 * Replace the logging token of a session with a new random one.
	 * The token is stored in the device, user share and public share rows,
	 * so those references are updated in the same transaction.
	 */
	public function rotateSessionToken(int $sessionId, string $userId): Session {
		$session = $this->sessionMapper->getUserSessionById($userId, $sessionId);
		$session->setToken($this->generateToken());
		try {
			$this->db->beginTransaction();
			$session = $this->sessionMapper->update($session);
			$this->sessionMapper->updateDependentSessionTokens($session->getId(), $session->getToken());
			$this->db->commit();
		} catch (\Exception|\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}
		return $session;
	}

	public function rotatePublicViewToken(int $sessionId, string $userId): Session {
		$session = $this->sessionMapper->getUserSessionById($userId, $sessionId);
		$session->setPublicviewtoken($this->generateToken());
		return $this->sessionMapper->update($session);
	}

	public function rotateDeviceToken(int $sessionId, int $deviceId, string $userId): Device {
		$this->sessionMapper->getUserSessionById($userId, $sessionId);
		$device = $this->deviceMapper->getBySessionIdAndDeviceId($sessionId, $deviceId);
		$device->setNametoken($this->generateToken());
		return $this->deviceMapper->update($device);
	}

	public function rotatePublicShareToken(int $sessionId, int $pubShareId, string $userId): PublicShare {
		$session = $this->sessionMapper->getUserSessionById($userId, $sessionId);
		$publicShare = $this->publicShareMapper->findByIdAndSessionToken($pubShareId, $session->getToken());
		$publicShare->setSharetoken($this->generateToken());
		return $this->publicShareMapper->update($publicShare);
	}

	public function rotateShareToken(int $sessionId, int $shareId, string $userId): Share {
		$session = $this->sessionMapper->getUserSessionById($userId, $sessionId);
		$share = $this->shareMapper->findByIdAndSessionToken($shareId, $session->getToken());
		$share->setSharetoken($this->generateToken());
		return $this->shareMapper->update($share);
	}

	public function importSession(string $userId, string $path): Session {
		$userFolder = $this->root->getUserFolder($userId);
		$cleanPath = str_replace(['../', '..\\'], '', $path);

		if (!$userFolder->nodeExists($cleanPath)) {
			throw new \Exception('file_not_found');
		}
		$file = $userFolder->get($cleanPath);
		if (!($file instanceof File) || !$file->isReadable()) {
			throw new \Exception('file_not_readable');
		}
		if (str_ends_with($file->getName(), '.gpx') || str_ends_with($file->getName(), '.GPX')) {
			$sessionName = str_replace(['.gpx', '.GPX'], '', $file->getName());
			$this->db->beginTransaction();
			try {
				$session = $this->createSession($userId, $sessionName);
				$this->importGpxService->importGpx($file, $session->getId(), $session->getToken());
				$this->db->commit();
			} catch (\Exception|\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		} else {
			throw new \Exception('invalid_format');
		}
		/*
		} elseif (str_ends_with($file->getName(), '.kml') || str_ends_with($file->getName(), '.KML')) {
			$sessionName = str_replace(['.kml', '.KML'], '', $file->getName());
			$session = $this->createSession($userId, $sessionName);
			$this->readKmlImportPoints($file, $session->getId());
		} elseif (str_ends_with($file->getName(), '.json') || str_ends_with($file->getName(), '.JSON')) {
			$sessionName = str_replace(['.json', '.JSON'], '', $file->getName());
			$session = $this->createSession($userId, $sessionName);
			$this->readJsonImportPoints($file, $session->getId());
		} else {
			throw new \Exception('invalid_format');
		}
		*/

		return $session;
	}

	public function deleteSession(Session $session): void {
		$devices = $this->deviceMapper->findBySessionId($session->getId());
		foreach ($devices as $device) {
			$deviceId = $device->getId();
			$this->pointMapper->deleteByDeviceId($deviceId);
			$this->geofenceMapper->deleteByDeviceId($deviceId);
			$this->proximMapper->deleteByDeviceId($deviceId);
			$this->deviceMapper->delete($device);
		}
		$this->sessionMapper->deleteSession($session->getUser(), $session->getId());
	}

	public function cleanupUser(string $userId): void {
		$sessions = $this->sessionMapper->findByUser($userId);
		foreach ($sessions as $session) {
			$this->deleteSession($session);
		}
	}
}
