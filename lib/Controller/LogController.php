<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Controller;

use DateTime;
use DateTimeZone;
use Exception;
use OCA\PhoneTrack\Activity\ActivityManager;
use OCA\PhoneTrack\AppInfo\Application;
use OCA\PhoneTrack\Db\Device;
use OCA\PhoneTrack\Db\DeviceMapper;
use OCA\PhoneTrack\Db\Geofence;
use OCA\PhoneTrack\Db\GeofenceMapper;
use OCA\PhoneTrack\Db\Point;
use OCA\PhoneTrack\Db\PointMapper;
use OCA\PhoneTrack\Db\Proxim;
use OCA\PhoneTrack\Db\ProximMapper;
use OCA\PhoneTrack\Db\SessionMapper;
use OCA\PhoneTrack\Db\ShareMapper;
use OCA\PhoneTrack\Service\ToolsService;
use OCA\PhoneTrack\Service\UnitsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Notification\IAction;
use OCP\Notification\IManager;
use Psr\Log\LoggerInterface;
use Throwable;

class LogController extends Controller {

	private const DEFAULT_DEVICE_NAMES = ['yourname', 'devicename', 'name'];
	public const LOG_OWNTRACKS = 'Owntracks';

	public function __construct(
		string $AppName,
		IRequest $request,
		private IConfig $config,
		private IAppConfig $appConfig,
		private IManager $notificationManager,
		private IUserManager $userManager,
		private IL10N $l10n,
		private LoggerInterface $logger,
		private ActivityManager $activityManager,
		private SessionMapper $sessionMapper,
		private DeviceMapper $deviceMapper,
		private PointMapper $pointMapper,
		private ProximMapper $proximMapper,
		private GeofenceMapper $geofenceMapper,
		private ShareMapper $shareMapper,
		private UnitsService $unitsService,
		private IDBConnection $db,
		private IMailer $mailer,
		private IURLGenerator $url,
		private ?string $userId,
	) {
		parent::__construct($AppName, $request);
	}

	/**
	 * if deviceName is not set to a default value, we take it
	 */
	private function chooseDeviceName(?string $deviceName, ?string $tid = null): string {
		if ((!in_array($deviceName, self::DEFAULT_DEVICE_NAMES))
			&& $deviceName !== ''
			&& (!is_null($deviceName))
		) {
			$dname = $deviceName;
		} elseif ($tid !== '' && !is_null($tid)) {
			$dname = $tid;
		} else {
			$dname = 'unknown';
		}
		return $dname;
	}

	/**
	 * OwnTracks identifies the friends of an HTTP response by their topic and displays their tracker ID (tid).
	 * We don't store the tid sent by the devices, so both are derived from the device name.
	 * The tid used to be the last 2 chars of the name token, which is null for most devices: every friend got
	 * the same tid and no topic, so OwnTracks merged them into one contact or did not show them at all.
	 *
	 * @return array{0: string, 1: string} [tid, topic]
	 */
	private static function getOwntracksFriendIds(string $deviceName, ?string $nameToken): array {
		$alnum = preg_replace('/[^A-Za-z0-9]/', '', $deviceName) ?? '';
		$tid = $alnum !== '' ? strtoupper(substr($alnum, 0, 2)) : substr($nameToken ?? 'ab', -2);
		// '/', '+' and '#' have a meaning in (MQTT) topics
		$topicName = preg_replace('/[\/+#\s]/', '_', $deviceName) ?? '';
		return [$tid, 'owntracks/phonetrack/' . ($topicName !== '' ? $topicName : $tid)];
	}

	private function checkProxims(float $lat, float $lon, int $deviceId, string $userid, string $deviceName, string $sessionName, string $sessionToken): void {
		try {
			$lastPoint = $this->pointMapper->getLastDevicePoint($deviceId);
		} catch (DoesNotExistException) {
			return;
		}
		$proxims = $this->proximMapper->findByDeviceId($deviceId);
		foreach ($proxims as $proxim) {
			$this->checkProxim($lat, $lon, $deviceId, $proxim, $userid, $lastPoint, $deviceName, $sessionToken);
		}
	}

