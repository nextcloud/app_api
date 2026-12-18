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
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;

class UpdateTest extends TestCase {
	private const NEW_ROUTE = ['name' => 'new_route', 'url' => '/new', 'verb' => 'GET', 'access_level' => 0];
	private const OLD_ROUTE = ['name' => 'old_route', 'url' => '/old', 'verb' => 'GET', 'access_level' => 0];

	private function createDaemonConfigService(): DaemonConfigService&MockObject {
		$daemonConfigService = $this->createMock(DaemonConfigService::class);
		$daemonConfigService->method('getDaemonConfigByName')->with('harp_daemon')->willReturn(new DaemonConfig([
			'name' => 'harp_daemon', 'accepts_deploy_id' => 'docker-install', 'protocol' => 'https', 'host' => 'harp.local', 'deploy_config' => ['harp' => ['frp_address' => 'appapi-harp:8782']],
		]));
		return $daemonConfigService;
	}

	private function createExApp(int $enabled = 1, array $routes = []): ExApp {
		return new ExApp([
			'appid' => 'test_app',
			'name' => 'Test App',
			'version' => '1.0.0',
			'daemon_config_name' => 'harp_daemon',
			'enabled' => $enabled,
			'port' => 8080,
			'secret' => 'secret',
			'routes' => $routes,
		]);
	}

	private function createAppInfo(): array {
		return [
			'id' => 'test_app',
			'version' => '2.0.0',
			'name' => 'Test App 2',
			'external-app' => [
				'routes' => [self::NEW_ROUTE],
				'translations_folder' => '/tmp/l10n',
			],
		];
	}

	/**
	 * @param AppAPIService&MockObject $service
	 * @param ExAppService&MockObject $exAppService
	 */
	private function createCommand(
		AppAPIService&MockObject $service,
		ExAppService&MockObject $exAppService,
		DockerActions&MockObject $dockerActions,
		?DaemonConfigService $daemonConfigService = null,
		?ExAppArchiveFetcher $exAppArchiveFetcher = null,
	): CommandTester {
		return new CommandTester(new Update(
			$service,
			$exAppService,
			$daemonConfigService ?? $this->createDaemonConfigService(),
			$dockerActions,
			$this->createMock(KubernetesActions::class),
			$this->createMock(ManualActions::class),
			$this->createMock(LoggerInterface::class),
			$exAppArchiveFetcher ?? $this->createMock(ExAppArchiveFetcher::class),
			$this->createMock(ExAppFetcher::class),
			$this->createMock(ExAppDeployOptionsService::class),
		));
	}

	private function createPullFailingDockerActions(string $error): DockerActions&MockObject {
		$dockerActions = $this->createMock(DockerActions::class);
		$dockerActions->method('getAcceptsDeployId')->willReturn('docker-install');
		$dockerActions->method('buildDeployParams')->willReturn(['image_params' => ['image_src' => 'ghcr.io']]);
		$dockerActions->method('buildDockerUrl')->willReturn('http://harp');
		$dockerActions->method('pullImage')->willReturn($error);
		$dockerActions->expects(self::never())->method('deployExApp');
		return $dockerActions;
	}

	private function createSuccessfulDockerActions(?array &$calls = null, string $deployResult = ''): DockerActions&MockObject {
		$dockerActions = $this->createMock(DockerActions::class);
		$dockerActions->method('getAcceptsDeployId')->willReturn('docker-install');
		$dockerActions->method('buildDeployParams')->willReturn([
			'image_params' => ['image_src' => 'ghcr.io'],
			'container_params' => ['env' => ['a', 'b', 'c', 'd', 'e', 'f', 'APP_PORT=8080']],
		]);
		$dockerActions->method('buildDockerUrl')->willReturn('http://harp');
		$dockerActions->method('buildExAppContainerName')->willReturn('nc_app_test_app');
		$dockerActions->method('pullImage')->willReturnCallback(function () use (&$calls): string {
			if ($calls !== null) {
				$calls[] = 'pull';
			}
			return '';
		});
		$dockerActions->method('deployExApp')->willReturnCallback(function () use (&$calls, $deployResult): string {
			if ($calls !== null) {
				$calls[] = 'deploy';
			}
			return $deployResult;
		});
		$dockerActions->method('healthcheckContainer')->willReturnCallback(function () use (&$calls): bool {
			if ($calls !== null) {
				$calls[] = 'healthcheck';
			}
			return true;
		});
		$dockerActions->method('resolveExAppUrl')->willReturn('http://test_app:8080');
		return $dockerActions;
	}

