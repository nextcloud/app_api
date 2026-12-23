<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Service\UI;

use OCA\AppAPI\AppInfo\Application;
use OCA\AppAPI\Db\UI\SettingsForm;
use OCA\AppAPI\Db\UI\SettingsFormMapper;
use OCA\AppAPI\Exceptions\InvalidSettingsFormException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Settings\DeclarativeSettingsTypes;
use OCP\Settings\Events\DeclarativeSettingsRegisterFormEvent;
use OCP\Settings\IDeclarativeManager;
use Psr\Log\LoggerInterface;

class SettingsService {
	private const LOCK_PREFIX = 'app_api/settings_forms/';
	private const HIDDEN_FORMS_TTL = 86400;
	private const ID_MAX_LENGTH = 64;
	private const HTML_ID_UNSAFE = '/["&\x00-\x1F\x7F]/';
	private const FIELD_TYPES = [
		DeclarativeSettingsTypes::TEXT, DeclarativeSettingsTypes::PASSWORD, DeclarativeSettingsTypes::EMAIL,
		DeclarativeSettingsTypes::TEL, DeclarativeSettingsTypes::URL, DeclarativeSettingsTypes::NUMBER,
		DeclarativeSettingsTypes::CHECKBOX, DeclarativeSettingsTypes::MULTI_CHECKBOX, DeclarativeSettingsTypes::RADIO,
		DeclarativeSettingsTypes::SELECT, DeclarativeSettingsTypes::MULTI_SELECT,
	];
	private const OPTION_TYPES = [
		DeclarativeSettingsTypes::SELECT, DeclarativeSettingsTypes::MULTI_SELECT,
		DeclarativeSettingsTypes::RADIO, DeclarativeSettingsTypes::MULTI_CHECKBOX,
	];

	private ?ICache $cache = null;
	private ?IDeclarativeManager $checkManager = null;
	/** @var array<string, list<string>> forms left out in this process, by the key of their set of forms */
	private array $hiddenFormIds = [];

	public function __construct(
		ICacheFactory $cacheFactory,
		private readonly SettingsFormMapper $mapper,
		private readonly IDeclarativeManager $declarativeManager,
		private readonly ILockingProvider $lockingProvider,
		private readonly LoggerInterface $logger,
		private readonly int $lockAttempts = 50,
	) {
		if ($cacheFactory->isAvailable()) {
			$this->cache = $cacheFactory->createDistributed(Application::APP_ID . '/ex_settings_forms');
		}
	}

