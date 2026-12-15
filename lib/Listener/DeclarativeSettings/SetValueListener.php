<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Listener\DeclarativeSettings;

use OCA\AppAPI\Service\ExAppConfigService;
use OCA\AppAPI\Service\ExAppPreferenceService;
use OCA\AppAPI\Service\ExAppService;
use OCA\AppAPI\Service\UI\SettingsService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IGroupManager;
use OCP\Security\ICrypto;
use OCP\Settings\DeclarativeSettingsTypes;
use OCP\Settings\Events\DeclarativeSettingsSetValueEvent;
use Psr\Log\LoggerInterface;

/**
 * @template-implements IEventListener<Event>
 */
readonly class SetValueListener implements IEventListener {
	public function __construct(
		private SettingsService $service,
		private ExAppPreferenceService $preferenceService,
		private ExAppConfigService $configService,
		private ICrypto $crypto,
		private LoggerInterface $logger,
		private IGroupManager $groupManager,
		private ExAppService $exAppService,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof DeclarativeSettingsSetValueEvent || $this->exAppService->getExApp($event->getApp()) === null) {
			return;
		}

		// Nextcloud checked the user's access by the field in the forms it got, so only such a form that holds the field counts
		$settingsForm = $this->service->getShownForm($event->getApp(), $event->getFormId());
		$field = $settingsForm?->getSchemaField($event->getFieldId());
		if ($settingsForm === null || $field === null) {
			throw new \InvalidArgumentException(sprintf('Settings form %s of ExApp %s is not shown or has no field %s', $event->getFormId(), $event->getApp(), $event->getFieldId()));
		}
		$formSchema = $settingsForm->getScheme();
		// Nextcloud read the forms earlier in the request, and a registration in between can move the field to an admin form
		if ($formSchema['section_type'] === DeclarativeSettingsTypes::SECTION_TYPE_ADMIN && !$this->groupManager->isAdmin($event->getUser()->getUID())) {
			throw new \InvalidArgumentException(sprintf('Settings form %s of ExApp %s is for admins only', $event->getFormId(), $event->getApp()));
		}
		$isSensitive = isset($field['sensitive']) && $field['sensitive'] === true;
		$value = $event->getValue();
		if ($isSensitive) {
			try {
				$value = $this->crypto->encrypt($value);
			} catch (\Exception $e) {
				$this->logger->warning(
					sprintf('Failed to encrypt sensitive value for app %s, field %s', $event->getApp(), $event->getFieldId()),
					['exception' => $e, 'app' => $event->getApp()]
				);
				return;
			}
		}
		if ($formSchema['section_type'] === DeclarativeSettingsTypes::SECTION_TYPE_ADMIN) {
			$this->configService->setAppConfigValue($event->getApp(), $event->getFieldId(), $value);
		} else {
			$this->preferenceService->setUserConfigValue(
				$event->getUser()->getUID(), $event->getApp(), $event->getFieldId(), $value
			);
		}
	}
}
