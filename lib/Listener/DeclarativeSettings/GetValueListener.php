<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Listener\DeclarativeSettings;

use OCA\AppAPI\Service\ExAppConfigService;
use OCA\AppAPI\Service\ExAppPreferenceService;
use OCA\AppAPI\Service\UI\SettingsService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Security\ICrypto;
use OCP\Settings\DeclarativeSettingsTypes;
use OCP\Settings\Events\DeclarativeSettingsGetValueEvent;
use Psr\Log\LoggerInterface;

/**
 * @template-implements IEventListener<Event>
 */
readonly class GetValueListener implements IEventListener {
	public function __construct(
		private SettingsService $service,
		private ExAppPreferenceService $preferenceService,
		private ExAppConfigService $configService,
		private ICrypto $crypto,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof DeclarativeSettingsGetValueEvent) {
			return;
		}

		$settingsForm = $this->service->getForm($event->getApp(), $event->getFormId());
		if ($settingsForm === null) {
			return;
		}
		$formSchema = $settingsForm->getScheme();
		$field = $settingsForm->getSchemaField($event->getFieldId());
		$isSensitive = isset($field['sensitive']) && $field['sensitive'] === true;
		if ($formSchema['section_type'] === DeclarativeSettingsTypes::SECTION_TYPE_ADMIN) {
			$existingValue = $this->configService->getAppConfig($event->getApp(), $event->getFieldId());
			if (!empty($existingValue)) {
				if ($isSensitive) {
					try {
						$decryptedValue = $this->crypto->decrypt($existingValue->getConfigvalue());
						$existingValue->setConfigvalue($decryptedValue);
					} catch (\Exception $e) {
						$this->logger->warning(sprintf('Failed to decrypt declarative setting for app %s, field %s', $event->getApp(), $event->getFieldId()), ['exception' => $e]);
						$existingValue->setConfigvalue('');
					}
				}
				$event->setValue($existingValue->getConfigvalue());
				return;
			}
		} else {
			$existingValue = $this->preferenceService->getUserConfigValues(
				$event->getUser()->getUID(),
				$event->getApp(),
				[$event->getFieldId()],
			);
			if (!empty($existingValue)) {
				if ($isSensitive) {
					try {
						$decryptedValue = $this->crypto->decrypt($existingValue[0]['configvalue']);
						$existingValue[0]['configvalue'] = $decryptedValue;
					} catch (\Exception $e) {
						$this->logger->warning('Failed to decrypt declarative setting for app ' . $event->getApp() . ', field ' . $event->getFieldId(), ['exception' => $e]);
						$existingValue[0]['configvalue'] = '';
					}
				}
				$event->setValue($existingValue[0]['configvalue']);
				return;
			}
		}

		if (isset($field['default'])) {
			if (is_array($field['default']) || is_int($field['default']) || is_float($field['default'])) {
				$default = json_encode($field['default']);
			} else {
				$default = $field['default'];
			}
		} else {
			// the settings page fails on a field without a value, and reads "" as no value for every type but checkbox
			$default = ($field['type'] ?? null) === DeclarativeSettingsTypes::CHECKBOX ? false : '';
		}
		$event->setValue($default);
	}
}