	/**
	 * @throws InvalidSettingsFormException when Nextcloud cannot show the form
	 */
	public function registerForm(
		string $appId,
		array $formScheme,
	): ?SettingsForm {
		$lock = self::LOCK_PREFIX . $appId;
		try {
			$this->acquireLock($lock);
		} catch (LockedException $e) {
			$this->logger->error(sprintf('Failed to register a settings form of ExApp %s: %s', $appId, $e->getMessage()), ['exception' => $e]);
			return null;
		}
		// one registration of the ExApp at a time, so registrations of the same form do not collide on its row
		try {
			$formScheme = $this->prepareScheme($appId, $formScheme);
			// the newest registration wins on the settings pages, so the other forms of the ExApp cannot hide this one
			$this->checkSchemeWithServer($appId, $formScheme);
			$settingsForm = $this->mapper->insertAsNewest(new SettingsForm([
				'appid' => $appId,
				'formid' => $formScheme['id'],
				'scheme' => $formScheme,
			]));
			$this->resetCacheEnabled();
		} catch (InvalidSettingsFormException $e) {
			$this->logger->warning(sprintf('Settings form of ExApp %s was rejected: %s', $appId, $e->getMessage()), ['app' => $appId]);
			throw $e;
		} catch (Exception $e) {
			$this->logger->error(
				sprintf('Failed to register ExApp %s Settings Form %s. Error: %s', $appId, $formScheme['id'] ?? '', $e->getMessage()), ['exception' => $e]
			);
			return null;
		} finally {
			$this->lockingProvider->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
		return $settingsForm;
	}

	public function unregisterForm(string $appId, string $formId): ?SettingsForm {
		try {
			$settingsForm = $this->getForm($appId, $formId);
			if ($settingsForm !== null) {
				// by its ids, as a cached row id is stale once the form is registered again
				$this->mapper->deleteByAppidFormid($appId, $formId);
				$this->resetCacheEnabled();
				return $settingsForm;
			}
		} catch (Exception $e) {
			$this->logger->error(sprintf('Failed to unregister ExApp %s Settings Form %s. Error: %s', $appId, $formId, $e->getMessage()), ['exception' => $e]);
		}
		return null;
	}

	/**
	 * Get list of registered Settings Forms (only for enabled ExApps)
	 *
	 * @return SettingsForm[]
	 */
	public function getRegisteredForms(): array {
		try {
			$cacheKey = '/ex_settings_forms';
			$records = $this->cache?->get($cacheKey);
			if ($records === null) {
				$records = $this->mapper->findAllEnabled();
				$this->cache?->set($cacheKey, $records, Application::CACHE_TTL);
			}
			return array_map(function ($record) {
				return new SettingsForm($record);
			}, $records);
		} catch (Exception) {
			return [];
		}
	}

	public function getForm(string $appId, string $formId): ?SettingsForm {
		foreach ($this->getRegisteredForms() as $form) {
			if (($form->getAppid() === $appId) && ($form->getFormid() === $formId)) {
				return $form;
			}
		}
		try {
			return $this->mapper->findByAppidFormId($appId, $formId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception) {
			return null;
		}
	}

	public function unregisterExAppForms(string $appId): int {
		try {
			$result = $this->mapper->removeAllByAppId($appId);
		} catch (Exception) {
			$result = -1;
		}
		$this->resetCacheEnabled();
		return $result;
	}

	public function resetCacheEnabled(): void {
		$this->cache?->remove('/ex_settings_forms');
	}

	/**
	 * Gives Nextcloud the stored forms of the enabled ExApps, leaving out and logging those it cannot show
	 */
	public function registerSchemas(DeclarativeSettingsRegisterFormEvent $event): void {
		// the copy for the checks is taken before the first ExApp form reaches Nextcloud
		$this->getCheckManager();
		$formsByApp = [];
		foreach ($this->getRegisteredForms() as $form) {
			$formsByApp[$form->getAppid()][] = $form;
		}
		foreach ($formsByApp as $appId => $forms) {
			$appId = (string)$appId;
			$hidden = $this->getHiddenFormIds($appId, $forms);
			foreach ($forms as $form) {
				if (in_array($form->getFormid(), $hidden, true)) {
					continue;
				}
				try {
					$event->registerSchema($appId, $this->prepareScheme($appId, $form->getScheme()));
				} catch (\Throwable $e) {
					// the form passed the check on a copy of the manager, a form Nextcloud refuses all the same is left out too
					$this->logger->warning(sprintf('Settings form %s of ExApp %s is not shown: %s', $form->getFormid(), $appId, $e->getMessage()), ['app' => $appId]);
				}
			}
		}
	}

	/**
	 * Returns the stored form if Nextcloud got it for the settings pages: its ExApp is enabled and the form is not left out
	 */
	public function getShownForm(string $appId, string $formId): ?SettingsForm {
		$forms = array_values(array_filter($this->getRegisteredForms(), fn (SettingsForm $form): bool => $form->getAppid() === $appId));
		foreach ($forms as $form) {
			if ($form->getFormid() === $formId) {
				return in_array($formId, $this->getHiddenFormIds($appId, $forms), true) ? null : $form;
			}
		}
		return null;
	}

	/**
	 * Forms of the ExApp that Nextcloud cannot show, each logged once per set of forms while a memcache keeps the result
	 *
	 * @param SettingsForm[] $forms all stored forms of the ExApp, oldest first
	 * @return list<string>
	 */
	private function getHiddenFormIds(string $appId, array $forms): array {
		// which forms cannot be shown depends on all forms of the ExApp; the memcache prefix changes with the AppAPI version
		$key = '/ex_settings_forms_hidden/' . md5(serialize([$appId, array_map(
			fn (SettingsForm $form): array => [$form->getFormid(), $form->getScheme()], $forms
		)]));
		if (isset($this->hiddenFormIds[$key])) {
			return $this->hiddenFormIds[$key];
		}
		$hidden = $this->cache?->get($key);
		if (is_array($hidden)) {
			return $this->hiddenFormIds[$key] = $hidden;
		}
		$hidden = [];
		$fieldForms = [];
		// the newest registration wins: a form loses the field ids that a newer form of the ExApp uses
		foreach (array_reverse($forms) as $form) {
			try {
				$scheme = $this->prepareScheme($appId, $form->getScheme());
				$this->checkSchemeWithServer($appId, $scheme);
				$fieldIds = array_values(array_filter(array_map(
					fn ($field) => is_array($field) ? ($field['id'] ?? null) : null, $scheme['fields']
				), 'is_string'));
				foreach ($fieldIds as $fieldId) {
					if (isset($fieldForms[$fieldId])) {
						throw new InvalidSettingsFormException(sprintf('field %s is in the newer form %s', $fieldId, $fieldForms[$fieldId]));
					}
				}
				foreach ($fieldIds as $fieldId) {
					$fieldForms[$fieldId] = $form->getFormid();
				}
			} catch (\Throwable $e) {
				$hidden[] = $form->getFormid();
				$this->logger->warning(sprintf('Settings form %s of ExApp %s is not shown: %s', $form->getFormid(), $appId, $e->getMessage()), ['app' => $appId]);
			}
		}
		$this->cache?->set($key, $hidden, self::HIDDEN_FORMS_TTL);
		return $this->hiddenFormIds[$key] = $hidden;
	}

	private function getCheckManager(): IDeclarativeManager {
		// a copy without ExApp forms, as this service gives them to Nextcloud only after taking it
		return $this->checkManager ??= clone $this->declarativeManager;
	}

	/**
	 * Returns the scheme as it is given to Nextcloud
	 *
	 * @throws InvalidSettingsFormException when the settings pages cannot show the form
	 */
	public function prepareScheme(string $appId, array $formScheme): array {
		// the settings page writes "<appid>_<formid>" unescaped into an HTML id attribute and finds the form by that id
		if (preg_match(self::HTML_ID_UNSAFE, $appId) !== 0) {
			throw new InvalidSettingsFormException('ExApp ids with a double quote, "&" or a control character cannot show settings forms');
		}
		$formId = $formScheme['id'] ?? null;
		if (!is_string($formId) || preg_match(self::HTML_ID_UNSAFE, $formId) !== 0) {
			throw new InvalidSettingsFormException('Form id must be a string without double quotes, "&" or control characters');
		}
		// the formid column holds 64 characters
		if (mb_strlen($formId) > self::ID_MAX_LENGTH) {
			throw new InvalidSettingsFormException(sprintf('Form id must have at most %d characters', self::ID_MAX_LENGTH));
		}
		// Nextcloud's registerSchema() answers only "Invalid schema", so its checks are repeated here with the reason
		if (!in_array($formScheme['section_type'] ?? null, [DeclarativeSettingsTypes::SECTION_TYPE_ADMIN, DeclarativeSettingsTypes::SECTION_TYPE_PERSONAL], true)) {
			throw new InvalidSettingsFormException(sprintf('Form %s: section_type must be admin or personal', $formId));
		}
		if (!isset($formScheme['section_id'])) {
			throw new InvalidSettingsFormException(sprintf('Form %s: section_id is missing', $formId));
		}
		// Nextcloud finds the forms of a section by comparing their section_id with its string id
		if (!is_string($formScheme['section_id'])) {
			throw new InvalidSettingsFormException(sprintf('Form %s: section_id must be a string', $formId));
		}
		if (!isset($formScheme['title'])) {
			throw new InvalidSettingsFormException(sprintf('Form %s: title is missing', $formId));
		}
		if (!self::isText($formScheme['title'])) {
			throw new InvalidSettingsFormException(sprintf('Form %s: title must be a string or a number', $formId));
		}
		// without a priority every settings page logs PHP warnings
		$formScheme['priority'] ??= 50;
		if (!is_numeric($formScheme['priority']) && !is_bool($formScheme['priority'])) {
			throw new InvalidSettingsFormException(sprintf('Form %s: priority must be a number', $formId));
		}
		$formScheme['priority'] = (int)$formScheme['priority'];
		// AppAPI stores the values of every field
		$formScheme['storage_type'] = DeclarativeSettingsTypes::STORAGE_TYPE_EXTERNAL;
		if (!isset($formScheme['fields']) || !is_array($formScheme['fields']) || !array_is_list($formScheme['fields'])) {
			throw new InvalidSettingsFormException(sprintf('Form %s: fields must be a list', $formId));
		}
		$fieldTypes = [];
		foreach ($formScheme['fields'] as $key => $field) {
			if (!is_array($field)) {
				throw new InvalidSettingsFormException(sprintf('Form %s: field number %d must be an object', $formId, $key + 1));
			}
			if (!isset($field['id'])) {
				throw new InvalidSettingsFormException(sprintf('Form %s: field number %d has no id', $formId, $key + 1));
			}
			if (!is_string($field['id'])) {
				throw new InvalidSettingsFormException(sprintf('Form %s: the id of field number %d must be a string', $formId, $key + 1));
			}
			$fieldId = $field['id'];
			// the value of a field is stored under its id as a config key of at most 64 bytes
			if (strlen($fieldId) > self::ID_MAX_LENGTH) {
				throw new InvalidSettingsFormException(sprintf('Form %s: the id of field number %d must have at most %d bytes', $formId, $key + 1, self::ID_MAX_LENGTH));
			}
			if (!isset($field['title'])) {
				throw new InvalidSettingsFormException(sprintf('Form %s: field %s has no title', $formId, $fieldId));
			}
			if (!self::isText($field['title'])) {
				throw new InvalidSettingsFormException(sprintf('Form %s: the title of field %s must be a string or a number', $formId, $fieldId));
			}
			if (!isset($field['type'])) {
				throw new InvalidSettingsFormException(sprintf('Form %s: field %s has no type', $formId, $fieldId));
			}
			$type = $field['type'];
			if (!in_array($type, self::FIELD_TYPES, true)) {
				throw new InvalidSettingsFormException(sprintf('Form %s: field %s has the unsupported type %s; use one of %s',
					$formId, $fieldId, json_encode($type, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), implode(', ', self::FIELD_TYPES)));
			}
			// fields with the same id share one value, which the settings page reads by the type of each field
			if (($fieldTypes[$fieldId] ?? $type) !== $type) {
				throw new InvalidSettingsFormException(sprintf('Form %s: field %s is repeated with another type', $formId, $fieldId));
			}
			$fieldTypes[$fieldId] = $type;
			if (($field['sensitive'] ?? null) === true && !in_array($type, [DeclarativeSettingsTypes::TEXT, DeclarativeSettingsTypes::PASSWORD], true)) {
				throw new InvalidSettingsFormException(sprintf('Form %s: field %s can be sensitive only if its type is text or password', $formId, $fieldId));
			}
			if (in_array($type, self::OPTION_TYPES, true) && !isset($field['options'])) {
				throw new InvalidSettingsFormException(sprintf('Form %s: field %s has no options', $formId, $fieldId));
			}
			if (in_array($type, self::OPTION_TYPES, true)
				&& (!is_array($field['options']) || !array_is_list($field['options']))) {
				throw new InvalidSettingsFormException(sprintf('Form %s: options of field %s must be a list', $formId, $fieldId));
			}
			// the settings page reads each option: the value of radio and multi-checkbox fields, and the search of select fields
			if (in_array($type, self::OPTION_TYPES, true) && in_array(null, $field['options'], true)) {
				throw new InvalidSettingsFormException(sprintf('Form %s: options of field %s must not be null', $formId, $fieldId));
			}
			// it parses a string value of multi-select and multi-checkbox fields as JSON
			$default = $field['default'] ?? null;
			if (in_array($type, [DeclarativeSettingsTypes::MULTI_SELECT, DeclarativeSettingsTypes::MULTI_CHECKBOX], true)
				&& is_string($default) && $default !== '' && !json_validate($default)) {
				throw new InvalidSettingsFormException(sprintf('Form %s: the default of field %s must be JSON', $formId, $fieldId));
			}
			// and looks up each option in the parsed value of a multi-checkbox field, which fails on null
			if ($type === DeclarativeSettingsTypes::MULTI_CHECKBOX && is_string($default) && $default !== '' && json_decode($default) === null) {
				throw new InvalidSettingsFormException(sprintf('Form %s: the default of field %s must not be "null"', $formId, $fieldId));
			}
			unset($formScheme['fields'][$key]['storage_type']);
		}
		return $formScheme;
	}

	/**
	 * The settings page shows a title that is a number as well
	 */
	private static function isText(mixed $value): bool {
		return is_string($value) || is_int($value) || is_float($value);
	}

	/**
	 * Runs Nextcloud's check, registerSchema(), on the form alone, so a check that Nextcloud adds later refuses the form too
	 *
	 * @throws InvalidSettingsFormException when Nextcloud rejects the form
	 */
	private function checkSchemeWithServer(string $appId, array $formScheme): void {
		$manager = clone $this->getCheckManager();
		try {
			$manager->registerSchema($appId, $formScheme);
		} catch (\Throwable $e) {
			throw new InvalidSettingsFormException(sprintf('Form %s: %s', $formScheme['id'], $e->getMessage()), 0, $e);
		}
	}

	/**
	 * @throws LockedException when another registration of the ExApp holds the lock for too long
	 */
	private function acquireLock(string $lock): void {
		for ($attempt = 1; ; $attempt++) {
			try {
				$this->lockingProvider->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
				return;
			} catch (LockedException $e) {
				if ($attempt >= $this->lockAttempts) {
					throw $e;
				}
				usleep(100000);
			}
		}
	}
}
