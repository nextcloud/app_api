<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Tests\php\Listener;

use OC\Memcache\ArrayCache;
use OCA\AppAPI\Db\UI\SettingsForm;
use OCA\AppAPI\Db\UI\SettingsFormMapper;
use OCA\AppAPI\Listener\DeclarativeSettings\RegisterDeclarativeSettingsListener;
use OCA\AppAPI\Listener\DeclarativeSettings\SetValueListener;
use OCA\AppAPI\Service\ExAppConfigService;
use OCA\AppAPI\Service\ExAppPreferenceService;
use OCA\AppAPI\Service\ExAppService;
use OCA\AppAPI\Service\UI\SettingsService;
use OCA\AppAPI\Tests\php\Controller\RegistersFakeExAppTrait;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\ICacheFactory;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\Security\ICrypto;
use OCP\Server;
use OCP\Settings\Events\DeclarativeSettingsRegisterFormEvent;
use OCP\Settings\Events\DeclarativeSettingsSetValueEvent;
use OCP\Settings\IDeclarativeManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Stored forms reach the settings pages through this listener, including forms stored before AppAPI checked them.
 */
#[Group('DB')]
class RegisterDeclarativeSettingsListenerTest extends TestCase {
	use RegistersFakeExAppTrait;

	private const GOOD_APP_ID = 'phpunit_forms_good';
	private const GOOD_PORT = 19020;
	private const BAD_APP_ID = 'phpunit_forms_bad';
	private const BAD_PORT = 19021;
	private const DIGIT_APP_ID = '3dphpunit_forms';
	private const DIGIT_PORT = 19022;
	private const SECTION = 'phpunit_forms_section';

