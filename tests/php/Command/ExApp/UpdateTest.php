<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Tests\php\Command\ExApp;

use OCA\AppAPI\Command\ExApp\Update;
use OCA\AppAPI\Db\DaemonConfig;
use OCA\AppAPI\Db\ExApp;
use OCA\AppAPI\DeployActions\DockerActions;
use OCA\AppAPI\DeployActions\KubernetesActions;
use OCA\AppAPI\DeployActions\ManualActions;
use OCA\AppAPI\Fetcher\ExAppArchiveFetcher;
use OCA\AppAPI\Fetcher\ExAppFetcher;
use OCA\AppAPI\Service\AppAPIService;
use OCA\AppAPI\Service\DaemonConfigService;
use OCA\AppAPI\Service\ExAppDeployOptionsService;
use OCA\AppAPI\Service\ExAppService;
use OCA\AppAPI\Service\HarpService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;

class UpdateTest extends TestCase {
	private const OLD_STATUS = ['type' => '', 'action' => '', 'deploy' => 100, 'init' => 100, 'error' => ''];

	/** The ExApp as stored in the database, null once it is removed */
	private ?ExApp $stored;
	/** What a database replica that is behind still has */
	private ?ExApp $replica = null;
	private array $deployConfig = ['harp' => ['frp_address' => 'appapi-harp:8782']];
	private string $deployId = 'docker-install';
	/** What the steps answer; a closure runs during the download */
	private string|\Closure $pullResult = '';
	private string $deployResult = '';
	private bool $healthcheckResult = true;
	private bool $heartbeatResult = true;
	private string $initError = '';
	private ?\Closure $whileDisabling = null;
	private ?\Closure $whileTellingHarp = null;
	/** @var list<string> what happened to the ExApp, in this order */
	private array $steps = [];

	protected function setUp(): void {
		parent::setUp();
		$this->stored = new ExApp([
			'appid' => 'test_app', 'version' => '1.0.0', 'name' => 'Test App', 'daemon_config_name' => 'test_daemon',
			'port' => 8080, 'secret' => 'secret', 'enabled' => 1, 'status' => self::OLD_STATUS,
		]);
	}

	public function testRefusesAnExAppOnADockerSocketProxyDaemon(): void {
		$this->deployConfig = [];

		$update = $this->update();

		self::assertSame(2, $update->getStatusCode());
		self::assertStringContainsString('ExApp test_app on daemon config test_daemon: ' . DockerActions::DOCKER_SOCKET_PROXY_EXAPP_ERROR, $update->getDisplay());
		self::assertSame([], $this->steps);
	}

	public function testPullsTheImageBeforeItChangesTheExApp(): void {
		$this->pullResult = function (): string {
			// what the app management shows during the download
			self::assertSame(['update', 'deploy'], [$this->stored->getStatus()['type'], $this->stored->getStatus()['action']]);
			self::assertSame(['1.0.0', 1], [$this->stored->getVersion(), $this->stored->getEnabled()]);
			return '';
		};

		self::assertSame(0, $this->update()->getStatusCode());

		self::assertSame([
			'HaRP record of 1.0.0', 'pull', 'version 2.0.0', 'disable', 'remove routes', 'register routes', 'translations',
			'deploy', 'healthcheck', 'HaRP record removed', 'heartbeat', 'init',
		], $this->steps);
		self::assertSame('Test App 2', $this->stored->getName());
	}

	#[DataProvider('enabledOrNot')]
	public function testAFailedPullLeavesTheExAppUntouched(int $enabled): void {
		$this->stored->setEnabled($enabled);
		$this->pullResult = 'Failed to pull image ghcr.io/test/app:2.0.0: unexpected EOF';

		self::assertSame(1, $this->update()->getStatusCode());

		self::assertSame('pull', end($this->steps));
		self::assertSame(['1.0.0', 'Test App', $enabled], [$this->stored->getVersion(), $this->stored->getName(), $this->stored->getEnabled()]);
		$this->assertStatus(['error' => $this->pullResult] + self::OLD_STATUS);
		self::assertStringContainsString($this->pullResult, $this->update()->getDisplay());
	}

