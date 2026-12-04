<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PhoneTrack\Notification;

use OCA\PhoneTrack\AppInfo\Application;
use OCA\PhoneTrack\Service\UnitsService;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {

	public function __construct(
		private IFactory $lFactory,
		private IURLGenerator $url,
		private UnitsService $unitsService,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->lFactory->get(Application::APP_ID)->t('PhoneTrack');
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			// Not my app => throw
			throw new UnknownNotificationException();
		}

		$l10n = $this->lFactory->get(Application::APP_ID, $languageCode);

		switch ($notification->getSubject()) {
			case 'enter_geofence':
				$p = $notification->getSubjectParameters();
				$content = $l10n->t('In session "%s", device "%s" entered geofencing zone "%s".', [$p[0], $p[1], $p[2]]);

				$notification->setParsedSubject($content)
					->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app_black.svg')))
					->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'));
				return $notification;
			case 'leave_geofence':
				$p = $notification->getSubjectParameters();
				$content = $l10n->t('In session "%s", device "%s" exited geofencing zone "%s".', [$p[0], $p[1], $p[2]]);

				$notification->setParsedSubject($content)
					->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app_black.svg')))
					->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'));
				return $notification;
			case 'close_proxim':
				$p = $notification->getSubjectParameters();
				$unit = $this->unitsService->getDistanceUnit($notification->getUser());
				$content = $l10n->t('Device "%s" is now closer than %s to "%s".', [$p[0], $this->unitsService->formatDistance((float)$p[1], $unit), $p[2]]);

				$notification->setParsedSubject($content)
					->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app_black.svg')))
					->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'));
				return $notification;
			case 'far_proxim':
				$p = $notification->getSubjectParameters();
				$unit = $this->unitsService->getDistanceUnit($notification->getUser());
				$content = $l10n->t('Device "%s" is now farther than %s from "%s".', [$p[0], $this->unitsService->formatDistance((float)$p[1], $unit), $p[2]]);

				$notification->setParsedSubject($content)
					->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app_black.svg')))
					->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'));
				return $notification;
			case 'quota_reached':
				$p = $notification->getSubjectParameters();
				$content = $l10n->t('Point number quota (%s) was reached with a point of "%s" in session "%s".', [$p[0], $p[1], $p[2]]);

				$notification->setParsedSubject($content)
					->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app_black.svg')))
					->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'));
				return $notification;
			case 'add_user_share':
				$p = $notification->getSubjectParameters();
				$content = $l10n->t('User "%s" shared PhoneTrack session "%s" with you.', [$p[0], $p[1]]);

				$notification->setParsedSubject($content)
					->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app_black.svg')))
					->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'));
				return $notification;
			case 'delete_user_share':
				$p = $notification->getSubjectParameters();
				$content = $l10n->t('User "%s" stopped sharing PhoneTrack session "%s" with you.', [$p[0], $p[1]]);

				$notification->setParsedSubject($content)
					->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app_black.svg')))
					->setLink($this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index'));
				return $notification;
			default:
				// Unknown subject => Unknown notification => throw
				throw new \InvalidArgumentException();
		}
	}
}