	public function testRefusesAnExAppOnADockerSocketProxyDaemon(): void {
		$exAppService = $this->createMock(ExAppService::class);
		$exAppService->method('getAppInfo')->willReturn(['id' => 'test_app', 'version' => '2.0.0']);
		$exAppService->method('getExApp')->with('test_app')
			->willReturn(new ExApp(['appid' => 'test_app', 'version' => '1.0.0', 'daemon_config_name' => 'dsp_daemon', 'enabled' => 1]));
		$exAppService->expects(self::never())->method('updateExApp');
		$daemonConfigService = $this->createMock(DaemonConfigService::class);
		$daemonConfigService->method('getDaemonConfigByName')->with('dsp_daemon')
			->willReturn(new DaemonConfig(['name' => 'dsp_daemon', 'accepts_deploy_id' => 'docker-install', 'deploy_config' => []]));
		$service = $this->createMock(AppAPIService::class);
		$service->expects(self::never())->method('disableExApp');
		$dockerActions = $this->createMock(DockerActions::class);
		$dockerActions->expects(self::never())->method('deployExApp');

		$commandTester = new CommandTester(new Update(
			$service,
			$exAppService,
			$daemonConfigService,
			$dockerActions,
			$this->createMock(KubernetesActions::class),
			$this->createMock(ManualActions::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(ExAppArchiveFetcher::class),
			$this->createMock(ExAppFetcher::class),
			$this->createMock(ExAppDeployOptionsService::class),
		));

		self::assertSame(2, $commandTester->execute(['appid' => 'test_app']));
		self::assertStringContainsString('ExApp test_app on daemon config dsp_daemon: ' . DockerActions::DOCKER_SOCKET_PROXY_EXAPP_ERROR, $commandTester->getDisplay());
	}

	public function testStoresTheDeployErrorWhenTheUpdateFails(): void {
		$exApp = $this->createExApp(0);
		$exAppService = $this->createMock(ExAppService::class);
		$exAppService->method('getAppInfo')->willReturn($this->createAppInfo());
		$exAppService->method('getExApp')->with('test_app')->willReturn($exApp);
		$exAppService->expects(self::never())->method('updateExAppInfo');
		$exAppService->expects(self::once())->method('setStatusError')
			->with($exApp, 'Failed to pull image ghcr.io/test/app:2.0.0: unexpected EOF');
		$dockerActions = $this->createPullFailingDockerActions('Failed to pull image ghcr.io/test/app:2.0.0: unexpected EOF');

		$commandTester = $this->createCommand($this->createMock(AppAPIService::class), $exAppService, $dockerActions);

		self::assertSame(1, $commandTester->execute(['appid' => 'test_app']));
	}

	public function testFailedPullLeavesAnEnabledExAppUntouched(): void {
		$exApp = $this->createExApp(1, [self::OLD_ROUTE]);
		$exAppService = $this->createMock(ExAppService::class);
		$exAppService->method('getAppInfo')->willReturn($this->createAppInfo());
		$exAppService->method('getExApp')->with('test_app')->willReturn($exApp);
		$exAppService->expects(self::never())->method('updateExApp');
		$exAppService->expects(self::never())->method('updateExAppInfo');
		$exAppService->expects(self::never())->method('removeExAppRoutes');
		$exAppService->expects(self::never())->method('registerExAppRoutes');
		$exAppService->expects(self::once())->method('setStatusError')
			->with($exApp, 'Failed to pull image ghcr.io/test/app:2.0.0: unexpected EOF');
		$service = $this->createMock(AppAPIService::class);
		$service->expects(self::never())->method('disableExApp');
		$service->expects(self::never())->method('enableExApp');
		$dockerActions = $this->createPullFailingDockerActions('Failed to pull image ghcr.io/test/app:2.0.0: unexpected EOF');

		$commandTester = $this->createCommand($service, $exAppService, $dockerActions);

		self::assertSame(1, $commandTester->execute(['appid' => 'test_app']));
		self::assertSame('1.0.0', $exApp->getVersion());
		self::assertSame('Test App', $exApp->getName());
		self::assertSame(1, $exApp->getEnabled());
	}

	public function testFailedPullDoesNotEnableAnAlreadyDisabledExApp(): void {
		$exApp = $this->createExApp(0);
		$exAppService = $this->createMock(ExAppService::class);
		$exAppService->method('getAppInfo')->willReturn($this->createAppInfo());
		$exAppService->method('getExApp')->with('test_app')->willReturn($exApp);
		$exAppService->expects(self::never())->method('updateExAppInfo');
		$exAppService->expects(self::never())->method('updateExApp');
		$exAppService->expects(self::once())->method('setStatusError')
			->with($exApp, 'Failed to pull image ghcr.io/test/app:2.0.0: unexpected EOF');
		$service = $this->createMock(AppAPIService::class);
		$service->expects(self::never())->method('disableExApp');
		$service->expects(self::never())->method('enableExApp');
		$dockerActions = $this->createPullFailingDockerActions('Failed to pull image ghcr.io/test/app:2.0.0: unexpected EOF');

		$commandTester = $this->createCommand($service, $exAppService, $dockerActions);

		self::assertSame(1, $commandTester->execute(['appid' => 'test_app']));
		self::assertSame('1.0.0', $exApp->getVersion());
		self::assertSame(0, $exApp->getEnabled());
	}

	public function testSuccessfulDockerUpdatePullsFirstAndUpdatesMetadataAfterDeploy(): void {
		$exApp = $this->createExApp(1, [self::OLD_ROUTE]);
		$calls = [];
		$exAppService = $this->createMock(ExAppService::class);
		$exAppService->method('getAppInfo')->willReturn($this->createAppInfo());
		$exAppService->method('getExApp')->with('test_app')->willReturn($exApp);
		$exAppService->method('removeExAppRoutes')->willReturnCallback(function () use (&$calls): ?ExApp {
			$calls[] = 'remove_routes';
			return null;
		});
		$exAppService->method('registerExAppRoutes')->willReturnCallback(function () use (&$calls): ?ExApp {
			$calls[] = 'register_routes';
			return null;
		});
		$exAppService->expects(self::once())->method('updateExAppInfo')
			->with($exApp, self::callback(static fn (array $info): bool => $info['version'] === '2.0.0' && $info['name'] === 'Test App 2' && $info['port'] === 8080))
			->willReturnCallback(function (ExApp $app, array $info) use (&$calls): bool {
				$calls[] = 'info';
				$app->setVersion($info['version']);
				$app->setName($info['name']);
				return true;
			});
		$service = $this->createMock(AppAPIService::class);
		$service->expects(self::once())->method('disableExApp')->willReturnCallback(function () use (&$calls): bool {
			$calls[] = 'disable';
			return true;
		});
		$service->method('heartbeatExApp')->willReturnCallback(function () use (&$calls): bool {
			$calls[] = 'heartbeat';
			return true;
		});
		$service->expects(self::never())->method('enableExApp');
		$service->expects(self::once())->method('dispatchExAppInitInternal')->willReturnCallback(function () use (&$calls): void {
			$calls[] = 'init';
		});
		$dockerActions = $this->createSuccessfulDockerActions($calls);
		$exAppArchiveFetcher = $this->createMock(ExAppArchiveFetcher::class);
		$exAppArchiveFetcher->expects(self::once())->method('installTranslations')->willReturnCallback(function () use (&$calls): string {
			$calls[] = 'translations';
			return '';
		});
		$commandTester = $this->createCommand($service, $exAppService, $dockerActions, null, $exAppArchiveFetcher);

		self::assertSame(0, $commandTester->execute(['appid' => 'test_app']));
		self::assertSame('pull', $calls[0]);
		self::assertLessThan(array_search('deploy', $calls, true), array_search('pull', $calls, true));
		self::assertLessThan(array_search('remove_routes', $calls, true), array_search('pull', $calls, true));
		self::assertGreaterThan(array_search('healthcheck', $calls, true), array_search('info', $calls, true));
		self::assertGreaterThan(array_search('heartbeat', $calls, true), array_search('info', $calls, true));
		self::assertSame('2.0.0', $exApp->getVersion());
		self::assertSame('Test App 2', $exApp->getName());
	}

	public function testDeployFailureAfterPullRestoresOldStateAndReEnablesExApp(): void {
		$exApp = $this->createExApp(1, [self::OLD_ROUTE]);
		$registeredRoutes = [];
		$exAppService = $this->createMock(ExAppService::class);
		$exAppService->method('getAppInfo')->willReturn($this->createAppInfo());
		$exAppService->method('getExApp')->with('test_app')->willReturn($exApp);
		$exAppService->expects(self::never())->method('updateExAppInfo');
		$exAppService->method('registerExAppRoutes')->willReturnCallback(static function (ExApp $app, array $routes) use (&$registeredRoutes): ?ExApp {
			$registeredRoutes[] = $routes;
			return null;
		});
		$exAppService->expects(self::once())->method('setStatusError')
			->with($exApp, 'Failed to start container');
		$service = $this->createMock(AppAPIService::class);
		$service->expects(self::once())->method('disableExApp')->willReturn(true);
		$service->expects(self::once())->method('enableExApp')->with($exApp)->willReturn(true);
		$service->expects(self::never())->method('heartbeatExApp');
		$service->expects(self::never())->method('dispatchExAppInitInternal');
		$calls = [];
		$dockerActions = $this->createSuccessfulDockerActions($calls, 'Failed to start container');
		$exAppArchiveFetcher = $this->createMock(ExAppArchiveFetcher::class);
		$exAppArchiveFetcher->expects(self::never())->method('installTranslations');

		$commandTester = $this->createCommand($service, $exAppService, $dockerActions, null, $exAppArchiveFetcher);

		self::assertSame(1, $commandTester->execute(['appid' => 'test_app']));
		self::assertSame('1.0.0', $exApp->getVersion());
		self::assertSame('Test App', $exApp->getName());
		self::assertSame([self::NEW_ROUTE], $registeredRoutes[0] ?? null);
		self::assertSame([self::OLD_ROUTE], $registeredRoutes[1] ?? null);
		self::assertContains('deploy', $calls);
		self::assertNotContains('healthcheck', $calls);
	}

	public function testRetryAfterFailedPullIsNotSkippedAsAlreadyUpdated(): void {
		$exApp = $this->createExApp(1, [self::OLD_ROUTE]);
		$exAppService = $this->createMock(ExAppService::class);
		$exAppService->method('getAppInfo')->willReturn($this->createAppInfo());
		$exAppService->method('getExApp')->with('test_app')->willReturn($exApp);
		$exAppService->method('setStatusError');
		$service = $this->createMock(AppAPIService::class);
		$service->method('disableExApp')->willReturn(true);
		$service->method('heartbeatExApp')->willReturn(true);

		$failingDockerActions = $this->createPullFailingDockerActions('Failed to pull image ghcr.io/test/app:2.0.0: unexpected EOF');
		$firstRun = $this->createCommand($service, $exAppService, $failingDockerActions);
		self::assertSame(1, $firstRun->execute(['appid' => 'test_app']));
		self::assertSame('1.0.0', $exApp->getVersion());

		$successfulDockerActions = $this->createSuccessfulDockerActions();
		$exAppService->expects(self::once())->method('updateExAppInfo')->willReturnCallback(function (ExApp $app, array $info): bool {
			$app->setVersion($info['version']);
			$app->setName($info['name']);
			return true;
		});
		$secondRun = $this->createCommand($service, $exAppService, $successfulDockerActions);
		self::assertSame(0, $secondRun->execute(['appid' => 'test_app']));
		self::assertSame('2.0.0', $exApp->getVersion());
	}
}
