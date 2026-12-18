<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Tests\php\Service;

use OCA\AppAPI\Db\Console\ExAppOccCommand;
use OCA\AppAPI\Db\Console\ExAppOccCommandMapper;
use OCA\AppAPI\Db\ExApp;
use OCA\AppAPI\Db\ExAppMapper;
use OCA\AppAPI\Db\TaskProcessing\TaskProcessingProvider;
use OCA\AppAPI\Db\TaskProcessing\TaskProcessingProviderMapper;
use OCA\AppAPI\Db\UI\FilesActionsMenu;
use OCA\AppAPI\Db\UI\FilesActionsMenuMapper;
use OCA\AppAPI\Db\UI\SettingsFormMapper;
use OCA\AppAPI\Db\UI\TopMenu;
use OCA\AppAPI\Db\UI\TopMenuMapper;
use OCA\AppAPI\Service\ExAppOccService;
use OCA\AppAPI\Service\ExAppService;
use OCA\AppAPI\Service\ProvidersAI\TaskProcessingService;
use OCA\AppAPI\Service\UI\FilesActionsMenuService;
use OCA\AppAPI\Service\UI\SettingsService;
use OCA\AppAPI\Service\UI\TopMenuService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The memcache can still hold a list from before the enabled apps changed.
 */
class ExAppCachesTest extends TestCase {
	private ICache&MockObject $cache;

	protected function setUp(): void {
		parent::setUp();
		$this->cache = $this->createMock(ICache::class);
	}

	/**
	 * @template T of object
	 * @param class-string<T> $class
	 * @return T
	 */
	private function newService(string $class, object ...$dependencies): object {
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('isAvailable')->willReturn(true);
		$cacheFactory->method('createDistributed')->willReturn($this->cache);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('\OC\Memcache\Redis');

		$arguments = [];
		foreach ((new \ReflectionMethod($class, '__construct'))->getParameters() as $parameter) {
			if ($parameter->isDefaultValueAvailable()) {
				break;
			}
			$type = $parameter->getType()->getName();
			$given = array_filter($dependencies, static fn (object $dependency): bool => $dependency instanceof $type);
			$arguments[] = match (true) {
				$type === ICacheFactory::class => $cacheFactory,
				$type === IConfig::class => $config,
				$given !== [] => reset($given),
				default => $this->createMock($type),
			};
		}
		return new $class(...$arguments);
	}

	private static function exApp(string $version): ExApp {
		return new ExApp(['appid' => 'test_app', 'version' => $version, 'name' => 'Test App']);
	}

	public function testGetExAppReadsTheDatabaseInsteadOfAnOutdatedList(): void {
		$this->cache->method('get')->willReturn([self::exApp('1.0.0')]);
		$mapper = $this->createMock(ExAppMapper::class);
		$mapper->method('findByAppId')->with('test_app')->willReturn(self::exApp('2.0.0'));

		self::assertSame('2.0.0', $this->newService(ExAppService::class, $mapper)->getExApp('test_app')->getVersion());
	}

	public function testGetExAppDoesNotFindARemovedExAppOfAnOutdatedList(): void {
		$this->cache->method('get')->willReturn([self::exApp('1.0.0')]);
		$mapper = $this->createMock(ExAppMapper::class);
		$mapper->method('findByAppId')->willThrowException(new DoesNotExistException(''));

		self::assertNull($this->newService(ExAppService::class, $mapper)->getExApp('test_app'));
	}

	public function testGetExAppFromPrimaryDoesNotReadAReplica(): void {
		$mapper = $this->createMock(ExAppMapper::class);
		$mapper->expects(self::never())->method('findByAppId');
		$mapper->method('findByAppIdOnPrimary')->with('test_app')->willReturn($exApp = self::exApp('2.0.0'));

		self::assertSame($exApp, $this->newService(ExAppService::class, $mapper)->getExApp('test_app', fromPrimary: true));
	}

	public function testGetExAppFromPrimaryReadsAReplicaWhenThePrimaryIsDown(): void {
		$mapper = $this->createMock(ExAppMapper::class);
		$mapper->method('findByAppIdOnPrimary')->willThrowException(new Exception('Connection refused'));
		$mapper->method('findByAppId')->with('test_app')->willReturn($exApp = self::exApp('1.0.0'));

		self::assertSame($exApp, $this->newService(ExAppService::class, $mapper)->getExApp('test_app', fromPrimary: true));
	}

	public function testGetExAppsByIdReadsTheDatabaseInsteadOfAnOutdatedList(): void {
		$this->cache->method('get')->willReturn([self::exApp('1.0.0')]);
		$mapper = $this->createMock(ExAppMapper::class);
		$mapper->method('findAll')->willReturn([$exApp = self::exApp('2.0.0')]);

		self::assertSame(['test_app' => $exApp], $this->newService(ExAppService::class, $mapper)->getExAppsById());
	}

	public function testGetExAppNeedsTheExactId(): void {
		$mapper = $this->createMock(ExAppMapper::class);
		$mapper->method('findByAppId')->willReturn(self::exApp('1.0.0'));

		self::assertNull($this->newService(ExAppService::class, $mapper)->getExApp('test_app '));
	}

	public function testGetExAppDoesNotAskTheDatabaseForInvalidUtf8(): void {
		$mapper = $this->createMock(ExAppMapper::class);
		$mapper->expects(self::never())->method('findByAppId');

		self::assertNull($this->newService(ExAppService::class, $mapper)->getExApp("test_app\xFF"));
	}

