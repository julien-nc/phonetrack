<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Service;

use DateTime;
use OCA\PhoneTrack\AppInfo\Application;
use OCA\PhoneTrack\Db\DeviceMapper;
use OCA\PhoneTrack\Db\PointMapper;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\Notification\IAction;
use OCP\Notification\IManager;

class QuotaService {

	public function __construct(
		private IAppConfig $appConfig,
		private IConfig $config,
		private IManager $notificationManager,
		private IURLGenerator $url,
		private PointMapper $pointMapper,
		private DeviceMapper $deviceMapper,
	) {
	}

	/**
	 * Make room for the points a user is about to store for a device.
	 * The user chooses what happens once the quota is reached: block the new
	 * points, or delete the oldest points of the device or of the user.
	 *
	 * Every point storage goes through this, the ones logged by a device as
	 * well as the ones imported from a file.
	 *
	 * @param int $deviceidToInsert Device the points will be stored in
	 * @param string $userid Owner of the points
	 * @param string $devicename Name of the device, for the notification
	 * @param string $sessionname Name of the session, for the notification
	 * @param int $nbPointsToInsert Number of points of the batch
	 * @return bool false when the quota is reached and the user blocks new points
	 */
	public function checkQuota(int $deviceidToInsert, string $userid, string $devicename, string $sessionname,
		int $nbPointsToInsert = 1): bool {
		$quota = $this->appConfig->getValueInt(Application::APP_ID, 'pointQuota', 0, lazy: true);
		if ($quota === 0) {
			return true;
		}

		// does the user have more points than allowed ?
		$nbPoints = $this->pointMapper->countPointsPerUser($userid);

		// the batch reaches or crosses the quota : notify the user
		if ($nbPoints < $quota && $nbPoints + $nbPointsToInsert >= $quota) {
			$this->notifyQuotaReached($userid, $quota, $nbPoints, $devicename, $sessionname);
		}

		// if there is enough 'space'
		if ($nbPoints + $nbPointsToInsert <= $quota) {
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

	private function notifyQuotaReached(string $userid, int $quota, int $nbPoints, string $devicename, string $sessionname): void {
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
			->addAction($declineAction);

		$this->notificationManager->notify($notification);
	}
}
