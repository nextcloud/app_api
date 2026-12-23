<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Notifications;

use OCA\AppAPI\AppInfo\Application;
use OCA\AppAPI\Service\ExAppService;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class ExAppNotifier implements INotifier {

	public function __construct(
		private readonly IFactory $factory,
		private readonly IURLGenerator $url,
		private readonly ExAppService $service,
		private readonly IFactory $l10nFactory,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->factory->get(Application::APP_ID)->t('AppAPI ExApp notifier');
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		// Only enabled ExApps can render notifications; the cached list is enough, as this runs for notifications of every app
		if (!in_array($notification->getApp(), array_column($this->service->getExAppsList(), 'id'), true)) {
			throw new UnknownNotificationException();
		}

		$l = $this->l10nFactory->get($notification->getApp(), $languageCode);

		$parameters = $notification->getSubjectParameters();
		if (isset($parameters['link']) && $parameters['link'] !== '') {
			$notification->setLink($parameters['link']);
		}
		$notification->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg')));

		// Empty strings are rejected on both sides: `t('')` throws since the L10N strict types
		// refactoring, and `setRichSubject('')`/`setRichMessage('')` throw an InvalidValueException.
		// A notification without a message is valid, so skip what the ExApp did not provide.
		if (isset($parameters['rich_subject'], $parameters['rich_subject_params']) && $parameters['rich_subject'] !== '') {
			$notification->setRichSubject($l->t($parameters['rich_subject']), $parameters['rich_subject_params']);
		}
		if (isset($parameters['rich_message'], $parameters['rich_message_params']) && $parameters['rich_message'] !== '') {
			$notification->setRichMessage($l->t($parameters['rich_message']), $parameters['rich_message_params']);
		}

		return $notification;
	}
}