	/**
	 * @return array<string, array{int}>
	 */
	public static function enabledOrNot(): array {
		return ['enabled' => [1], 'disabled' => [0]];
	}

	public function testAFailedPullKeepsAnInitializationThatFinishedMeanwhile(): void {
		$this->stored->setStatus(['type' => 'install', 'action' => 'init', 'deploy' => 100, 'init' => 50, 'error' => '']);
		$this->pullResult = function (): string {
			self::assertSame(50, $this->stored->getStatus()['init']);  // at 100 its reports would be ignored
			$this->stored->setStatus(['type' => '', 'action' => '', 'init' => 100] + $this->stored->getStatus());
			return 'Failed to pull image';
		};

		self::assertSame(1, $this->update()->getStatusCode());

		$this->assertStatus(['type' => '', 'action' => '', 'init' => 100, 'error' => 'Failed to pull image']);
	}

	/**
	 * @return array<string, array{array<string, string|bool>, string}>
	 */
	public static function failures(): array {
		return [
			'deployment' => [['deployResult' => 'Failed to start container'], 'Failed to start container'],
			'healthcheck' => [['healthcheckResult' => false], 'Container healthcheck failed'],
			'heartbeat' => [['heartbeatResult' => false], 'Heartbeat check failed'],
		];
	}

	/**
	 * @param array<string, string|bool> $failure
	 */
	#[DataProvider('failures')]
	public function testAFailedUpdateLeavesTheExAppDisabledAndCanBeRepeated(array $failure, string $error): void {
		$this->failedUpdate($failure);
		self::assertSame(['2.0.0', 0], [$this->stored->getVersion(), $this->stored->getEnabled()]);
		$this->assertStatus(['type' => 'update', 'error' => $error]);

		$update = $this->update();

		self::assertSame(0, $update->getStatusCode());
		self::assertStringContainsString('ExApp test_app successfully updated.', $update->getDisplay());
		self::assertContains('init', $this->steps);
		self::assertSame(1, $this->stored->getEnabled());
	}

	/**
	 * @return array<string, array{\Closure(self): mixed}>
	 */
	public static function afterAFailedUpdate(): array {
		return [
			'the admin enabled the ExApp' => [static fn (self $test) => $test->exAppService()->enableExAppInternal($test->stored)],
			'the next pull failed too' => [static function (self $test): void {
				$test->pullResult = 'Failed to pull image';
				$test->update();
				$test->pullResult = '';
			}],
		];
	}

	#[DataProvider('afterAFailedUpdate')]
	public function testAFailedUpdateCanBeRepeatedWhen(\Closure $meanwhile): void {
		$this->failedUpdate(['heartbeatResult' => false]);
		$meanwhile($this);

		self::assertStringContainsString('ExApp test_app successfully updated.', $this->update()->getDisplay());
		self::assertContains('init', $this->steps);
	}

	public function testAFailedUpdateCanBeRepeatedWhenTheStatusWasResetDuringTheDownload(): void {
		$this->pullResult = function (): string {
			$this->stored->setStatus(self::OLD_STATUS);  // the initialization of the previous version finished
			return '';
		};
		$this->whileDisabling = function (): void {
			self::assertFalse($this->stored->isUpdateFailed());  // not offered again while it runs
		};
		$this->failedUpdate(['healthcheckResult' => false]);
		$this->pullResult = '';

		self::assertStringContainsString('ExApp test_app successfully updated.', $this->update()->getDisplay());
	}

	public function testTheInitializationOfTheOldContainerCannotEndTheUpdate(): void {
		$this->stored->setStatus(['type' => 'install', 'action' => 'init', 'init' => 50] + self::OLD_STATUS);
		$this->whileDisabling = function (): void {
			$this->assertStatus(['type' => 'update', 'action' => 'deploy', 'init' => 100]);  // reports are ignored at 100
		};

		self::assertSame(0, $this->update()->getStatusCode());
		self::assertContains('disable', $this->steps);
	}