	private function checkProxim(
		float $newLat, float $newLon, int $movingDeviceId, Proxim $proxim, string $userid,
		Point $lastPoint, string $movingDeviceName, string $sessionToken,
	): void {
		$emailaddr = $proxim->getEmailaddr();
		if ($emailaddr === null) {
			$emailaddr = '';
		}
		$proximId = $proxim->getId();

		// get the deviceid of other device
		if ($movingDeviceId === $proxim->getDeviceid1()) {
			$otherDeviceId = $proxim->getDeviceid2();
		} else {
			$otherDeviceId = $proxim->getDeviceid1();
		}

		// get coords of other device
		try {
			$lastOtherPoint = $this->pointMapper->getLastDevicePoint($otherDeviceId);
		} catch (DoesNotExistException) {
			return;
		}
		$latOther = $lastOtherPoint->getLat();
		$lonOther = $lastOtherPoint->getLon();

		$otherDevice = $this->deviceMapper->find($otherDeviceId);

		// previous coords of observed device
		$prevLat = $lastPoint->getLat();
		$prevLon = $lastPoint->getLon();
		$prevDist = ToolsService::distance($prevLat, $prevLon, $latOther, $lonOther);
		$currDist = ToolsService::distance($newLat, $newLon, $latOther, $lonOther);

		// if distance was not close and is now close
		if ($proxim->getLowlimit() !== 0 && $prevDist >= $proxim->getLowlimit() && $currDist < $proxim->getLowlimit()) {
			// devices are now close !

			// if the observed device is 'deviceid2', then we might have the wrong userId
			if ($movingDeviceId === $proxim->getDeviceid2()) {
				$userid = $this->deviceMapper->getSessionOwnerOfDevice($proxim->getDeviceid1());
			}
			$dev1name = $movingDeviceName;
			$dev2name = $otherDevice->getName();
			$dev2alias = $otherDevice->getAlias();
			if (!empty($dev2alias)) {
				$dev2name = $dev2alias . ' (' . $dev2name . ')';
			}

			// activity
			$deviceObj = $this->deviceMapper->find($movingDeviceId);
			$this->activityManager->triggerEvent(
				ActivityManager::PHONETRACK_OBJECT_DEVICE,
				$deviceObj,
				ActivityManager::SUBJECT_PROXIMITY_CLOSE,
				[
					'device2' => ['id' => $otherDeviceId],
					'meters' => [
						'id' => 0,
						'name' => $proxim->getLowlimit(),
					],
				]
			);

			// NOTIFICATIONS
			if ($proxim->getSendnotif() !== 0) {
				$userIds = $this->shareMapper->getSessionSharedUserIdList($sessionToken);
				$userIds[] = $userid;

				try {
					foreach ($userIds as $aUserId) {
						$notification = $this->notificationManager->createNotification();

						$acceptAction = $notification->createAction();
						$acceptAction->setLabel('accept')
							->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'), IAction::TYPE_GET);

						$declineAction = $notification->createAction();
						$declineAction->setLabel('decline')
							->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'), IAction::TYPE_GET);

						$notification->setApp(Application::APP_ID)
							->setUser($aUserId)
							->setDateTime(new DateTime())
							->setObject('closeproxim', (string)$proximId)
							->setSubject('close_proxim', [$dev1name, $proxim->getLowlimit(), $dev2name])
							->addAction($acceptAction)
							->addAction($declineAction);

						$this->notificationManager->notify($notification);
					}
				} catch (Exception $e) {
					$this->logger->warning('Error sending PhoneTrack notification', ['exception' => $e]);
				}
			}

			if ($proxim->getSendemail() !== 0) {

				$user = $this->userManager->get($userid);
				$userEmail = $user->getEMailAddress();
				$mailFromA = $this->config->getSystemValue('mail_from_address', 'phonetrack');
				$mailFromD = $this->config->getSystemValue('mail_domain', 'nextcloud.your');

				// EMAIL
				$emailaddrArray = explode(',', $emailaddr);
				if (
					(count($emailaddrArray) === 1 && $emailaddrArray[0] === '')
					&& !empty($userEmail)
				) {
					$emailaddrArray[] = $userEmail;
				}

				if (!empty($mailFromA) && !empty($mailFromD)) {
					$mailfrom = $mailFromA . '@' . $mailFromD;

					foreach ($emailaddrArray as $addrTo) {
						if ($addrTo !== null && $addrTo !== '' && filter_var($addrTo, FILTER_VALIDATE_EMAIL)) {
							try {
								$message = $this->mailer->createMessage();
								$message->setSubject($this->l10n->t('PhoneTrack proximity alert (%s and %s)', [$dev1name, $dev2name]));
								$message->setFrom([$mailfrom => 'PhoneTrack']);
								$message->setTo([trim($addrTo) => '']);
								$message->setPlainBody(
									$this->l10n->t('PhoneTrack device "%s" is now closer than %s to "%s".', [
										$dev1name,
										$this->unitsService->formatDistance($proxim->getLowlimit(), $this->unitsService->getDistanceUnit($userid)),
										$dev2name
									])
								);
								$this->mailer->send($message);
							} catch (Exception $e) {
								$this->logger->warning('Error during PhoneTrack mail sending : ' . $e, ['app' => $this->appName]);
							}
						}
					}
				}
			}
			$urlclose = $proxim->getUrlclose() ?? '';
			if (str_starts_with($urlclose, 'http')) {
				set_error_handler(
					function ($severity, $message, $file, $line) {
						throw new Exception($message);
					}
				);
				// GET
				if ($proxim->getUrlclosepost() === 0) {
					try {
						$xml = file_get_contents($urlclose);
					} catch (Exception $e) {
						$this->logger->warning('Error during PhoneTrack proxim URL query', ['exception' => $e]);
					}
				} else {
					// POST
					try {
						$parts = parse_url($urlclose);
						/** @var array $data */
						parse_str($parts['query'] ?? '', $data);

						$url = ($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . ($parts['path'] ?? '');

						$options = [
							'http' => [
								'header' => "Content-type: application/x-www-form-urlencoded\r\n",
								'method' => 'POST',
								'content' => http_build_query($data),
							]
						];
						$context = stream_context_create($options);
						$result = file_get_contents($url, false, $context);
					} catch (Exception $e) {
						$this->logger->warning('Error during PhoneTrack proxim POST URL query', ['exception' => $e]);
					}
				}
				restore_error_handler();
			}
		} elseif ($proxim->getHighlimit() !== 0 && $prevDist <= $proxim->getHighlimit() && $currDist > $proxim->getHighlimit()) {
			// devices are now far !

			// if the observed device is 'deviceid2', then we might have the wrong userId
			if ($movingDeviceId === $proxim->getDeviceid2()) {
				$userid = $this->deviceMapper->getSessionOwnerOfDevice($proxim->getDeviceid1());
			}
			$dev1name = $movingDeviceName;
			$dev2name = $otherDevice->getName();
			$dev2alias = $otherDevice->getAlias();
			if (!empty($dev2alias)) {
				$dev2name = $dev2alias . ' (' . $dev2name . ')';
			}

			// activity
			$deviceObj = $this->deviceMapper->find($movingDeviceId);
			$this->activityManager->triggerEvent(
				ActivityManager::PHONETRACK_OBJECT_DEVICE,
				$deviceObj,
				ActivityManager::SUBJECT_PROXIMITY_FAR,
				[
					'device2' => ['id' => $otherDeviceId],
					'meters' => [
						'id' => 0,
						'name' => $proxim->getHighlimit(),
					],
				]
			);

			// NOTIFICATIONS
			if ($proxim->getSendnotif() !== 0) {
				$userIds = $this->shareMapper->getSessionSharedUserIdList($sessionToken);
				$userIds[] = $userid;

				try {
					foreach ($userIds as $aUserId) {
						$notification = $this->notificationManager->createNotification();

						$acceptAction = $notification->createAction();
						$acceptAction->setLabel('accept')
							->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'), IAction::TYPE_GET);

						$declineAction = $notification->createAction();
						$declineAction->setLabel('decline')
							->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'), IAction::TYPE_GET);

						$notification->setApp(Application::APP_ID)
							->setUser($aUserId)
							->setDateTime(new DateTime())
							->setObject('farproxim', (string)$proximId)
							->setSubject('far_proxim', [$dev1name, $proxim->getHighlimit(), $dev2name])
							->addAction($acceptAction)
							->addAction($declineAction);

						$this->notificationManager->notify($notification);
					}
				} catch (Exception $e) {
					$this->logger->warning('Error sending PhoneTrack notification', ['exception' => $e]);
				}
			}

			if ($proxim->getSendemail() !== 0) {

				$user = $this->userManager->get($userid);
				$userEmail = $user->getEMailAddress();
				$mailFromA = $this->config->getSystemValue('mail_from_address', 'phonetrack');
				$mailFromD = $this->config->getSystemValue('mail_domain', 'nextcloud.your');

				$emailaddrArray = explode(',', $emailaddr);
				if (
					(count($emailaddrArray) === 1 && $emailaddrArray[0] === '')
					&& !empty($userEmail)
				) {
					$emailaddrArray[] = $userEmail;
				}

				if (!empty($mailFromA) && !empty($mailFromD)) {
					$mailfrom = $mailFromA . '@' . $mailFromD;

					foreach ($emailaddrArray as $addrTo) {
						if ($addrTo !== null && $addrTo !== '' && filter_var($addrTo, FILTER_VALIDATE_EMAIL)) {
							try {
								$message = $this->mailer->createMessage();
								$message->setSubject($this->l10n->t('PhoneTrack proximity alert (%s and %s)', [$dev1name, $dev2name]));
								$message->setFrom([$mailfrom => 'PhoneTrack']);
								$message->setTo([trim($addrTo) => '']);
								$message->setPlainBody(
									$this->l10n->t('PhoneTrack device "%s" is now farther than %s from "%s".', [
										$dev1name,
										$this->unitsService->formatDistance($proxim->getHighlimit(), $this->unitsService->getDistanceUnit($userid)),
										$dev2name
									])
								);
								$this->mailer->send($message);
							} catch (Exception $e) {
								$this->logger->warning('Error during PhoneTrack mail sending', ['exception' => $e]);
							}
						}
					}
				}
			}
			$urlfar = $proxim->getUrlfar() ?? '';
			if (str_starts_with($urlfar, 'http')) {
				set_error_handler(
					function ($severity, $message, $file, $line) {
						throw new Exception($message);
					}
				);
				// GET
				if ($proxim->getUrlfarpost() === 0) {
					try {
						$xml = file_get_contents($urlfar);
					} catch (Exception $e) {
						$this->logger->warning('Error during PhoneTrack proxim URL query', ['exception' => $e]);
					}
				} else {
					// POST
					try {
						$parts = parse_url($urlfar);
						parse_str($parts['query'] ?? '', $data);

						$url = ($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . ($parts['path'] ?? '');

						$options = [
							'http' => [
								'header' => "Content-type: application/x-www-form-urlencoded\r\n",
								'method' => 'POST',
								'content' => http_build_query($data),
							]
						];
						$context = stream_context_create($options);
						$result = file_get_contents($url, false, $context);
					} catch (Exception $e) {
						$this->logger->warning('Error during PhoneTrack proxim POST URL query', ['exception' => $e]);
					}
				}
				restore_error_handler();
			}
		}
	}

	private function checkGeoFences(
		float $lat, float $lon, int $deviceId, string $userid, string $deviceName,
		string $sessionname, string $sessionToken,
	) {
		try {
			$lastPoint = $this->pointMapper->getLastDevicePoint($deviceId);
		} catch (DoesNotExistException) {
			return;
		}
		$fences = $this->geofenceMapper->findByDeviceId($deviceId);
		foreach ($fences as $fence) {
			$this->checkGeoGence($lat, $lon, $lastPoint, $deviceId, $fence, $userid, $deviceName, $sessionname, $sessionToken);
		}
	}

	private function checkGeoGence(
		float $lat, float $lon, Point $lastPoint, int $devid, Geofence $fence,
		string $userid, string $devicename, string $sessionname, string $sessionToken,
	) {
		$emailaddr = $fence->getEmailaddr();
		if ($emailaddr === null) {
			$emailaddr = '';
		}

		/*
		// first point of this device
		if ($lastPoint === null) {
			if (   $lat > $latmin
				&& $lat < $latmax
				&& $lon > $lonmin
				&& $lon < $lonmax
			) {
			}
		}
		*/

		$lastLat = $lastPoint->getLat();
		$lastLon = $lastPoint->getLon();

		// if previous point not in fence
		if (!($lastLat > $fence->getLatmin() && $lastLat < $fence->getLatmax() && $lastLon > $fence->getLonmin() && $lastLon < $fence->getLonmax())) {
			// and new point in fence
			if ($lat > $fence->getLatmin() && $lat < $fence->getLatmax() && $lon > $fence->getLonmin() && $lon < $fence->getLonmax()) {
				// device ENTERED the fence !
				$user = $this->userManager->get($userid);
				$userEmail = $user->getEMailAddress();
				$mailFromA = $this->config->getSystemValue('mail_from_address', 'phonetrack');
				$mailFromD = $this->config->getSystemValue('mail_domain', 'nextcloud.your');

				// activity
				$deviceObj = $this->deviceMapper->find($devid);
				$this->activityManager->triggerEvent(
					ActivityManager::PHONETRACK_OBJECT_DEVICE,
					$deviceObj,
					ActivityManager::SUBJECT_GEOFENCE_ENTER,
					[
						'geofence' => [
							'id' => $fence->getId(),
							'name' => $fence->getName(),
						],
					]
				);

				// NOTIFICATIONS
				if ($fence->getSendnotif() !== 0) {
					$userIds = $this->shareMapper->getSessionSharedUserIdList($sessionToken);
					$userIds[] = $userid;

					try {
						foreach ($userIds as $aUserId) {
							$notification = $this->notificationManager->createNotification();

							$acceptAction = $notification->createAction();
							$acceptAction->setLabel('accept')
								->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'), IAction::TYPE_GET);

							$declineAction = $notification->createAction();
							$declineAction->setLabel('decline')
								->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'), IAction::TYPE_GET);

							$notification->setApp(Application::APP_ID)
								->setUser($aUserId)
								->setDateTime(new DateTime())
								->setObject('entergeofence', (string)$fence->getId()) // $type and $id
								->setSubject('enter_geofence', [$sessionname, $devicename, $fence->getName()])
								->addAction($acceptAction)
								->addAction($declineAction);

							$this->notificationManager->notify($notification);
						}
					} catch (Exception $e) {
						$this->logger->warning('Error sending PhoneTrack notification', ['exception' => $e]);
					}
				}

				// EMAIL
				if ($fence->getSendemail() !== 0) {
					$emailAddrArray = explode(',', $emailaddr);
					if (
						(count($emailAddrArray) === 1 && $emailAddrArray[0] === '')
						&& !empty($userEmail)
					) {
						$emailAddrArray[] = $userEmail;
					}
					if (!empty($mailFromA) && !empty($mailFromD)) {
						$mailFrom = $mailFromA . '@' . $mailFromD;

						foreach ($emailAddrArray as $addrTo) {
							if ($addrTo !== null && $addrTo !== '' && filter_var($addrTo, FILTER_VALIDATE_EMAIL)) {
								try {
									$message = $this->mailer->createMessage();
									$message->setSubject($this->l10n->t('Geofencing alert'));
									$message->setFrom([$mailFrom => 'PhoneTrack']);
									$message->setTo([trim($addrTo) => '']);
									$message->setPlainBody(
										$this->l10n->t('In PhoneTrack session "%s", device "%s" has entered geofence "%s".', [
											$sessionname,
											$devicename,
											$fence->getName(),
										])
									);
									$this->mailer->send($message);
								} catch (Exception $e) {
									$this->logger->warning('Error during PhoneTrack mail sending', ['exception' => $e]);
								}
							}
						}
					}
				}
				// Handle fence enter webhook (if defined)
				$urlenter = $fence->getUrlenter() ?? '';
				if (str_starts_with($urlenter, 'http')) {
					// GET
					$urlenter = str_replace(['%loc'], sprintf('%f:%f', $lat, $lon), $urlenter);
					set_error_handler(
						function ($severity, $message, $file, $line) {
							throw new Exception($message);
						}
					);
					if ($fence->getUrlenterpost() === 0) {
						try {
							$xml = file_get_contents($urlenter);
						} catch (Exception $e) {
							$this->logger->warning('Error during PhoneTrack geofence URL query', ['exception' => $e]);
						}
					} else {
						// POST
						try {
							$parts = parse_url($urlenter);
							/** @var array $data */
							parse_str($parts['query'] ?? '', $data);

							$url = ($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . ($parts['path'] ?? '');

							$options = [
								'http' => [
									'header' => "Content-type: application/x-www-form-urlencoded\r\n",
									'method' => 'POST',
									'content' => http_build_query($data)
								]
							];
							$context = stream_context_create($options);
							$result = file_get_contents($url, false, $context);
						} catch (Exception $e) {
							$this->logger->warning('Error during PhoneTrack geofence POST URL query', ['exception' => $e]);
						}
					}
					restore_error_handler();
				}
			}
		} // previous point in fence
		else {
			// if new point NOT in fence
			if (!($lat > $fence->getLatmin() && $lat < $fence->getLatmax() && $lon > $fence->getLonmin() && $lon < $fence->getLonmax())) {
				// device EXITED the fence !
				$user = $this->userManager->get($userid);
				$userEmail = $user->getEMailAddress();
				$mailFromA = $this->config->getSystemValue('mail_from_address', 'phonetrack');
				$mailFromD = $this->config->getSystemValue('mail_domain', 'nextcloud.your');

				// activity
				$deviceObj = $this->deviceMapper->find($devid);
				$this->activityManager->triggerEvent(
					ActivityManager::PHONETRACK_OBJECT_DEVICE,
					$deviceObj,
					ActivityManager::SUBJECT_GEOFENCE_EXIT,
					[
						'geofence' => [
							'id' => $fence->getId(),
							'name' => $fence->getName(),
						],
					]
				);

				// NOTIFICATIONS
				if ($fence->getSendnotif() !== 0) {
					$userIds = $this->shareMapper->getSessionSharedUserIdList($sessionToken);
					$userIds[] = $userid;

					try {
						foreach ($userIds as $aUserId) {
							$notification = $this->notificationManager->createNotification();

							$acceptAction = $notification->createAction();
							$acceptAction->setLabel('accept')
								->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'), IAction::TYPE_GET);

							$declineAction = $notification->createAction();
							$declineAction->setLabel('decline')
								->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'), IAction::TYPE_GET);

							$notification->setApp(Application::APP_ID)
								->setUser($aUserId)
								->setDateTime(new DateTime())
								->setObject('leavegeofence', (string)$fence->getId()) // $type and $id
								->setSubject('leave_geofence', [$sessionname, $devicename, $fence->getName()])
								->addAction($acceptAction)
								->addAction($declineAction);

							$this->notificationManager->notify($notification);
						}
					} catch (Exception $e) {
						$this->logger->warning('Error sending PhoneTrack notification', ['exception' => $e]);
					}
				}

				// EMAIL
				if ($fence->getSendemail() !== 0) {
					$emailAddrArray = explode(',', $emailaddr);
					if (
						(count($emailAddrArray) === 1 && $emailAddrArray[0] === '')
						&& !empty($userEmail)
					) {
						$emailAddrArray[] = $userEmail;
					}
					if (!empty($mailFromA) && !empty($mailFromD)) {
						$mailFrom = $mailFromA . '@' . $mailFromD;

						foreach ($emailAddrArray as $addrTo) {
							if ($addrTo !== null && $addrTo !== '' && filter_var($addrTo, FILTER_VALIDATE_EMAIL)) {
								try {
									$message = $this->mailer->createMessage();
									$message->setSubject($this->l10n->t('Geofencing alert'));
									$message->setFrom([$mailFrom => 'PhoneTrack']);
									$message->setTo([trim($addrTo) => '']);
									$message->setPlainBody(
										$this->l10n->t('In PhoneTrack session "%s", device "%s" exited geofence "%s".', [
											$sessionname,
											$devicename,
											$fence->getName(),
										])
									);
									$this->mailer->send($message);
								} catch (Exception $e) {
									$this->logger->warning('Error during PhoneTrack mail sending : ' . $e, ['app' => $this->appName]);
								}
							}
						}
					}
				}
				// Handle fence leave/exit webhook (if defined)
				$urlleave = $fence->getUrlleave() ?? '';
				if (str_starts_with($urlleave, 'http')) {
					set_error_handler(
						function ($severity, $message, $file, $line) {
							throw new Exception($message);
						}
					);
					// GET
					if ($fence->getUrlleavepost() === 0) {
						$urlleave = str_replace(['%loc'], sprintf('%f:%f', $lat, $lon), $urlleave);
						try {
							$xml = file_get_contents($urlleave);
						} catch (Exception $e) {
							$this->logger->warning('Error during PhoneTrack geofence URL query', ['exception' => $e]);
						}
					} else {
						// POST
						try {
							$parts = parse_url($urlleave);
							parse_str($parts['query'] ?? '', $data);

							$url = ($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . ($parts['path'] ?? '');

							$options = [
								'http' => [
									'header' => "Content-type: application/x-www-form-urlencoded\r\n",
									'method' => 'POST',
									'content' => http_build_query($data)
								]
							];
							$context = stream_context_create($options);
							$result = file_get_contents($url, false, $context);
						} catch (Exception $e) {
							$this->logger->warning('Error during PhoneTrack geofence POST URL query', ['exception' => $e]);
						}
					}
					restore_error_handler();
				}
			}
		}
	}

	private function checkQuota(int $deviceidToInsert, string $userid, string $devicename, string $sessionname,
		int $nbPointsToInsert = 1) {
		$quota = $this->appConfig->getValueInt(Application::APP_ID, 'pointQuota', 0, lazy: true);
		if ($quota === 0) {
			return true;
		}

		// does the user have more points than allowed ?
		$nbPoints = $this->pointMapper->countPointsPerUser($userid);

		// if there is enough 'space'
		if ($nbPoints + $nbPointsToInsert <= $quota) {
			// if we just reached the quota : notify the user
			if ($nbPoints + $nbPointsToInsert === $quota) {
				$notification = $this->notificationManager->createNotification();

				$acceptAction = $notification->createAction();
				$acceptAction->setLabel('accept')
					->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'), IAction::TYPE_GET);

				$declineAction = $notification->createAction();
				$declineAction->setLabel('decline')
					->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'), IAction::TYPE_GET);

				$notification->setApp(Application::APP_ID)
					->setUser($userid)
					->setDateTime(new DateTime())
					->setObject('quotareached', (string)$nbPoints)
					->setSubject('quota_reached', [$quota, $devicename, $sessionname])
					->addAction($acceptAction)
					->addAction($declineAction)
				;

				$this->notificationManager->notify($notification);
			}

			return true;
		}

		// so we need space
		$nbExceedingPoints = $nbPoints + $nbPointsToInsert - $quota;

		$userChoice = $this->config->getUserValue($userid, Application::APP_ID, 'quotareached', 'block');

		if ($userChoice !== 'block') {
			if ($userChoice === 'rotatedev') {
				// delete the most points we can from device
				// if it's not enough, do global rotate
				$count = $this->deviceMapper->countPointsPerDevice($deviceidToInsert);

				// delete what we can
				$nbToDelete = min($count, $nbExceedingPoints);
				if ($nbToDelete > 0) {
					$this->pointMapper->deleteFirstPointsOfDevice($deviceidToInsert, $nbToDelete, $this->config->getSystemValue('dbtype'));
				}
				// update the space we need after this deletion
				$nbExceedingPoints = $nbExceedingPoints - $nbToDelete;
			}

			// if rotateglob
			// or if rotatedev was not enough to free the space we need
			if ($userChoice === 'rotateglob' || $nbExceedingPoints > 0) {
				$this->pointMapper->deleteFirstPointsOfUser($userid, $nbExceedingPoints, $this->config->getSystemValue('dbtype'));
			}
		}

		return ($userChoice !== 'block');
	}

	#[NoAdminRequired]
	public function addPoint2(
		int $sessionId, int $deviceId, float $lat, float $lon, int $timestamp,
		?float $accuracy = null, ?float $altitude = null, ?float $batterylevel = null, ?int $satellites = null,
		string $useragent = '', ?float $speed = null, ?float $bearing = null,
	) {
		try {
			$session = $this->sessionMapper->getUserSessionById($this->userId, $sessionId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'session_not_found'], Http::STATUS_NOT_FOUND);
		}
		if ($session->getLocked() !== 0) {
			return new DataResponse(['error' => 'session_locked'], Http::STATUS_FORBIDDEN);
		}

		try {
			$device = $this->deviceMapper->getBySessionIdAndDeviceId($session->getId(), $deviceId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			return new DataResponse(['error' => 'device_not_found'], Http::STATUS_NOT_FOUND);
		}

		$this->checkGeoFences($lat, $lon, $device->getId(), $session->getUser(), $device->getName(), $session->getName(), $session->getToken());
		$this->checkProxims($lat, $lon, $device->getId(), $session->getUser(), $device->getName(), $session->getName(), $session->getToken());
		$quotaClearance = $this->checkQuota($device->getId(), $session->getUser(), $device->getName(), $session->getName());

		if (!$quotaClearance) {
			return new DataResponse(['error' => 'quota_reached'], Http::STATUS_FORBIDDEN);
		}

		$point = $this->pointMapper->addPoint(
			$device->getId(), $lat, $lon, $timestamp, $accuracy, $altitude, $batterylevel, $satellites, $useragent, $speed, $bearing,
		);
		return new DataResponse($point);
	}

	#[NoAdminRequired]
	public function addPoint(
		string $token, string $devicename, float $lat, float $lon, ?float $alt, ?int $timestamp,
		?float $acc, ?float $bat, ?int $sat, ?string $useragent, ?float $speed, ?float $bearing,
	): DataResponse {
		if ($token === '' || $devicename === '') {
			return new DataResponse([
				'done' => 2,
				'pointid' => null,
				'deviceid' => null,
			]);
		}
		if ($bat !== null) {
			$bat = (int)$bat;
		}
		$logPostResult = $this->logPost($token, $devicename, $lat, $lon, $alt, $timestamp, $acc, $bat, $sat, $useragent, $speed, $bearing);
		/** @var array $logPostResultData */
		$logPostResultData = $logPostResult->getData();
		$dbPointId = $logPostResultData['pointId'];
		$dbDeviceId = $logPostResultData['deviceId'];
		if ($logPostResultData['done'] === 1) {
			try {
				$device = $this->deviceMapper->getByName($token, $devicename);
				$dbDeviceId = $device->getId();
			} catch (DoesNotExistException $e) {
				$device = null;
			}

			// if it's reserved and a device token was given
			if ($device === null) {
				try {
					$device = $this->deviceMapper->getByNameToken($token, $devicename);
					$dbDeviceId = $device->getId();
				} catch (DoesNotExistException $e) {
					$device = null;
				}
			}

			if ($dbDeviceId !== null && $dbPointId !== null) {
				$done = 1;
			} else {
				$done = 4;
			}
		} else {
			// logpost didn't work
			$done = 3;
			// because of quota
			if ($logPostResultData['done'] === 2) {
				$done = 5;
			}
		}

		return new DataResponse([
			'done' => $done,
			'pointid' => $dbPointId,
			'deviceid' => $dbDeviceId,
		]);
	}

	/**
	 * @param string $token
	 * @param string $devicename
	 * @param float $lat
	 * @param float $lon
	 * @param float|null $alt
	 * @param int|null $timestamp
	 * @param float|null $acc
	 * @param int|null $bat
	 * @param int|null $sat
	 * @param string|null $useragent
	 * @param float|null $speed
	 * @param float|null $bearing
	 * @param string|null $datetime
	 * @return JSONResponse
	 * @throws MultipleObjectsReturnedException
	 * @throws \Doctrine\DBAL\Exception
	 * @throws \OCP\DB\Exception
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[BruteForceProtection(action: 'PhonetrackLogPost')]
	public function logPost(
		string $token, string $devicename, float $lat, float $lon, ?float $alt = null,
		?int $timestamp = null, ?float $acc = null, ?int $bat = null, ?int $sat = null,
		?string $useragent = '', ?float $speed = null, ?float $bearing = null,
		?string $datetime = null,
	): JSONResponse {
		$result = [
			'done' => 0,
			'friends' => [],
			'pointId' => null,
			'deviceId' => null,
		];
		// TODO insert speed and bearing in m/s and degrees
		if ($devicename === '' || $token === '') {
			$result['error'] = 'wrong token';
			$response = new JSONResponse($result, Http::STATUS_FORBIDDEN);
			$response->throttle(['reason' => 'wrong token']);
			return $response;
		}
		if (is_null($timestamp) && is_null($datetime)) {
			$result['error'] = 'missing timestamp (and datetime)';
			$response = new JSONResponse($result, Http::STATUS_FORBIDDEN);
			$response->throttle(['reason' => 'missing timestamp and datetime']);
			return $response;
		}
		try {
			$session = $this->sessionMapper->findByToken($token);
		} catch (DoesNotExistException $e) {
			try {
				$share = $this->shareMapper->findByShareToken($token);
				$session = $this->sessionMapper->find($share->getSessionId());
			} catch (DoesNotExistException $e) {
				$result['error'] = 'wrong token';
				$response = new JSONResponse($result, Http::STATUS_FORBIDDEN);
				$response->throttle(['reason' => 'wrong token']);
				return $response;
			}
		}

		if ($session->getLocked() === 1) {
			$result['done'] = 3;
			$result['error'] = 'the session is locked';
			return new JSONResponse($result, Http::STATUS_FORBIDDEN);
		}

		$humanReadableDeviceName = $devicename;
		// check if this devicename is reserved or exists
		try {
			$device = $this->deviceMapper->getByName($session->getToken(), $devicename);
		} catch (DoesNotExistException $e) {
			$device = null;
		}

		// the device exists
		if ($device !== null) {
			if ($device->getAlias()) {
				$humanReadableDeviceName = $device->getAlias() . ' (' . $device->getName() . ')';
			} else {
				$humanReadableDeviceName = $device->getName();
			}
			// this device id reserved => logging refused if the request does not come from correct user
			if ($device->getNametoken()) {
				// here, we check if we're logged in as the session owner
				if ($this->userId && $session->getUser() === $this->userId) {
					// if so, accept to (manually) log with name and not nametoken
				} else {
					$result['error'] = 'this device name (' . $devicename . ') is reserved';
					return new JSONResponse($result, Http::STATUS_BAD_REQUEST);
				}
			}
		} else {
			// the device with this device name does not exist
			// check if the device name corresponds to a name token
			try {
				$device = $this->deviceMapper->getByNameToken($session->getToken(), $devicename);
			} catch (DoesNotExistException $e) {
				$device = null;
			}

			// there is a device which has this nametoken => we log for this device
			if ($device !== null) {
				if ($device->getAlias()) {
					$humanReadableDeviceName = $device->getAlias() . ' (' . $device->getName() . ')';
				} else {
					$humanReadableDeviceName = $device->getName();
				}
			} else {
				// device does not exist and there is no reservation corresponding
				// => we create it
				$device = new Device();
				$device->setName($devicename);
				$device->setSessionToken($session->getToken());
				$device->setSessionId($session->getId());
				$device = $this->deviceMapper->insert($device);
			}
		}

		if ($timestamp !== null) {
			// correct timestamp if needed
			if ($timestamp > 10000000000) {
				$timestamp = $timestamp / 1000;
			}
		} else {
			// we have a datetime
			try {
				$d = new DateTime($datetime);
				$timestamp = $d->getTimestamp();
			} catch (Exception|Throwable $e) {
				try {
					$dateTimeZone = null;
					if (($session->getUser() ?? '') !== '') {
						$timezone = $this->config->getUserValue($session->getUser(), 'core', 'timezone');
						if ($timezone !== '') {
							$dateTimeZone = new DateTimeZone($timezone);
						}
					}
					$d = DateTime::createFromFormat('F d, Y \a\t h:iA', $datetime, $dateTimeZone);
					$timestamp = $d->getTimestamp();
				} catch (Exception|Throwable $e) {
					$result['error'] = 'invalid datetime';
					return new JSONResponse($result, Http::STATUS_BAD_REQUEST);
				}
			}
		}

		if ($acc !== null) {
			$acc = (float)sprintf('%.2f', $acc);
		}

		// geofences, proximity alerts, quota
		$this->checkGeoFences($lat, $lon, $device->getId(), $session->getUser(), $humanReadableDeviceName, $session->getName(), $session->getToken());
		$this->checkProxims($lat, $lon, $device->getId(), $session->getUser(), $humanReadableDeviceName, $session->getName(), $session->getToken());
		$quotaClearance = $this->checkQuota($device->getId(), $session->getUser(), $humanReadableDeviceName, $session->getName());

		if (!$quotaClearance) {
			$result['done'] = 2;
			$result['error'] = 'the session owner\'s quota has been exceeded';
			return new JSONResponse($result, Http::STATUS_BAD_REQUEST);
		}

		$dbPoint = new Point();
		$dbPoint->setDeviceid($device->getId());
		$dbPoint->setLat($lat);
		$dbPoint->setLon($lon);
		$dbPoint->setTimestamp($timestamp);
		$dbPoint->setAltitude($alt);
		$dbPoint->setAccuracy($acc);
		$dbPoint->setBatterylevel($bat);
		$dbPoint->setSatellites($sat);
		$dbPoint->setSpeed($speed);
		$dbPoint->setBearing($bearing);
		$dbPoint->setUseragent($useragent ?? '');
		$dbPoint = $this->pointMapper->insert($dbPoint);
		$result['pointId'] = $dbPoint->getId();
		$result['deviceId'] = $device->getId();

		$result['done'] = 1;

		if ($session->getPublic() === 1 && $useragent === self::LOG_OWNTRACKS) {
			$friendSQL = '
							SELECT p.`deviceid`, `nametoken`, `name`, `lat`, `lon`,
								`speed`, `altitude`, `batterylevel`, `accuracy`,
								`timestamp`
							FROM `*PREFIX*phonetrack_points` p
							JOIN (
								SELECT `deviceid`,
									MAX(`timestamp`) `lastupdate`
								FROM `*PREFIX*phonetrack_points` po
								GROUP BY `deviceid`
							) l ON p.`deviceid` = l.`deviceid`
							AND p.`timestamp` = l.`lastupdate`
							JOIN `*PREFIX*phonetrack_devices` d ON p.`deviceid` = d.`id`
							WHERE `session_token` = ?
						';
			$friendRequest = $this->db->prepare($friendSQL);
			// $token can be a share token, the devices are stored with the session token
			$res = $friendRequest->execute([$session->getToken()]);
			$friends = [];
			while ($row = $res->fetch()) {
				if ((int)$row['deviceid'] === $device->getId()) {
					// the sending device is not its own friend
					continue;
				}
				[$tid, $topic] = self::getOwntracksFriendIds((string)$row['name'], $row['nametoken']);
				$location = [
					'_type' => 'location',
					// identifies the friend (iOS,Android/string), see getOwntracksFriendIds()
					'topic' => $topic,
					// Tracker ID used to display the initials of a user (iOS,Android/string/optional) required for http mode
					'tid' => $tid,
					// latitude (iOS,Android/float/meters/required)
					'lat' => (float)$row['lat'],
					// longitude (iOS,Android/float/meters/required)
					'lon' => (float)$row['lon'],
					// UNIX epoch timestamp in seconds of the location fix (iOS,Android/integer/epoch/required)
					'tst' => (int)$row['timestamp'],
				];

				if (isset($row['speed'])) {
					// velocity (iOS/integer/kmh/optional)
					$location['vel'] = (int)$row['speed'];
				}
				if (isset($row['altitude'])) {
					// Altitude measured above sea level (iOS/integer/meters/optional)
					$location['alt'] = (int)$row['altitude'];
				}
				if (isset($row['batterylevel'])) {
					// Device battery level (iOS,Android/integer/percent/optional)
					$location['batt'] = (int)$row['batterylevel'];
				}
				if (isset($row['accuracy'])) {
					// Accuracy of the reported location in meters without unit (iOS/integer/meters/optional)
					$location['acc'] = (int)$row['accuracy'];
				}
				$friends[] = $location;
				$friends[] = [
					'_type' => 'card',
					'topic' => $topic,
					'tid' => $tid,
					//'face'=>'/9j/4AAQSkZJR...', // TODO lookup avatar?
					'name' => $row['name'],
				];
			}
			$result['friends'] = $friends;
		}
		return new JSONResponse($result);
	}

	/**
	 * @param string $token
	 * @param string $devicename
	 * @param array $points
	 * @return JSONResponse
	 * @throws MultipleObjectsReturnedException
	 * @throws \Doctrine\DBAL\Exception
	 * @throws \OCP\DB\Exception
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[BruteForceProtection(action: 'PhonetrackLogPostMultiple')]
	public function logPostMultiple(string $token, string $devicename, array $points): JSONResponse {
		$result = [
			'done' => 0,
			'friends' => [],
		];
		if ($devicename === '' || $token === '') {
			$result['error'] = 'wrong token';
			$response = new JSONResponse($result, Http::STATUS_FORBIDDEN);
			$response->throttle(['reason' => 'wrong token']);
			return $response;
		}
		// check if session exists
		try {
			$session = $this->sessionMapper->findByToken($token);
		} catch (DoesNotExistException $e) {
			// is it a share token?
			try {
				$share = $this->shareMapper->findByShareToken($token);
				$session = $this->sessionMapper->find($share->getSessionId());
			} catch (DoesNotExistException $e) {
				$result['error'] = 'wrong token';
				$response = new JSONResponse($result, Http::STATUS_FORBIDDEN);
				$response->throttle(['reason' => 'wrong token']);
				return $response;
			}
		}

		if ($session->getLocked() === 1) {
			$result['done'] = 3;
			$result['error'] = 'the session is locked';
			return new JSONResponse($result, Http::STATUS_FORBIDDEN);
		}

		$humanReadableDeviceName = $devicename;
		// check if this device name is reserved or exists
		try {
			$device = $this->deviceMapper->getByName($session->getToken(), $devicename);
		} catch (DoesNotExistException $e) {
			$device = null;
		}

		// the device exists
		if ($device !== null) {
			if ($device->getAlias()) {
				$humanReadableDeviceName = $device->getAlias() . ' (' . $device->getName() . ')';
			} else {
				$humanReadableDeviceName = $device->getName();
			}
			// this device id reserved => logging refused if the request does not come from correct user
			if ($device->getNametoken()) {
				// here, we check if we're logged in as the session owner
				if ($this->userId && $session->getUser() === $this->userId) {
					// if so, accept to (manually) log with name and not nametoken
				} else {
					$result['error'] = 'this device name (' . $devicename . ') is reserved';
					return new JSONResponse($result, Http::STATUS_BAD_REQUEST);
				}
			}
		} else {
			// the device with this device name does not exist
			// check if the device name corresponds to a nametoken
			try {
				$device = $this->deviceMapper->getByNameToken($session->getToken(), $devicename);
			} catch (DoesNotExistException $e) {
				$device = null;
			}

			// there is a device which has this nametoken => we log for this device
			if ($device !== null) {
				if ($device->getAlias()) {
					$humanReadableDeviceName = $device->getAlias() . ' (' . $device->getName() . ')';
				} else {
					$humanReadableDeviceName = $device->getName();
				}
			} else {
				// device does not exist and there is no reservation corresponding
				// => we create it
				$device = new Device();
				$device->setName($devicename);
				$device->setSessionToken($session->getToken());
				$device->setSessionId($session->getId());
				$device = $this->deviceMapper->insert($device);
			}
		}

		// check quota once before inserting anything
		// it will delete points to make room if needed
		$quotaClearance = $this->checkQuota($device->getId(), $session->getUser(), $humanReadableDeviceName, $session->getName(), count($points));

		if (!$quotaClearance) {
			$result['done'] = 2;
			$result['error'] = 'the session owner\'s quota has been exceeded';
			return new JSONResponse($result, Http::STATUS_BAD_REQUEST);
		}

		// check geofences and proxims only once with the last point
		if (count($points) > 0) {
			$lastPointToInsert = $points[count($points) - 1];
			$lat = $lastPointToInsert[0];
			$lon = $lastPointToInsert[1];
			$this->checkGeoFences(
				(float)$lat, (float)$lon, $device->getId(), $session->getUser(), $humanReadableDeviceName, $session->getName(), $session->getToken()
			);
			$this->checkProxims(
				(float)$lat, (float)$lon, $device->getId(), $session->getUser(), $humanReadableDeviceName, $session->getName(), $session->getToken()
			);
		}

		$useragent = null;
		$pointsToInsert = [];
		foreach ($points as $point) {
			$lat = $point[0];
			$lon = $point[1];
			$timestamp = $point[2];
			$alt = $point[3];
			$acc = $point[4];
			$bat = $point[5];
			$sat = $point[6];
			$useragent = $point[7];
			$speed = $point[8];
			$bearing = $point[9];

			if ($lat !== '' && is_numeric($lat)
				&& $lon !== '' && is_numeric($lon)
				&& $timestamp !== '' && is_numeric($timestamp)
			) {
				// correct timestamp if needed
				$timestamp = (int)$timestamp;
				if ($timestamp > 10000000000) {
					$timestamp = $timestamp / 1000;
				}
				$alt = is_numeric($alt) ? (float)$alt : null;
				$acc = is_numeric($acc) ? (float)$acc : null;
				$bat = is_numeric($bat) ? (float)$bat : null;
				$sat = is_numeric($sat) ? (int)$sat : null;
				$speed = is_numeric($speed) ? (float)$speed : null;
				$bearing = is_numeric($bearing) ? (float)$bearing : null;

				$dbPoint = new Point();
				$dbPoint->setDeviceid($device->getId());
				$dbPoint->setLat((float)$lat);
				$dbPoint->setLon((float)$lon);
				$dbPoint->setTimestamp($timestamp);
				$dbPoint->setAltitude($alt);
				$dbPoint->setAccuracy($acc);
				$dbPoint->setBatterylevel($bat);
				$dbPoint->setSatellites($sat);
				$dbPoint->setSpeed($speed);
				$dbPoint->setBearing($bearing);
				$dbPoint->setUseragent($useragent);

				$pointsToInsert[] = $dbPoint;

				// insert by bunch of 50 points
				if (count($pointsToInsert) % 50 === 0) {
					$this->db->beginTransaction();
					try {
						foreach ($pointsToInsert as $pointToInsert) {
							$this->pointMapper->insert($pointToInsert);
						}
						$this->db->commit();
					} catch (\Exception|\Throwable $e) {
						$this->db->rollBack();
					}
					$pointsToInsert = [];
				}
			}
		}
		// insert last bunch of points
		if (count($pointsToInsert) > 0) {
			$this->db->beginTransaction();
			try {
				foreach ($pointsToInsert as $pointToInsert) {
					$this->pointMapper->insert($pointToInsert);
				}
				$this->db->commit();
			} catch (\Exception|\Throwable $e) {
				$this->db->rollBack();
			}
		}

		$result['done'] = 1;

		if ($session->getPublic() === 1 && $useragent === self::LOG_OWNTRACKS) {
			$friendSQL = '
							SELECT p.`deviceid`, `nametoken`, `name`, `lat`, `lon`,
								`speed`, `altitude`, `batterylevel`, `accuracy`,
								`timestamp`
							FROM `*PREFIX*phonetrack_points` p
							JOIN (
								SELECT `deviceid`, `nametoken`, `name`,
									MAX(`timestamp`) `lastupdate`
								FROM `*PREFIX*phonetrack_points` po
								JOIN `*PREFIX*phonetrack_devices` d ON po.`deviceid` = d.`id`
								WHERE `session_token` = ?
								GROUP BY `deviceid`, `nametoken`, `name`
							) l ON p.`deviceid` = l.`deviceid`
							AND p.`timestamp` = l.`lastupdate`
						';
			$friendReq = $this->db->prepare($friendSQL);
			$res = $friendReq->execute([$session->getToken()]);
			$friends = [];
			while ($row = $res->fetch()) {
				if ((int)$row['deviceid'] === $device->getId()) {
					// the sending device is not its own friend
					continue;
				}
				[$tid, $topic] = self::getOwntracksFriendIds((string)$row['name'], $row['nametoken']);
				$location = [
					'_type' => 'location',
					// identifies the friend (iOS,Android/string), see getOwntracksFriendIds()
					'topic' => $topic,
					// Tracker ID used to display the initials of a user (iOS,Android/string/optional) required for http mode
					'tid' => $tid,
					// latitude (iOS,Android/float/meters/required)
					'lat' => (float)$row['lat'],
					// longitude (iOS,Android/float/meters/required)
					'lon' => (float)$row['lon'],
					// UNIX epoch timestamp in seconds of the location fix (iOS,Android/integer/epoch/required)
					'tst' => (int)$row['timestamp'],
				];

				if (isset($row['speed'])) {
					// velocity (iOS/integer/kmh/optional)
					$location['vel'] = (int)$row['speed'];
				}
				if (isset($row['altitude'])) {
					// Altitude measured above sea level (iOS/integer/meters/optional)
					$location['alt'] = (int)$row['altitude'];
				}
				if (isset($row['batterylevel'])) {
					// Device battery level (iOS,Android/integer/percent/optional)
					$location['batt'] = (int)$row['batterylevel'];
				}
				if (isset($row['accuracy'])) {
					// Accuracy of the reported location in meters without unit (iOS/integer/meters/optional)
					$location['acc'] = (int)$row['accuracy'];
				}
				$friends[] = $location;
				$friends[] = [
					'_type' => 'card',
					'topic' => $topic,
					'tid' => $tid,
					//'face'=>'/9j/4AAQSkZJR...', // TODO lookup avatar?
					'name' => $row['name'],
				];
			}
			$result['friends'] = $friends;
		}
		return new JSONResponse($result);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[BruteForceProtection(action: 'PhonetrackLogGet')]
	public function logGet(
		string $token, string $devicename, float $lat, float $lon, ?int $timestamp, ?float $bat = null,
		?int $sat = null, ?float $acc = null, ?float $alt = null,
		?float $speed = null, ?float $bearing = null, ?string $datetime = null,
		string $useragent = 'unknown GET logger',
	): JSONResponse {
		$dName = $this->chooseDeviceName($devicename);
		if ($bat !== null) {
			$bat = (int)$bat;
		}
		return $this->logPost($token, $dName, $lat, $lon, $alt, $timestamp, $acc, $bat, $sat, $useragent, $speed, $bearing, $datetime);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[BruteForceProtection(action: 'PhonetrackLogLocusmapGet')]
	public function logLocusmapGet(
		string $token, string $devicename, float $lat, float $lon, ?int $time = null,
		?float $battery = null, ?float $acc = null, ?float $alt = null,
		?float $speed = null, ?float $bearing = null,
	): JSONResponse {
		$dName = $this->chooseDeviceName($devicename);
		if ($battery !== null) {
			$battery = (int)$battery;
		}
		$resp = $this->logPost($token, $dName, $lat, $lon, $alt, $time, $acc, $battery, null, 'LocusMap', $speed, $bearing);
		$response = new JSONResponse([]);
		if ($resp->getStatus() !== Http::STATUS_OK) {
			$response->setStatus($resp->getStatus());
			if ($resp->isThrottled()) {
				$response->throttle($resp->getThrottleMetadata());
			}
		}
		return $response;
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[BruteForceProtection(action: 'PhonetrackLogLocusmapPost')]
	public function logLocusmapPost(
		string $token, string $devicename, float $lat, float $lon, ?int $time = null,
		?float $battery = null, ?float $acc = null, ?float $alt = null,
		?float $speed = null, ?float $bearing = null,
	): JSONResponse {
		$dName = $this->chooseDeviceName($devicename);
		if ($battery !== null) {
			$battery = (int)$battery;
		}
		$resp = $this->logPost($token, $dName, $lat, $lon, $alt, $time, $acc, $battery, null, 'LocusMap', $speed, $bearing);
		$response = new JSONResponse([]);
		if ($resp->getStatus() !== Http::STATUS_OK) {
			$response->setStatus($resp->getStatus());
			if ($resp->isThrottled()) {
				$response->throttle($resp->getThrottleMetadata());
			}
		}
		return $response;
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[BruteForceProtection(action: 'PhonetrackLogOsmand')]
	public function logOsmand(
		string $token, string $devicename, float $lat, float $lon, ?int $timestamp = null,
		?float $bat = null, ?int $sat = null, ?float $acc = null, ?float $alt = null,
		?float $speed = null, ?float $bearing = null,
	): JSONResponse {
		$dName = $this->chooseDeviceName($devicename);
		if ($bat !== null) {
			$bat = (int)$bat;
		}
		$resp = $this->logPost($token, $dName, $lat, $lon, $alt, $timestamp, $acc, $bat, $sat, 'OsmAnd', $speed, $bearing);
		$response = new JSONResponse([]);
		if ($resp->getStatus() !== Http::STATUS_OK) {
			$response->setStatus($resp->getStatus());
			if ($resp->isThrottled()) {
				$response->throttle($resp->getThrottleMetadata());
			}
		}
		return $response;
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[BruteForceProtection(action: 'PhonetrackLogGpsloggerGet')]
	public function logGpsloggerGet(
		string $token, string $devicename, float $lat, float $lon, ?int $timestamp = null,
		?float $bat = null, ?int $sat = null, ?float $acc = null, ?float $alt = null,
		?float $speed = null, ?float $bearing = null,
	): JSONResponse {
		$dName = $this->chooseDeviceName($devicename);
		if ($bat !== null) {
			$bat = (int)$bat;
		}
		$resp = $this->logPost($token, $dName, $lat, $lon, $alt, $timestamp, $acc, $bat, $sat, 'GpsLogger GET', $speed, $bearing);
		$response = new JSONResponse([]);
		if ($resp->getStatus() !== Http::STATUS_OK) {
			$response->setStatus($resp->getStatus());
			if ($resp->isThrottled()) {
				$response->throttle($resp->getThrottleMetadata());
			}
		}
		return $response;
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[BruteForceProtection(action: 'PhonetrackLogGpsloggerPost')]
	public function logGpsloggerPost(
		string $token, string $devicename, float $lat, float $lon, ?float $alt = null,
		?int $timestamp = null, ?float $acc = null, ?float $bat = null, $sat = null,
		?float $speed = null, ?float $bearing = null,
	): JSONResponse {
		$dname = $this->chooseDeviceName($devicename);
		if ($bat !== null) {
			$bat = (int)$bat;
		}
		if ($sat !== null) {
			$sat = (int)$sat;
		}
		$resp = $this->logPost($token, $dname, $lat, $lon, $alt, $timestamp, $acc, $bat, $sat, 'GpsLogger POST', $speed, $bearing);
		$response = new JSONResponse([]);
		if ($resp->getStatus() !== Http::STATUS_OK) {
			$response->setStatus($resp->getStatus());
			if ($resp->isThrottled()) {
				$response->throttle($resp->getThrottleMetadata());
			}
		}
		return $response;
	}

	/**
	 * Owntracks IOS
	 *
	 * @param string $token
	 * @param float|null $lat
	 * @param float|null $lon
	 * @param string|null $devicename
	 * @param string|null $tid
	 * @param float|null $alt
	 * @param int|null $tst
	 * @param float|null $acc
	 * @param float|null $batt
	 * @return mixed
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[BruteForceProtection(action: 'PhonetrackLogOwntracks')]
	public function logOwntracks(
		string $token, ?float $lat, ?float $lon, ?string $devicename = null, ?string $tid = null,
		?float $alt = null, ?int $tst = null, ?float $acc = null, ?float $batt = null,
	): JSONResponse {
		if (is_null($lat) || is_null($lon)) {
			// empty message (control message?) - ignore
			// OwnTracks expects a JSON array of messages in the HTTP response. OwnTracks Android up to 2.5.x
			// considers the delivery failed if the body is a JSON object and re-sends the same message forever,
			// which blocks every location queued behind it.
			return new JSONResponse([]);
		}
		$dname = $this->chooseDeviceName($devicename, $tid);
		if ($batt !== null) {
			$batt = (int)$batt;
		}
		$resp = $this->logPost($token, $dname, $lat, $lon, $alt, $tst, $acc, $batt, null, self::LOG_OWNTRACKS);
		if ($resp->getStatus() !== Http::STATUS_OK) {
			$response = new JSONResponse([]);
			$response->setStatus($resp->getStatus());
			if ($resp->isThrottled()) {
				$response->throttle($resp->getThrottleMetadata());
			}
			return $response;
		}
		/** @var array $resData */
		$resData = $resp->getData();
		return new JSONResponse($resData['friends'] ?? []);
	}

	/**
	 * Overland Ios
	 **/
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[BruteForceProtection(action: 'PhonetrackLogOverland')]
	public function logOverland(string $token, array $locations, ?string $devicename = null): JSONResponse {
		foreach ($locations as $loc) {
			if ($loc['type'] === 'Feature' && $loc['geometry']['type'] === 'Point') {
				$dname = $this->chooseDeviceName($loc['properties']['device_id'] ?? '', $devicename);
				$lat = $loc['geometry']['coordinates'][1];
				$lon = $loc['geometry']['coordinates'][0];
				$datetime = new DateTime($loc['properties']['timestamp']);
				$timestamp = $datetime->getTimestamp();
				$acc = $loc['properties']['horizontal_accuracy'];
				$bat = ((float)$loc['properties']['battery_level']) * 100.0;
				$speed = $loc['properties']['speed'];
				$bearing = null;
				$sat = null;
				$alt = $loc['properties']['altitude'];
				$resp = $this->logPost($token, $dname, $lat, $lon, $alt, $timestamp, $acc, (int)$bat, $sat, 'Overland', $speed, $bearing);
				if ($resp->getStatus() !== Http::STATUS_OK) {
					$response = new JSONResponse([]);
					$response->setStatus($resp->getStatus());
					if ($resp->isThrottled()) {
						$response->throttle($resp->getThrottleMetadata());
					}
					return $response;
				}
			}
		}
		return new JSONResponse(['result' => 'ok']);
	}

	/**
	 * Ulogger Android
	 **/
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[BruteForceProtection(action: 'PhonetrackLogUlogger')]
	public function logUlogger(
		string $token, ?float $lat = null, ?float $lon = null, ?int $time = null, ?string $devicename = null,
		?float $accuracy = null, ?float $altitude = null,
		?string $action = null, ?float $speed = null, ?float $bearing = null,
	): JSONResponse {
		if ($action === 'addpos' && $lat !== null && $lon !== null) {
			$dname = $this->chooseDeviceName($devicename);
			$resp = $this->logPost($token, $dname, $lat, $lon, $altitude, $time, $accuracy, null, null, 'Ulogger', $speed, $bearing);
			if ($resp->getStatus() !== Http::STATUS_OK) {
				$response = new JSONResponse([]);
				$response->setStatus($resp->getStatus());
				if ($resp->isThrottled()) {
					$response->throttle($resp->getThrottleMetadata());
				}
				return $response;
			}
		}
		return new JSONResponse([
			'error' => false,
			'trackid' => 1,
		]);
	}

	/**
	 * traccar Android/IOS
	 **/
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[BruteForceProtection(action: 'PhonetrackLogTraccar')]
	public function logTraccar(
		string $token, ?float $lat = null, ?float $lon = null, ?int $timestamp = null,
		?string $deviceName = null, ?string $id = null, ?float $accuracy = null,
		?float $altitude = null, ?float $batt = null, ?float $speed = null, ?float $bearing = null,
	): JSONResponse {
		$input = json_decode(file_get_contents('php://input'), true);

		if (is_array($input) && isset($input['location']['coords']['latitude'], $input['location']['coords']['longitude'])) {
			$lat = $input['location']['coords']['latitude'];
			$lon = $input['location']['coords']['longitude'];

			$altitude = $input['location']['coords']['altitude'] ?? $altitude;
			$speed = $input['location']['coords']['speed'] ?? $speed;
			$bearing = $input['location']['coords']['heading'] ?? $bearing;
			$accuracy = $input['location']['coords']['accuracy'] ?? $accuracy;
			$timestamp = isset($input['location']['timestamp']) ? strtotime($input['location']['timestamp']) : $timestamp;
			$batt = isset($input['location']['battery']['level']) ? $input['location']['battery']['level'] * 100 : $batt;
		}

		if ($lat === null || $lon === null) {
			return new JSONResponse(['error' => 'Latitude or longitude missing'], Http::STATUS_BAD_REQUEST);
		}
		$dName = $this->chooseDeviceName($deviceName, $id);
		// according to traccar sources, speed is converted in knots...
		// convert back to meter/s
		$speedMS = $speed === null ? null : $speed / 1.943844;
		if ($batt !== null) {
			$batt = (int)$batt;
		}
		$resp = $this->logPost($token, $dName, $lat, $lon, $altitude, $timestamp, $accuracy, $batt, null, 'Traccar', $speedMS, $bearing);
		if ($resp->getStatus() !== Http::STATUS_OK) {
			$response = new JSONResponse([]);
			$response->setStatus($resp->getStatus());
			if ($resp->isThrottled()) {
				$response->throttle($resp->getThrottleMetadata());
			}
			return $response;
		}

		return new JSONResponse(['status' => 'success']);
	}

	/**
	 * Any OpenGTS-compliant app
	 **/
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[BruteForceProtection(action: 'PhonetrackLogOpengts')]
	public function logOpengts(
		string $token, string $gprmc,
		?string $devicename = null, ?string $id = null, ?float $alt = null, ?float $batt = null,
	): DataResponse {
		$dname = $this->chooseDeviceName($devicename, $id);
		$gprmca = explode(',', $gprmc);
		$time = sprintf('%06d', (int)$gprmca[1]);
		$date = sprintf('%06d', (int)$gprmca[9]);
		$datetime = DateTime::createFromFormat('dmy His', $date . ' ' . $time);
		$timestamp = $datetime->getTimestamp();
		$lat = ToolsService::DMStoDEC(sprintf('%010.4f', (float)$gprmca[3]), 'latitude');
		if ($gprmca[4] === 'S') {
			$lat = - $lat;
		}
		$lon = ToolsService::DMStoDEC(sprintf('%010.4f', (float)$gprmca[5]), 'longitude');
		if ($gprmca[6] === 'W') {
			$lon = - $lon;
		}
		if ($batt !== null) {
			$batt = (int)$batt;
		}
		$resp = $this->logPost($token, $dname, $lat, $lon, $alt, $timestamp, null, $batt, null, 'OpenGTS client');
		if ($resp->getStatus() !== Http::STATUS_OK) {
			$response = new DataResponse([]);
			$response->setStatus($resp->getStatus());
			if ($resp->isThrottled()) {
				$response->throttle($resp->getThrottleMetadata());
			}
			return $response;
		}
		return new DataResponse(true);
	}

	/**
	 * In case there is a POST request (like celltrackGTS does)
	 **/
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function logOpengtsPost($token, $devicename, $id, $dev, $acct, $alt, $batt, $gprmc): DataResponse {
		return new DataResponse([]);
	}
}