	private SettingsFormMapper $mapper;
	private SettingsService $service;
	/** @var list<string> warnings logged about the forms of the test ExApps */
	private array $warnings = [];

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = Server::get(SettingsFormMapper::class);
		$this->service = $this->newService();
		$this->insertFakeExApp(self::GOOD_APP_ID, self::GOOD_PORT);
		$this->insertFakeExApp(self::BAD_APP_ID, self::BAD_PORT);
		$this->service->unregisterExAppForms(self::GOOD_APP_ID);
		$this->service->unregisterExAppForms(self::BAD_APP_ID);
		$this->storeForm(self::GOOD_APP_ID, self::scheme('good_form', 'good_field'));
	}

	protected function tearDown(): void {
		Server::get(ExAppConfigService::class)->deleteAppConfigValues(['admin_field', 'personal_field'], self::BAD_APP_ID);
		Server::get(ExAppPreferenceService::class)->deleteUserConfigValues(['personal_field'], 'phpunit_forms_user', self::BAD_APP_ID);
		foreach ([self::GOOD_APP_ID, self::BAD_APP_ID, self::DIGIT_APP_ID] as $appId) {
			$this->service->unregisterExAppForms($appId);
			$this->deleteFakeExApp($appId);
		}
		Server::get(SettingsService::class)->resetCacheEnabled();
		parent::tearDown();
	}

	/**
	 * Builds the service as the container does, with a logger that records the warnings and, if given, a cache
	 */
	private function newService(?ArrayCache $cache = null): SettingsService {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message): void {
			if (str_contains($message, 'phpunit_forms')) {
				$this->warnings[] = $message;
			}
		});
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('isAvailable')->willReturn($cache !== null);
		if ($cache !== null) {
			$cacheFactory->method('createDistributed')->willReturn($cache);
		}
		$args = [];
		foreach ((new \ReflectionMethod(SettingsService::class, '__construct'))->getParameters() as $parameter) {
			if ($parameter->isDefaultValueAvailable()) {
				break;
			}
			$type = (string)$parameter->getType();
			$args[] = match ($type) {
				LoggerInterface::class => $logger,
				ICacheFactory::class => $cacheFactory,
				default => Server::get($type),
			};
		}
		return new SettingsService(...$args);
	}

	private static function scheme(string $formId, string $fieldId): array {
		return [
			'id' => $formId,
			'priority' => 50,
			'section_type' => 'personal',
			'section_id' => self::SECTION,
			'storage_type' => 'external',
			'title' => 'Form ' . $formId,
			'fields' => [[
				'id' => $fieldId,
				'title' => 'Field ' . $fieldId,
				'type' => 'text',
				'default' => '',
			]],
		];
	}

	/**
	 * Stores the form as AppAPI did before it checked forms on registration
	 */
	private function storeForm(string $appId, array $scheme): void {
		$this->mapper->insert(new SettingsForm([
			'appid' => $appId,
			'formid' => (string)$scheme['id'],
			'scheme' => $scheme,
		]));
		$this->service->resetCacheEnabled();
		Server::get(SettingsService::class)->resetCacheEnabled();
	}

	/**
	 * @return array<string, array<string, mixed>> field values by field id, by "<app>/<form id>" of the forms a user gets on the section page
	 */
	private function loadForms(): array {
		// a manager without the schemas this process may have loaded already
		$manager = clone Server::get(IDeclarativeManager::class);
		$listener = new RegisterDeclarativeSettingsListener($this->service);
		$listener->handle(new DeclarativeSettingsRegisterFormEvent($manager));

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('phpunit_forms_user');
		$forms = [];
		foreach ($manager->getFormsWithValues($user, 'personal', self::SECTION) as $form) {
			$forms[$form['app'] . '/' . $form['id']] = array_column($form['fields'], 'value', 'id');
		}
		return $forms;
	}

	/**
	 * Saves a value as Nextcloud hands it to AppAPI, after it checked the user's access by the field
	 *
	 * @return string|null why AppAPI refused the save, which Nextcloud answers with 400
	 */
	private function save(string $formId, string $fieldId, string $value, bool $asAdmin = false, string $appId = self::BAD_APP_ID): ?string {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('phpunit_forms_user');
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->with('phpunit_forms_user')->willReturn($asAdmin);
		$listener = new SetValueListener($this->service, Server::get(ExAppPreferenceService::class),
			Server::get(ExAppConfigService::class), Server::get(ICrypto::class), Server::get(LoggerInterface::class), $groupManager,
			Server::get(ExAppService::class));
		try {
			$listener->handle(new DeclarativeSettingsSetValueEvent($user, $appId, $formId, $fieldId, $value));
		} catch (\InvalidArgumentException $e) {
			return $e->getMessage();
		}
		return null;
	}

	private static function adminConfig(string $key): mixed {
		return Server::get(ExAppConfigService::class)->getAppConfig(self::BAD_APP_ID, $key)?->getConfigvalue();
	}

	private static function userPreference(string $key): mixed {
		return Server::get(ExAppPreferenceService::class)->getUserConfigValues('phpunit_forms_user', self::BAD_APP_ID, [$key])[0]['configvalue'] ?? null;
	}

	/**
	 * @return list<string>
	 */
	private function formsOf(string $appId, array $forms): array {
		return array_values(array_filter(array_keys($forms), fn (string $form): bool => str_starts_with($form, $appId . '/')));
	}

	public static function formsNextcloudCannotShow(): array {
		$unsupportedType = self::scheme('bad_form', 'bad_field');
		$unsupportedType['fields'][0]['type'] = 'textarea';
		$sensitiveCheckbox = self::scheme('bad_form', 'bad_field');
		$sensitiveCheckbox['fields'][0] = ['id' => 'bad_field', 'title' => 'Use key', 'type' => 'checkbox', 'default' => false, 'sensitive' => true];
		$intFieldId = self::scheme('bad_form', 'bad_field');
		$intFieldId['fields'][0]['id'] = 7;
		$textPriority = self::scheme('bad_form', 'bad_field');
		$textPriority['priority'] = 'high';
		$fieldsObject = self::scheme('bad_form', 'bad_field');
		$fieldsObject['fields'] = ['bad_field' => $fieldsObject['fields'][0]];
		return [
			'unsupported field type' => [[$unsupportedType], 'Form bad_form: field bad_field has the unsupported type "textarea"'],
			'sensitive checkbox' => [[$sensitiveCheckbox], 'Form bad_form: field bad_field can be sensitive only if its type is text or password'],
			'field id of a newer form' => [[self::scheme('bad_form', 'bad_field'), self::scheme('bad_form_2', 'bad_field')], 'field bad_field is in the newer form bad_form_2'],
			'field id that is not a string' => [[$intFieldId], 'the id of field number 1 must be a string'],
			'priority that is not a number' => [[$textPriority], 'priority must be a number'],
			'form id that ends the HTML attribute' => [[self::scheme('bad"><!--', 'bad_field')], 'Form id must be'],
			'fields that are not a list' => [[$fieldsObject], 'fields must be a list'],
		];
	}

	#[DataProvider('formsNextcloudCannotShow')]
	public function testFormNextcloudCannotShowIsLeftOut(array $badSchemes, string $reason): void {
		foreach ($badSchemes as $scheme) {
			$this->storeForm(self::BAD_APP_ID, $scheme);
		}

		$forms = $this->loadForms();

		self::assertArrayHasKey(self::GOOD_APP_ID . '/good_form', $forms);
		// of two forms with the same field id, the newer one is shown
		$expected = count($badSchemes) > 1 ? [self::BAD_APP_ID . '/bad_form_2'] : [];
		self::assertSame($expected, $this->formsOf(self::BAD_APP_ID, $forms));
		self::assertCount(1, $this->warnings);
		self::assertStringContainsString('of ExApp ' . self::BAD_APP_ID . ' is not shown: ', $this->warnings[0]);
		self::assertStringContainsString($reason, $this->warnings[0]);
	}

	public function testStoredFormWithIdsThePageFindsIsShown(): void {
		// the page finds a form with getElementById(), which matches any id the HTML keeps as written
		$this->insertFakeExApp(self::DIGIT_APP_ID, self::DIGIT_PORT);
		$this->storeForm(self::DIGIT_APP_ID, self::scheme('main.v2:a b', 'digit_field'));

		$forms = $this->loadForms();

		self::assertSame([self::DIGIT_APP_ID . '/main.v2:a b'], $this->formsOf(self::DIGIT_APP_ID, $forms));
		self::assertSame([], $this->warnings);
	}

	public function testFieldStorageTypeOfStoredFormIsIgnored(): void {
		$scheme = self::scheme('bad_form', 'bad_field');
		$scheme['fields'][0]['storage_type'] = 'remote';
		$this->storeForm(self::BAD_APP_ID, $scheme);

		$forms = $this->loadForms();

		self::assertSame([self::BAD_APP_ID . '/bad_form'], $this->formsOf(self::BAD_APP_ID, $forms));
		self::assertSame([], $this->warnings);
	}

	public function testFieldWithoutDefaultStartsEmpty(): void {
		$options = [['name' => 'A', 'value' => 'a'], ['name' => 'B', 'value' => 'b']];
		$scheme = self::scheme('no_default', 'text');
		$scheme['fields'] = [
			['id' => 'text', 'title' => 'Text', 'type' => 'text'],
			['id' => 'null_default', 'title' => 'Null', 'type' => 'text', 'default' => null],
			['id' => 'number', 'title' => 'Number', 'type' => 'number'],
			['id' => 'checkbox', 'title' => 'Checkbox', 'type' => 'checkbox'],
			['id' => 'multi_checkbox', 'title' => 'Multi checkbox', 'type' => 'multi-checkbox', 'options' => $options],
			['id' => 'select', 'title' => 'Select', 'type' => 'select', 'options' => $options],
			['id' => 'multi_select', 'title' => 'Multi select', 'type' => 'multi-select', 'options' => $options],
			['id' => 'radio', 'title' => 'Radio', 'type' => 'radio', 'options' => $options],
		];
		$this->storeForm(self::BAD_APP_ID, $scheme);

		$forms = $this->loadForms();

		self::assertSame([
			'text' => '', 'null_default' => '', 'number' => '', 'checkbox' => false,
			'multi_checkbox' => '', 'select' => '', 'multi_select' => '', 'radio' => '',
		], $forms[self::BAD_APP_ID . '/no_default']);
	}

	public function testStoredFormOfDisabledExAppIsLeftOutAfterEnable(): void {
		$this->deleteFakeExApp(self::BAD_APP_ID);
		$this->insertFakeExApp(self::BAD_APP_ID, self::BAD_PORT, enabled: 0);
		$badScheme = self::scheme('bad_form', 'bad_field');
		$badScheme['fields'][0]['type'] = 'textarea';
		$this->storeForm(self::BAD_APP_ID, $badScheme);
		$this->storeForm(self::BAD_APP_ID, self::scheme('valid_form', 'valid_field'));
		self::assertSame([], $this->formsOf(self::BAD_APP_ID, $this->loadForms()));
		self::assertSame([], $this->warnings);

		$exAppService = Server::get(ExAppService::class);
		$exAppService->enableExAppInternal($exAppService->getExApp(self::BAD_APP_ID));
		$this->service->resetCacheEnabled();
		$forms = $this->loadForms();

		self::assertArrayHasKey(self::GOOD_APP_ID . '/good_form', $forms);
		self::assertSame([self::BAD_APP_ID . '/valid_form'], $this->formsOf(self::BAD_APP_ID, $forms));
		self::assertCount(1, $this->warnings);
		self::assertStringContainsString('Settings form bad_form of ExApp ' . self::BAD_APP_ID . ' is not shown', $this->warnings[0]);
	}

	public function testUnregisteringTheFormThatHidAnotherShowsIt(): void {
		$this->service = $this->newService(new ArrayCache());
		$this->storeForm(self::BAD_APP_ID, self::scheme('first', 'shared_field'));
		$this->storeForm(self::BAD_APP_ID, self::scheme('second', 'shared_field'));
		self::assertSame([self::BAD_APP_ID . '/second'], $this->formsOf(self::BAD_APP_ID, $this->loadForms()));
		// the hidden form is logged once, not on every settings page
		self::assertSame([self::BAD_APP_ID . '/second'], $this->formsOf(self::BAD_APP_ID, $this->loadForms()));
		self::assertSame(['Settings form first of ExApp ' . self::BAD_APP_ID . ' is not shown: field shared_field is in the newer form second'], $this->warnings);

		$this->service->unregisterForm(self::BAD_APP_ID, 'second');

		self::assertSame([self::BAD_APP_ID . '/first'], $this->formsOf(self::BAD_APP_ID, $this->loadForms()));
		self::assertCount(1, $this->warnings);
	}

	public function testAFieldMovedToAnotherFormNeverBlocksTheExApp(): void {
		// version 1 has x in the first form, version 2 moves it to the second form and registers that one first
		$first = self::scheme('first', 'keep_field');
		$first['fields'][] = ['id' => 'x', 'title' => 'X', 'type' => 'text', 'default' => ''];
		$this->service->registerForm(self::BAD_APP_ID, $first);
		$this->service->registerForm(self::BAD_APP_ID, self::scheme('second', 'y'));

		$second = self::scheme('second', 'y');
		$second['fields'][] = ['id' => 'x', 'title' => 'X', 'type' => 'text', 'default' => ''];
		$this->service->registerForm(self::BAD_APP_ID, $second);
		self::assertSame([self::BAD_APP_ID . '/second'], $this->formsOf(self::BAD_APP_ID, $this->loadForms()));

		$this->service->registerForm(self::BAD_APP_ID, self::scheme('first', 'keep_field'));
		self::assertEqualsCanonicalizing([self::BAD_APP_ID . '/first', self::BAD_APP_ID . '/second'], $this->formsOf(self::BAD_APP_ID, $this->loadForms()));
	}

	public function testAFormThePageShowsCanBeRegisteredAgainUnchanged(): void {
		$older = self::scheme('older', 'shared_field');
		$newer = self::scheme('newer', 'shared_field');
		$newer['fields'][] = ['id' => 'other_field', 'title' => 'Other', 'type' => 'text', 'default' => ''];
		$this->storeForm(self::BAD_APP_ID, $older);
		$this->storeForm(self::BAD_APP_ID, $newer);
		self::assertSame([self::BAD_APP_ID . '/newer'], $this->formsOf(self::BAD_APP_ID, $this->loadForms()));

		$this->service->registerForm(self::BAD_APP_ID, $newer);
		self::assertSame([self::BAD_APP_ID . '/newer'], $this->formsOf(self::BAD_APP_ID, $this->loadForms()));

		// registering the hidden form again makes it the newest one
		$this->service->registerForm(self::BAD_APP_ID, $older);
		self::assertSame([self::BAD_APP_ID . '/older'], $this->formsOf(self::BAD_APP_ID, $this->loadForms()));
	}

	public function testDefaultIsShownAsGiven(): void {
		$scheme = self::scheme('defaults', 'text');
		$scheme['fields'] = [
			['id' => 'text', 'title' => 'Text', 'type' => 'text', 'default' => '0123'],
			['id' => 'number', 'title' => 'Number', 'type' => 'number', 'default' => '10'],
			['id' => 'int', 'title' => 'Int', 'type' => 'number', 'default' => 7],
		];
		$this->storeForm(self::BAD_APP_ID, $scheme);

		self::assertSame(['text' => '0123', 'number' => '10', 'int' => '7'], $this->loadForms()[self::BAD_APP_ID . '/defaults']);
	}

	public function testSavingAFieldThroughAnotherFormIsRefused(): void {
		$admin = self::scheme('admin_form', 'admin_field');
		$admin['section_type'] = 'admin';
		$this->storeForm(self::BAD_APP_ID, $admin);
		$this->storeForm(self::BAD_APP_ID, self::scheme('personal_form', 'personal_field'));

		self::assertStringContainsString('is not shown or has no field personal_field', $this->save('admin_form', 'personal_field', 'from a user'));
		self::assertStringContainsString('is not shown or has no field admin_field', $this->save('personal_form', 'admin_field', 'from the admin', asAdmin: true));
		self::assertNull($this->save('personal_form', 'personal_field', 'through its form'));

		self::assertNull(self::adminConfig('personal_field'));
		self::assertSame('through its form', self::userPreference('personal_field'));
	}

	public function testSavingThroughAFormThatIsLeftOutIsRefused(): void {
		// the newer personal form takes the field of the admin form, which is left out
		$admin = self::scheme('admin_form', 'admin_field');
		$admin['section_type'] = 'admin';
		$this->storeForm(self::BAD_APP_ID, $admin);
		$this->storeForm(self::BAD_APP_ID, self::scheme('personal_form', 'admin_field'));

		self::assertStringContainsString('is not shown', $this->save('admin_form', 'admin_field', 'from the admin', asAdmin: true));

		self::assertNull(self::adminConfig('admin_field'));
	}

	public function testSavingAnAdminFieldNeedsAnAdmin(): void {
		$admin = self::scheme('admin_form', 'admin_field');
		$admin['section_type'] = 'admin';
		$this->storeForm(self::BAD_APP_ID, $admin);

		self::assertStringContainsString('is for admins only', $this->save('admin_form', 'admin_field', 'from a user'));
		self::assertNull(self::adminConfig('admin_field'));

		self::assertNull($this->save('admin_form', 'admin_field', 'from the admin', asAdmin: true));
		self::assertSame('from the admin', self::adminConfig('admin_field'));
	}

	public function testSavingAValueOfAnotherAppIsLeftToThatApp(): void {
		// Nextcloud sends AppAPI the values of PHP apps' declarative forms too
		self::assertNull($this->save('mail-provider-support', 'mail_providers_enabled', '1', appId: 'settings'));
	}

	public function testSavingIntoAFormOfAnExAppDisabledDuringTheRequestIsRefused(): void {
		$this->storeForm(self::BAD_APP_ID, self::scheme('personal_form', 'personal_field'));
		$exAppService = Server::get(ExAppService::class);
		$exAppService->disableExAppInternal($exAppService->getExApp(self::BAD_APP_ID));
		$this->service->resetCacheEnabled();

		self::assertStringContainsString('is not shown', $this->save('personal_form', 'personal_field', 'after the disable'));
		self::assertNull(self::userPreference('personal_field'));
	}

	public function testLeftOutFormIsLoggedOnceForAllRequests(): void {
		$cache = new ArrayCache();
		$this->storeForm(self::BAD_APP_ID, self::scheme('first', 'shared_field'));
		$this->storeForm(self::BAD_APP_ID, self::scheme('second', 'shared_field'));
		$this->service = $this->newService($cache);
		$this->loadForms();

		// each request builds the service anew
		$this->service = $this->newService($cache);

		self::assertSame([self::BAD_APP_ID . '/second'], $this->formsOf(self::BAD_APP_ID, $this->loadForms()));
		self::assertCount(1, $this->warnings);
	}

	public function testLeftOutFormFollowsAFieldMovedByAnUpdate(): void {
		$cache = new ArrayCache();
		$this->service = $this->newService($cache);
		$this->service->registerForm(self::BAD_APP_ID, self::scheme('first', 'moved_field'));
		$this->service->registerForm(self::BAD_APP_ID, self::scheme('second', 'other_field'));
		self::assertSame([self::BAD_APP_ID . '/first', self::BAD_APP_ID . '/second'], $this->formsOf(self::BAD_APP_ID, $this->loadForms()));

		$this->service->registerForm(self::BAD_APP_ID, self::scheme('second', 'moved_field'));

		self::assertSame([self::BAD_APP_ID . '/second'], $this->formsOf(self::BAD_APP_ID, $this->loadForms()));
	}

	public function testUnregisterDeletesTheFormRegisteredAgainAfterTheCacheWasFilled(): void {
		$this->service = $this->newService(new ArrayCache());
		$this->service->registerForm(self::BAD_APP_ID, self::scheme('form', 'field'));
		self::assertNotNull($this->service->getForm(self::BAD_APP_ID, 'form'));
		// a page load during a registration can put the row of the earlier version back into the cache
		$this->mapper->insertAsNewest(new SettingsForm(['appid' => self::BAD_APP_ID, 'formid' => 'form', 'scheme' => self::scheme('form', 'field')]));

		$this->service->unregisterForm(self::BAD_APP_ID, 'form');

		$this->expectException(DoesNotExistException::class);
		$this->mapper->findByAppidFormId(self::BAD_APP_ID, 'form');
	}

	public function testCachedFormsFollowRegistrations(): void {
		$this->service = $this->newService(new ArrayCache());
		$this->service->registerForm(self::BAD_APP_ID, self::scheme('first', 'shared_field'));
		self::assertSame([self::BAD_APP_ID . '/first'], $this->formsOf(self::BAD_APP_ID, $this->loadForms()));

		$this->service->registerForm(self::BAD_APP_ID, self::scheme('second', 'shared_field'));
		$this->service->registerForm(self::BAD_APP_ID, self::scheme('third', 'third_field'));
		self::assertEqualsCanonicalizing([self::BAD_APP_ID . '/second', self::BAD_APP_ID . '/third'], $this->formsOf(self::BAD_APP_ID, $this->loadForms()));

		$this->service->unregisterForm(self::BAD_APP_ID, 'second');
		self::assertEqualsCanonicalizing([self::BAD_APP_ID . '/first', self::BAD_APP_ID . '/third'], $this->formsOf(self::BAD_APP_ID, $this->loadForms()));
	}
}