	#[DataProvider('runningUpdates')]
	public function testDoesNotRepeatAnUpdateThatIsStillRunning(string $action): void {
		$this->stored->setVersion('2.0.0');
		$this->stored->setStatus(['type' => 'update', 'action' => $action, 'deploy' => 100, 'init' => 10, 'error' => '']);
		if ($action === 'init') {
			$this->exAppService()->enableExAppInternal($this->stored);  // as the start of the initialization does
		}

		self::assertStringContainsString('ExApp test_app is already updated (2.0.0)', $this->update()->getDisplay());
		self::assertSame([], $this->steps);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function runningUpdates(): array {
		return ['deploy' => ['deploy'], 'healthcheck' => ['healthcheck'], 'init' => ['init']];
	}

	#[DataProvider('updatesOfAll')]
	public function testAllDoesNotReplaceARunningExAppForItsOwnVersion(string $version, int $enabled, string $action, bool $updates): void {
		$this->stored->setVersion($version);
		$this->stored->setEnabled($enabled);
		$this->stored->setStatus(['type' => 'update', 'action' => $action, 'error' => 'failed'] + self::OLD_STATUS);

		$update = $this->update(['--all' => true, '--include-disabled' => true]);

		self::assertSame(0, $update->getStatusCode());
		self::assertSame($updates, in_array('init', $this->steps, true));
		self::assertSame($enabled, $this->stored->getEnabled());
		self::assertSame(!$updates, str_contains($update->getDisplay(), 'ExApp test_app initialization failed, repeat the update with "occ app_api:app:update test_app". Error: failed'));
	}

	/**
	 * @return array<string, array{string, int, string, bool}>
	 */
	public static function updatesOfAll(): array {
		return [
			'running, same version' => ['2.0.0', 1, 'init', false],
			'running, older version' => ['1.0.0', 1, 'init', true],
			'disabled, same version' => ['2.0.0', 0, 'init', true],
			'interrupted while the old container was stopped' => ['2.0.0', 1, 'deploy', true],
		];
	}

	public function testAllSkipsAnExAppDisabledDuringTheDownload(): void {
		$this->pullResult = function (): string {
			$this->stored->setEnabled(0);
			return '';
		};

		$update = $this->update(['--all' => true]);

		self::assertSame(0, $update->getStatusCode());
		self::assertStringContainsString('ExApp test_app is disabled. Update skipped', $update->getDisplay());
		self::assertSame('pull', end($this->steps));
		$this->assertStatus(self::OLD_STATUS);
	}

	#[DataProvider('pullResults')]
	public function testKeepsTheFailureOfAnotherUpdate(string $pullResult): void {
		$this->pullResult = function () use ($pullResult): string {
			$this->stored->setVersion('2.0.0');
			$this->stored->setEnabled(0);
			$this->stored->setStatus(['type' => 'update', 'action' => 'healthcheck', 'error' => 'Container healthcheck failed'] + self::OLD_STATUS);
			return $pullResult;
		};

		$this->update(['--all' => true]);

		self::assertSame('pull', end($this->steps));
		$this->assertStatus(['type' => 'update', 'error' => $pullResult ?: 'Container healthcheck failed']);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function pullResults(): array {
		return ['pulled' => [''], 'failed pull' => ['Failed to pull image']];
	}

	#[DataProvider('nothingToReport')]
	public function testAllReportsOnlyAFailedInitialization(string $action, string $error, array $options = []): void {
		$this->stored->setVersion('2.0.0');
		$this->stored->setStatus(['type' => 'update', 'action' => $action, 'error' => $error] + self::OLD_STATUS);

		self::assertSame('', $this->update(['--all' => true] + $options)->getDisplay());
		self::assertSame([], $this->steps);
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2?: array<string, bool>}>
	 */
	public static function nothingToReport(): array {
		return [
			'enabled by hand' => ['healthcheck', 'deployment timed out'],
			'still initializing' => ['init', ''],
			'--silent' => ['init', 'failed', ['--silent' => true]],
			'--showonly' => ['init', 'failed', ['--showonly' => true]],
		];
	}

	#[DataProvider('initResults')]
	public function testADisabledExAppFinishesItsInitializationBeforeItIsDisabledAgain(string $initError, int $exitCode): void {
		$this->stored->setEnabled(0);
		$this->initError = $initError;

		self::assertSame($exitCode, $this->update(['--all' => true, '--include-disabled' => true])->getStatusCode());
		self::assertSame(['init', 'wait for init', 'disable'], array_slice($this->steps, -3));
		self::assertSame(0, $this->stored->getEnabled());
	}

	#[DataProvider('initResults')]
	public function testWaitFinishWaitsForTheInitialization(string $initError, int $exitCode): void {
		$this->initError = $initError;

		$update = $this->update(['appid' => 'test_app', '--wait-finish' => true]);

		self::assertSame($exitCode, $update->getStatusCode());
		self::assertSame(['init', 'wait for init'], array_slice($this->steps, -2));
		self::assertStringContainsString($initError ?: 'ExApp test_app successfully updated.', $update->getDisplay());
		self::assertSame($initError === '', str_contains($update->getDisplay(), 'successfully updated'));
	}

	/**
	 * @return array<string, array{string, int}>
	 */
	public static function initResults(): array {
		return ['finished' => ['', 0], 'failed' => ['initialization step failed', 1]];
	}

	public function testHarpForgetsTheVersionOfAnExAppInstalledByHand(): void {
		$this->deployId = 'manual-install';
		$this->whileTellingHarp = fn () => $this->stored->setVersion('2.0.0');  // the new version, already started by hand, reports itself

		self::assertSame(0, $this->update()->getStatusCode());
		self::assertSame(['HaRP record removed', 'heartbeat', 'init'], array_slice($this->steps, -3));
	}

	public function testDoesNotTrustADatabaseReplicaThatIsBehind(): void {
		$this->replica = clone $this->stored;
		$this->stored->setVersion('2.0.0');

		self::assertStringContainsString('ExApp test_app is already updated (2.0.0)', $this->update()->getDisplay());
		self::assertSame([], $this->steps);
	}

	#[TestWith(['2.0.0', ''])]
	#[TestWith(['3.0.0', ''])]
	#[TestWith(['3.0.0', 'Failed to pull image'])]
	public function testStopsWhenAnotherUpdateWasFaster(string $version, string $pullResult): void {
		$this->pullResult = function () use ($version, $pullResult): string {
			$this->stored->setVersion($version);
			return $pullResult;
		};

		$update = $this->update();

		self::assertSame(0, $update->getStatusCode());
		self::assertStringContainsString("ExApp test_app is already updated ($version)", $update->getDisplay());
		self::assertSame('pull', end($this->steps));
		$this->assertStatus(['error' => '']);
	}

	public function testUpdatesAnExAppThatReportedItsOwnVersionDuringTheDownload(): void {
		$this->pullResult = function (): string {
			$this->stored->setVersion('1.0.1');
			return '';
		};

		self::assertStringContainsString('ExApp test_app successfully updated.', $this->update()->getDisplay());
	}

	public function testDoesNotDeployAnExAppRemovedDuringTheDownload(): void {
		$this->pullResult = function (): string {
			$this->stored = null;
			return '';
		};

		$update = $this->update();

		self::assertSame(1, $update->getStatusCode());
		self::assertStringContainsString('ExApp test_app was removed during the update.', $update->getDisplay());
		self::assertSame('pull', end($this->steps));
	}

	public function testDisablesAnExAppEnabledDuringTheDownload(): void {
		$this->stored->setEnabled(0);
		$this->pullResult = function (): string {
			$this->stored->setEnabled(1);
			return '';
		};

		self::assertSame(0, $this->update()->getStatusCode());
		self::assertContains('disable', $this->steps);
	}

	public function testHarpGetsNoRecordOfADisabledExApp(): void {
		$this->deployId = 'kubernetes-install';  // where no record is removed before the heartbeat
		$this->stored->setEnabled(0);

		self::assertSame(0, $this->update()->getStatusCode());
		self::assertNotContains('HaRP record of 1.0.0', $this->steps);
	}

	public function testAKubernetesUpdateCountsAsRunningBeforeItsDeployment(): void {
		$this->deployId = 'kubernetes-install';
		$this->whileDisabling = function (): void {
			self::assertSame('2.0.0', $this->stored->getVersion());
			self::assertFalse($this->stored->isUpdateFailed());
		};

		self::assertSame(0, $this->update()->getStatusCode());
		self::assertSame(['HaRP record of 1.0.0', 'version 2.0.0', 'disable', 'remove routes', 'register routes', 'translations', 'deploy', 'heartbeat', 'init'], $this->steps);
	}

	private function assertStatus(array $expected): void {
		foreach ($expected as $key => $value) {
			self::assertSame($value, $this->stored->getStatus()[$key], $key);
		}
	}

	/**
	 * @param array<string, string|bool> $results of the steps in this update only
	 */
	private function failedUpdate(array $results): void {
		foreach ($results as $step => $result) {
			$this->$step = $result;
		}
		self::assertSame(1, $this->update()->getStatusCode());
		$this->deployResult = '';
		$this->healthcheckResult = $this->heartbeatResult = true;
		$this->steps = [];
	}

	private function exAppService(): ExAppService {
		$exAppService = $this->createPartialMock(ExAppService::class, ['getAppInfo', 'getExApp', 'updateExApp', 'updateExAppInfo', 'registerExAppRoutes', 'removeExAppRoutes', 'waitInitStepFinish']);
		$exAppService->method('waitInitStepFinish')->willReturnCallback($this->step('wait for init', $this->initError));
		$exAppService->method('getAppInfo')->willReturn([
			'id' => 'test_app', 'version' => '2.0.0', 'name' => 'Test App 2',
			'external-app' => ['routes' => [['url' => '^/new$', 'verb' => 'GET', 'access_level' => 0]], 'translations_folder' => '/tmp/l10n'],
		]);
		$exAppService->method('getExApp')->willReturnCallback(function (string $appId, bool $fromPrimary = false): ?ExApp {
			$exApp = $fromPrimary ? $this->stored : $this->replica ?? $this->stored;
			return $exApp === null ? null : clone $exApp;
		});
		$exAppService->method('updateExApp')->willReturnCallback(function (ExApp $exApp, array $fields): bool {
			foreach ($fields as $field) {
				$this->stored->{'set' . ucfirst($field)}($exApp->{'get' . ucfirst($field)}());
			}
			return true;
		});
		$exAppService->method('updateExAppInfo')->willReturnCallback(function (ExApp $exApp, array $appInfo) use ($exAppService): bool {
			$this->steps[] = 'version ' . $appInfo['version'];
			$exApp->setVersion($appInfo['version']);
			$exApp->setName($appInfo['name']);
			return $exAppService->updateExApp($exApp, ['version', 'name']);
		});
		$exAppService->method('removeExAppRoutes')->willReturnCallback($this->step('remove routes', null));
		$exAppService->method('registerExAppRoutes')->willReturnCallback($this->step('register routes', null));
		return $exAppService;
	}

	private function step(string $step, mixed $result): \Closure {
		return function () use ($step, $result): mixed {
			$this->steps[] = $step;
			return $result;
		};
	}

	/**
	 * Updates the ExApp to 2.0.0
	 */
	private function update(array $input = ['appid' => 'test_app']): CommandTester {
		$exAppService = $this->exAppService();
		$service = $this->createMock(AppAPIService::class);
		$service->method('disableExApp')->willReturnCallback(function (ExApp $exApp) use ($exAppService): bool {
			$this->steps[] = 'disable';
			($this->whileDisabling ?? static fn () => null)();
			return $exAppService->disableExAppInternal($exApp);
		});
		$service->method('heartbeatExApp')->willReturnCallback($this->step('heartbeat', $this->heartbeatResult));
		$service->method('dispatchExAppInitInternal')->willReturnCallback(function (ExApp $exApp) use ($exAppService): void {
			$this->steps[] = 'init';
			$exAppService->enableExAppInternal($exApp);
		});

		$daemonConfigService = $this->createMock(DaemonConfigService::class);
		$daemonConfigService->method('getDaemonConfigByName')->with('test_daemon')->willReturn(new DaemonConfig([
			'name' => 'test_daemon', 'accepts_deploy_id' => $this->deployId, 'protocol' => 'http', 'host' => 'appapi-harp:8780', 'deploy_config' => $this->deployConfig,
		]));

		$dockerActions = $this->createMock(DockerActions::class);
		$dockerActions->method('getAcceptsDeployId')->willReturn('docker-install');
		$dockerActions->method('buildDeployParams')->willReturn([
			'image_params' => ['image_src' => 'ghcr.io'],
			'container_params' => ['env' => ['a', 'b', 'c', 'd', 'e', 'f', 'APP_PORT=8080']],
		]);
		// each progress write would put back the status from before the download
		$dockerActions->method('pullImage')->with(self::anything(), self::anything(), self::anything(), 0, 0)->willReturnCallback(function (): string {
			$this->steps[] = 'pull';
			return $this->pullResult instanceof \Closure ? ($this->pullResult)() : $this->pullResult;
		});
		$dockerActions->method('deployExApp')->with(self::anything(), self::anything(), self::anything(), self::isString())
			->willReturnCallback($this->step('deploy', $this->deployResult));
		$dockerActions->method('healthcheckContainer')->willReturnCallback($this->step('healthcheck', $this->healthcheckResult));

		$kubernetesActions = $this->createMock(KubernetesActions::class);
		$kubernetesActions->method('getAcceptsDeployId')->willReturn('kubernetes-install');
		$kubernetesActions->method('buildDeployParams')->willReturn([]);
		$kubernetesActions->method('deployExApp')->willReturnCallback($this->step('deploy', $this->deployResult));

		$manualActions = $this->createMock(ManualActions::class);
		$manualActions->method('getAcceptsDeployId')->willReturn('manual-install');

		$exAppFetcher = $this->createMock(ExAppFetcher::class);
		$exAppFetcher->method('getExAppsWithUpdates')->willReturn([['id' => 'test_app', 'releases' => [['version' => '2.0.0']]]]);
		$exAppArchiveFetcher = $this->createMock(ExAppArchiveFetcher::class);
		$exAppArchiveFetcher->method('installTranslations')->willReturnCallback($this->step('translations', ''));

		$harpService = $this->createMock(HarpService::class);
		$harpService->method('harpExAppUpdate')->willReturnCallback(function (DaemonConfig $daemonConfig, ExApp $exApp, bool $added): void {
			$this->steps[] = $added ? 'HaRP record of ' . $exApp->getVersion() : 'HaRP record removed';
			($this->whileTellingHarp ?? static fn () => null)();
		});

		$commandTester = new CommandTester(new Update(
			$service,
			$exAppService,
			$daemonConfigService,
			$dockerActions,
			$kubernetesActions,
			$manualActions,
			$this->createMock(LoggerInterface::class),
			$exAppArchiveFetcher,
			$exAppFetcher,
			$this->createMock(ExAppDeployOptionsService::class),
			$harpService,
		));
		$commandTester->execute($input);
		return $commandTester;
	}
}
