<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Tests\php\Listener;

use OCA\AppAPI\Db\UI\SettingsForm;
use OCA\AppAPI\Listener\DeclarativeSettings\SetValueListener;
use OCA\AppAPI\Service\ExAppConfigService;
use OCA\AppAPI\Service\ExAppPreferenceService;
use OCA\AppAPI\Service\UI\SettingsService;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\Security\ICrypto;
use OCP\Settings\Events\DeclarativeSettingsSetValueEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SetValueListenerTest extends TestCase {
	private const APP_ID = 'phpunit_settings';

	#[DataProvider('saves')]
	public function testValueIsStoredOnlyThroughItsFormAndForAllowedUsers(string $formId, string $fieldId, bool $isAdmin, ?string $storedIn, ?string $refusal = null): void {
		$service = $this->createMock(SettingsService::class);
		$service->method('getForm')->willReturnCallback(
			fn (string $appId, string $formId): ?SettingsForm => $appId === self::APP_ID ? self::forms()[$formId] ?? null : null
		);
		$configService = $this->createMock(ExAppConfigService::class);
		$configService->expects($storedIn === 'app config' ? $this->once() : $this->never())
			->method('setAppConfigValue')->with(self::APP_ID, $fieldId, 'value');
		$preferenceService = $this->createMock(ExAppPreferenceService::class);
		$preferenceService->expects($storedIn === 'preference' ? $this->once() : $this->never())
			->method('setUserConfigValue')->with('alice', self::APP_ID, $fieldId, 'value');
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturnMap([['alice', $isAdmin]]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');

		$listener = new SetValueListener($service, $preferenceService, $configService,
			$this->createMock(ICrypto::class), $this->createMock(LoggerInterface::class), $groupManager);
		if ($refusal !== null) {
			// Nextcloud answers 400 for it
			$this->expectException(\InvalidArgumentException::class);
			$this->expectExceptionMessage($refusal);
		}
		$listener->handle(new DeclarativeSettingsSetValueEvent($user, self::APP_ID, $formId, $fieldId, 'value'));
	}

	public static function saves(): array {
		return [
			'admin saves an admin field' => ['admin_form', 'admin_field', true, 'app config'],
			'user saves a personal field' => ['personal_form', 'personal_field', false, 'preference'],
			'user saves a personal field whose id the ExApp sent as the JSON number 7' => ['personal_form', '7', false, 'preference'],
			'user sends a personal field id with the admin form id' => ['admin_form', 'personal_field', false, null, 'Settings form admin_form of ExApp phpunit_settings has no field personal_field'],
			'admin sends an admin field id with the personal form id' => ['personal_form', 'admin_field', true, null, 'Settings form personal_form of ExApp phpunit_settings has no field admin_field'],
			'user saves admin field 010, which Nextcloud matched loosely to personal field 10' => ['admin_form', '010', false, null, 'Settings form admin_form of ExApp phpunit_settings is for admins only'],
			'save through a form AppAPI does not have, such as one of a PHP app' => ['other_form', 'other_field', true, null],
		];
	}

	/**
	 * @return array<string, SettingsForm>
	 */
	private static function forms(): array {
		$field = fn (string|int $id): array => ['id' => $id, 'title' => $id, 'type' => 'text', 'default' => ''];
		return [
			'admin_form' => new SettingsForm(['appid' => self::APP_ID, 'formid' => 'admin_form', 'scheme' => [
				'id' => 'admin_form', 'section_type' => 'admin', 'fields' => [$field('admin_field'), $field('010')],
			]]),
			'personal_form' => new SettingsForm(['appid' => self::APP_ID, 'formid' => 'personal_form', 'scheme' => [
				'id' => 'personal_form', 'section_type' => 'personal', 'fields' => [$field('personal_field'), $field('10'), $field(7)],
			]]),
		];
	}
}