	public function testWaitingForTheInitStepEndsWhenTheExAppIsRemoved(): void {
		$mapper = $this->createMock(ExAppMapper::class);
		$mapper->method('findByAppId')->willThrowException(new DoesNotExistException(''));

		self::assertSame('ExApp test_app not found.', $this->newService(ExAppService::class, $mapper)->waitInitStepFinish('test_app'));
	}

	#[DataProvider('initializations')]
	public function testWaitingForTheInitStepDoesNotLastForever(int $enabled, array $status, array $config, string $expected, string $storedError): void {
		$exApp = self::exApp('1.0.0');
		$exApp->setEnabled($enabled);
		$exApp->setStatus($status + ['action' => 'init', 'init' => 10, 'error' => '']);
		$finished = self::exApp('1.0.0');
		$finished->setStatus(['init' => 100, 'error' => '']);
		$mapper = $this->createMock(ExAppMapper::class);
		$mapper->method('findByAppId')->willReturnOnConsecutiveCalls($exApp, $finished);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAllValues')->with('app_api', 'init_timeout')->willReturn($config);

		self::assertSame($expected, $this->newService(ExAppService::class, $mapper, $appConfig)->waitInitStepFinish('test_app'));
		self::assertSame($storedError, $exApp->getStatus()['error']);
	}

	/**
	 * @return array<string, array{int, array<string, int|string>, array<string, string>, string, string}> an empty result means that it waited until the end
	 */
	public static function initializations(): array {
		$startedAgo = static fn (int $minutes): array => ['init_start_time' => time() - $minutes * 60];
		$timedOut = static fn (int $minutes): string => sprintf('ExApp test_app initialization timed out (%dm)', $minutes);
		return [
			'disabled meanwhile' => [0, [], [], 'ExApp test_app was disabled during its initialization.', ''],
			'finished, then disabled' => [0, ['init' => 100], [], '', ''],
			'failed, then disabled' => [0, ['error' => 'no model'], [], 'ExApp test_app initialization step failed. Error: no model', 'no model'],
			'past the default timeout' => [1, $startedAgo(40), [], $timedOut(40), $timedOut(40)],
			'within the default timeout' => [1, $startedAgo(39), [], '', ''],
			'past the timeout of the settings' => [1, $startedAgo(2), ['init_timeout' => '2'], $timedOut(2), $timedOut(2)],
			'within the timeout of the settings' => [1, $startedAgo(119), ['init_timeout' => '120'], '', ''],
			'invalid setting' => [1, $startedAgo(39), ['init_timeout' => '0'], '', ''],
			'setting is not a number' => [1, $startedAgo(39), ['init_timeout' => 'abc'], '', ''],
		];
	}

	public function testDisablingAnExAppResetsTheListOfTaskProcessingProviders(): void {
		$taskProcessingService = $this->createMock(TaskProcessingService::class);
		$taskProcessingService->expects(self::once())->method('resetCacheEnabled');

		self::assertTrue($this->newService(ExAppService::class, $taskProcessingService)->updateExApp(self::exApp('1.0.0'), ['enabled']));
	}

	public static function singleEntries(): array {
		return [
			'occ command' => [ExAppOccService::class, ExAppOccCommandMapper::class, ExAppOccCommand::class, 'getOccCommand'],
			'task processing provider' => [TaskProcessingService::class, TaskProcessingProviderMapper::class, TaskProcessingProvider::class, 'getExAppTaskProcessingProvider'],
			'file action' => [FilesActionsMenuService::class, FilesActionsMenuMapper::class, FilesActionsMenu::class, 'getExAppFileAction'],
			'top menu entry' => [TopMenuService::class, TopMenuMapper::class, TopMenu::class, 'getExAppMenuEntry'],
		];
	}

	#[DataProvider('singleEntries')]
	public function testASingleEntryIsReadFromTheDatabase(string $service, string $mapperClass, string $entityClass, string $get): void {
		$this->cache->method('get')->willReturn([['id' => 1, 'appid' => 'test_app', 'app_id' => 'test_app', 'name' => 'entry']]);
		$mapper = $this->createMock($mapperClass);
		$mapper->method('findByAppIdName')->with('test_app', 'entry')->willReturn(new $entityClass(['id' => 2]));

		self::assertSame(2, $this->newService($service, $mapper)->$get('test_app', 'entry')->getId());
	}

	public static function cachedLists(): array {
		return [
			'ExApps' => [ExAppService::class, ExAppMapper::class, 'findAll', 'getExApps'],
			'occ commands' => [ExAppOccService::class, ExAppOccCommandMapper::class, 'findAllEnabled', 'getOccCommands'],
			'task processing providers' => [TaskProcessingService::class, TaskProcessingProviderMapper::class, 'findAllEnabled', 'getRegisteredTaskProcessingProviders'],
			'file actions' => [FilesActionsMenuService::class, FilesActionsMenuMapper::class, 'findAllEnabled', 'getRegisteredFileActions'],
			'settings forms' => [SettingsService::class, SettingsFormMapper::class, 'findAllEnabled', 'getRegisteredForms'],
			'top menu entries' => [TopMenuService::class, TopMenuMapper::class, 'findAllEnabled', 'getExAppMenuEntries'],
		];
	}

	#[DataProvider('cachedLists')]
	public function testACachedListExpiresAfterAMinute(string $service, string $mapperClass, string $find, string $get): void {
		$mapper = $this->createMock($mapperClass);
		$mapper->expects(self::once())->method($find)->willReturn([]);
		$this->cache->expects(self::once())->method('set')->with(self::anything(), [], 60);

		self::assertSame([], $this->newService($service, $mapper)->$get());
	}
}
