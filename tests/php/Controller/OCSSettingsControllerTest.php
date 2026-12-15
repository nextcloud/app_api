<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Tests\php\Controller;

use OCA\AppAPI\Controller\OCSSettingsController;
use OCA\AppAPI\Db\UI\SettingsFormMapper;
use OCA\AppAPI\Service\UI\SettingsService;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\Lock\ILockingProvider;
use OCP\Server;
use OCP\Settings\IDeclarativeManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Integration test for OCSSettingsController. Replaces nc_py_api/tests/actual_tests/ui_settings_test.py.
 */
#[Group('DB')]
class OCSSettingsControllerTest extends TestCase {
	private const TEST_APP_ID = 'phpunit_settings_test';
	private const TEST_FORM_ID = 'phpunit_form_id';

	private OCSSettingsController $controller;
	/** @var IRequest&MockObject */
	private $request;
	private SettingsService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getHeader')->willReturnCallback(
			fn (string $name): string => strtoupper($name) === 'EX-APP-ID' ? self::TEST_APP_ID : ''
		);
		$this->service = Server::get(SettingsService::class);
		$this->controller = new OCSSettingsController($this->request, $this->service);
		$this->service->unregisterExAppForms(self::TEST_APP_ID);
	}

	protected function tearDown(): void {
		$this->service->unregisterExAppForms(self::TEST_APP_ID);
		parent::tearDown();
	}

	private function buildScheme(string $title = 'Test form'): array {
		return [
			'id' => self::TEST_FORM_ID,
			'priority' => 50,
			'section_type' => 'admin',
			'section_id' => 'phpunit_section',
			'title' => $title,
			'description' => 'PHPUnit description',
			'doc_url' => '',
			'fields' => [[
				'id' => 'field_1',
				'title' => 'Multi-selection',
				'type' => 'multi-select',
				'default' => ['foo', 'bar'],
				'description' => 'pick some',
				'placeholder' => '',
				'label' => '',
				'notify' => false,
				'sensitive' => false,
				'options' => [
					['name' => 'foo', 'value' => 'foo'],
					['name' => 'bar', 'value' => 'bar'],
				],
			]],
		];
	}

	public function testRegisterGetUnregister(): void {
		$response = $this->controller->registerForm($this->buildScheme());
		self::assertSame(Http::STATUS_OK, $response->getStatus());

		$response = $this->controller->getForm(self::TEST_FORM_ID);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$scheme = $response->getData();
		self::assertSame(self::TEST_FORM_ID, $scheme['id']);
		self::assertSame('Test form', $scheme['title']);
		self::assertSame('admin', $scheme['section_type']);
		self::assertSame('multi-select', $scheme['fields'][0]['type']);
		// Service decorates with storage_type=external to mark it as ExApp-owned.
		self::assertSame('external', $scheme['storage_type']);

		$response = $this->controller->unregisterForm(self::TEST_FORM_ID);
		self::assertSame(Http::STATUS_OK, $response->getStatus());

		// After unregister, GET returns 404 status code (controller returns DataResponse([], 404), no exception).
		self::assertSame(
			Http::STATUS_NOT_FOUND,
			$this->controller->getForm(self::TEST_FORM_ID)->getStatus()
		);
	}

	public function testGetMissingFormReturns404(): void {
		self::assertSame(
			Http::STATUS_NOT_FOUND,
			$this->controller->getForm('does_not_exist')->getStatus()
		);
	}

	public function testUnregisterMissingFormReturns404(): void {
		self::assertSame(
			Http::STATUS_NOT_FOUND,
			$this->controller->unregisterForm('does_not_exist')->getStatus()
		);
	}

	public static function formsNextcloudCannotShow(): array {
		return [
			'section_type that is not admin or personal' => [['section_type'], 'everyone', 'Form phpunit_form_id: section_type must be admin or personal'],
			'no section_id' => [['section_id'], null, 'Form phpunit_form_id: section_id is missing'],
			'section_id that is not a string' => [['section_id'], ['ai_integration_team'], 'Form phpunit_form_id: section_id must be a string'],
			'field id repeated with another type' => [['fields', 1], ['id' => 'field_1', 'title' => 'Text', 'type' => 'text', 'default' => 'hello'], 'Form phpunit_form_id: field field_1 is repeated with another type'],
			'no title' => [['title'], null, 'Form phpunit_form_id: title is missing'],
			'field that is not an object' => [['fields', 0], 'field_1', 'Form phpunit_form_id: field number 1 must be an object'],
			'field without id' => [['fields', 0, 'id'], null, 'Form phpunit_form_id: field number 1 has no id'],
			'field without title' => [['fields', 0, 'title'], null, 'Form phpunit_form_id: field field_1 has no title'],
			'field without type' => [['fields', 0, 'type'], null, 'Form phpunit_form_id: field field_1 has no type'],
			'unsupported field type' => [['fields', 0, 'type'], 'textarea', 'Form phpunit_form_id: field field_1 has the unsupported type "textarea"; use one of text, password, email, tel, url, number, checkbox, multi-checkbox, radio, select, multi-select'],
			'sensitive checkbox' => [['fields', 0], ['id' => 'field_1', 'title' => 'Use key', 'type' => 'checkbox', 'default' => false, 'sensitive' => true], 'Form phpunit_form_id: field field_1 can be sensitive only if its type is text or password'],
			'multi-select without options' => [['fields', 0, 'options'], null, 'Form phpunit_form_id: field field_1 has no options'],
			'field id that is not a string' => [['fields', 0, 'id'], 7, 'Form phpunit_form_id: the id of field number 1 must be a string'],
			'priority that is not a number' => [['priority'], 'high', 'priority must be a number'],
			'form id that ends the HTML attribute' => [['id'], 'x"><!--', 'Form id must be'],
			'form id with a character reference' => [['id'], 'main&amp;v2', 'Form id must be'],
			'form id with a control character' => [['id'], "main\0v2", 'Form id must be'],
			'no form id' => [['id'], null, 'Form id must be'],
			'fields that are not a list' => [['fields'], ['field_1' => ['id' => 'field_1', 'title' => 'Text', 'type' => 'text', 'default' => '']], 'fields must be a list'],
			'options that are not a list' => [['fields', 0, 'options'], ['foo' => 'Foo', 'bar' => 'Bar'], 'options of field field_1 must be a list'],
			'title that is not a string' => [['title'], ['Test form'], 'title must be a string'],
			'form id longer than the formid column' => [['id'], str_repeat('a', 65), 'Form id must have at most 64 characters'],
			'field id longer than a config key' => [['fields', 0, 'id'], str_repeat('f', 65), 'Form phpunit_form_id: the id of field number 1 must have at most 64 bytes'],
			'multi-select default that is not JSON' => [['fields', 0, 'default'], 'foo', 'the default of field field_1 must be JSON'],
			'multi-checkbox default null as JSON' => [['fields', 0], ['id' => 'field_1', 'title' => 'Boxes', 'type' => 'multi-checkbox', 'options' => [['name' => 'A', 'value' => 'a']], 'default' => 'null'], 'the default of field field_1 must not be "null"'],
			'select option null' => [['fields', 0], ['id' => 'field_1', 'title' => 'Pick', 'type' => 'select', 'options' => ['a', null], 'default' => 'a'], 'options of field field_1 must not be null'],
			'radio option null' => [['fields', 0], ['id' => 'field_1', 'title' => 'Radio', 'type' => 'radio', 'options' => [['name' => 'A', 'value' => 'a'], null], 'default' => 'a'], 'options of field field_1 must not be null'],
		];
	}

	#[DataProvider('formsNextcloudCannotShow')]
	public function testRegisterRejectsFormNextcloudCannotShow(array $path, mixed $value, string $reason): void {
		$scheme = $this->buildScheme();
		$target = &$scheme;
		foreach ($path as $key) {
			$target = &$target[$key];
		}
		$target = $value;
		unset($target);

		try {
			$this->controller->registerForm($scheme);
			self::fail('The form was registered');
		} catch (OCSBadRequestException $e) {
			self::assertStringContainsString($reason, $e->getMessage());
		}
		self::assertSame([], $this->storedFormIds());
	}

	public function testRegisterRejectsFormOfExAppIdThatEndsTheHtmlAttribute(): void {
		$appId = 'phpunit"settings';
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(
			fn (string $name): string => strtoupper($name) === 'EX-APP-ID' ? $appId : ''
		);
		$controller = new OCSSettingsController($request, $this->service);
		try {
			$controller->registerForm($this->buildScheme());
			self::fail('The form was registered');
		} catch (OCSBadRequestException $e) {
			self::assertStringContainsString('ExApp ids with a double quote', $e->getMessage());
		} finally {
			$this->service->unregisterExAppForms($appId);
		}
	}

	public static function formsTheSettingsPageShows(): array {
		return [
			'non-ASCII form id' => [['id'], 'einstellungen_für_alle'],
			'form id of 64 non-ASCII characters' => [['id'], str_repeat('ä', 64)],
			'multi-select default as a JSON string' => [['fields', 0, 'default'], '["foo"]'],
			'multi-checkbox default as a list' => [['fields', 0], ['id' => 'field_1', 'title' => 'Boxes', 'type' => 'multi-checkbox', 'options' => [['name' => 'A', 'value' => 'a']], 'default' => ['a']]],
			'form id starting with a digit' => [['id'], '3d_settings'],
			'form id with a dot, a colon and a space' => [['id'], 'main.v2:a b'],
			'form id with angle brackets and an apostrophe' => [['id'], "<main's>"],
			'title that is a number' => [['title'], 5],
			'field title that is a number' => [['fields', 0, 'title'], 5],
			'priority as a numeric string' => [['priority'], '45'],
			'no fields' => [['fields'], []],
			'field id repeated with the same type, as in nextcloud/ui_example' => [['fields', 1], ['id' => 'field_1', 'title' => 'Again', 'type' => 'multi-select', 'options' => [['name' => 'foo', 'value' => 'foo']], 'default' => '']],
		];
	}

	#[DataProvider('formsTheSettingsPageShows')]
	public function testRegisterAcceptsFormTheSettingsPageShows(array $path, mixed $value): void {
		$scheme = $this->buildScheme();
		$target = &$scheme;
		foreach ($path as $key) {
			$target = &$target[$key];
		}
		$target = $value;
		unset($target);

		self::assertSame(Http::STATUS_OK, $this->controller->registerForm($scheme)->getStatus());
		self::assertIsInt($this->controller->getForm($scheme['id'])->getData()['priority']);
	}

	public function testRegisterAcceptsAFieldMovedToAnotherForm(): void {
		// version 1: x in the first form; version 2 moves x to the second form and registers that one first
		$first = $this->buildScheme();
		$first['fields'] = [array_merge($first['fields'][0], ['id' => 'x']), array_merge($first['fields'][0], ['id' => 'keep'])];
		$second = $this->buildScheme();
		$second['id'] = 'phpunit_other_form';
		$second['section_type'] = 'personal';
		$second['fields'][0]['id'] = 'y';
		$this->controller->registerForm($first);
		$this->controller->registerForm($second);

		$second['fields'][] = array_merge($second['fields'][0], ['id' => 'x']);
		self::assertSame(Http::STATUS_OK, $this->controller->registerForm($second)->getStatus());
		$first['fields'] = [$first['fields'][1]];
		self::assertSame(Http::STATUS_OK, $this->controller->registerForm($first)->getStatus());

		self::assertSame(['keep'], array_column($this->controller->getForm(self::TEST_FORM_ID)->getData()['fields'], 'id'));
		self::assertSame(['y', 'x'], array_column($this->controller->getForm('phpunit_other_form')->getData()['fields'], 'id'));
	}

	public function testRegisterIsRefusedWhileTheExAppIsLocked(): void {
		$lockingProvider = Server::get(ILockingProvider::class);
		$service = new SettingsService(
			Server::get(ICacheFactory::class),
			Server::get(SettingsFormMapper::class),
			Server::get(IDeclarativeManager::class),
			$lockingProvider,
			Server::get(LoggerInterface::class),
			lockAttempts: 1,
		);
		$lock = 'app_api/settings_forms/' . self::TEST_APP_ID;
		$lockingProvider->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			(new OCSSettingsController($this->request, $service))->registerForm($this->buildScheme());
			self::fail('The form was registered');
		} catch (OCSBadRequestException $e) {
			self::assertSame('Settings form could not be registered', $e->getMessage());
		} finally {
			$lockingProvider->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
		self::assertSame([], $this->storedFormIds());
	}

	public function testRegisterAcceptsAFormThatTakesAFieldOfAnotherForm(): void {
		$this->controller->registerForm($this->buildScheme());
		$other = $this->buildScheme();
		$other['id'] = 'phpunit_other_form';
		$other['section_type'] = 'personal';

		// the settings pages show the newer form and leave out the older one
		self::assertSame(Http::STATUS_OK, $this->controller->registerForm($other)->getStatus());
		self::assertSame([self::TEST_FORM_ID, 'phpunit_other_form'], $this->storedFormIds());
	}

	public function testRegisterStoresTheSchemeGivenToNextcloud(): void {
		$scheme = $this->buildScheme();
		unset($scheme['priority']);
		$scheme['fields'][0]['storage_type'] = 'remote';
		$this->controller->registerForm($scheme);

		$stored = $this->controller->getForm(self::TEST_FORM_ID)->getData();
		self::assertSame(50, $stored['priority']);
		self::assertArrayNotHasKey('storage_type', $stored['fields'][0]);
	}

	/**
	 * @return list<string>
	 */
	private function storedFormIds(): array {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('formid')->from('ex_settings_forms')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter(self::TEST_APP_ID)))
			->orderBy('id');
		return $qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN);
	}

	public function testRegisterReplacesExistingForm(): void {
		$this->controller->registerForm($this->buildScheme('First title'));
		$this->controller->registerForm($this->buildScheme('Second title'));

		$scheme = $this->controller->getForm(self::TEST_FORM_ID)->getData();
		self::assertSame('Second title', $scheme['title']);
	}
}
