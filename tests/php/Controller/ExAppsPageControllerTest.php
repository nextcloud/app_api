<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Tests\php\Controller;

use OC\App\AppStore\Fetcher\CategoryFetcher;
use OCA\AppAPI\Controller\ExAppsPageController;
use OCA\AppAPI\Db\DaemonConfig;
use OCA\AppAPI\Db\ExApp;
use OCA\AppAPI\DeployActions\DockerActions;
use OCA\AppAPI\DeployActions\KubernetesActions;
use OCA\AppAPI\Fetcher\ExAppFetcher;
use OCA\AppAPI\Service\AppAPIService;
use OCA\AppAPI\Service\DaemonConfigService;
use OCA\AppAPI\Service\ExAppDeployOptionsService;
use OCA\AppAPI\Service\ExAppService;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ExAppsPageControllerTest extends TestCase {

	private ExAppsPageController $controller;
	private IFactory&MockObject $l10nFactory;
	private ExAppFetcher&MockObject $exAppFetcher;
	private ExAppService&MockObject $exAppService;
	private DaemonConfigService&MockObject $daemonConfigService;
	private IConfig&MockObject $config;
	private IAppManager&MockObject $appManager;
	private DockerActions&MockObject $dockerActions;
	private KubernetesActions&MockObject $kubernetesActions;
	private AppAPIService&MockObject $service;

	protected function setUp(): void {
		parent::setUp();

		$request = $this->createMock(IRequest::class);
		$this->config = $this->createMock(IConfig::class);
		$this->service = $this->createMock(AppAPIService::class);
		$this->daemonConfigService = $this->createMock(DaemonConfigService::class);
		$this->dockerActions = $this->createMock(DockerActions::class);
		$this->kubernetesActions = $this->createMock(KubernetesActions::class);
		$this->kubernetesActions->method('getAcceptsDeployId')->willReturn('kubernetes-install');
		$categoryFetcher = $this->createMock(CategoryFetcher::class);
		$this->l10nFactory = $this->createMock(IFactory::class);
		$this->exAppFetcher = $this->createMock(ExAppFetcher::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$logger = $this->createMock(LoggerInterface::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->exAppService = $this->createMock(ExAppService::class);
		$exAppDeployOptionsService = $this->createMock(ExAppDeployOptionsService::class);

		$this->controller = new ExAppsPageController(
			$request,
			$this->config,
			$this->service,
			$this->daemonConfigService,
			$this->dockerActions,
			$this->kubernetesActions,
			$categoryFetcher,
			$this->l10nFactory,
			$this->exAppFetcher,
			$l10n,
			$logger,
			$this->appManager,
			$this->exAppService,
			$exAppDeployOptionsService,
		);
	}

	private function buildFakeApp(array $overrides = []): array {
		return array_merge([
			'id' => 'fake_app',
			'categories' => ['integration'],
			'releases' => [[
				'version' => '1.0.0',
				'rawPlatformVersionSpec' => '*',
				'rawPhpVersionSpec' => '*',
				'licenses' => ['AGPL'],
			]],
			'authors' => [['name' => 'Test Author']],
			'translations' => [
				'en' => [
					'name' => 'Fake App (en)',
					'description' => 'A fake test app',
					'summary' => 'English summary',
				],
				'de' => [
					'name' => 'Fake App (de)',
					'description' => 'Eine Test-App',
					'summary' => 'Deutsche Zusammenfassung',
				],
			],
			'adminDocs' => '',
			'userDocs' => '',
			'developerDocs' => '',
			'website' => '',
			'issueTracker' => '',
			'isFeatured' => false,
			'screenshots' => [],
			'ratingOverall' => 0,
			'ratingNumOverall' => 0,
		], $overrides);
	}

	/**
	 * Regression test for issue #831.
	 *
	 * The controller used to call \OC::$server->getL10NFactory() on line 120,
	 * which was removed upstream by nextcloud/server#58808. The fix is to use
	 * the already-injected $this->l10nFactory. This test verifies that the
	 * injected factory receives the findLanguage() call during listApps().
	 *
	 * If a regression reintroduces the static accessor, this test will fail:
	 * - on a recent NC master: with a fatal "undefined method" error;
	 * - on an older NC that still has the method: with "expected at least
	 *   once, got 0 times" on the mock expectation below.
	 */
	public function testListAppsUsesInjectedL10NFactory(): void {
		$this->exAppFetcher->method('get')->willReturn([$this->buildFakeApp()]);
		$this->exAppFetcher->method('getExAppsWithUpdates')->willReturn([]);

		$this->exAppService->method('getExAppsById')->willReturn([]);

		$this->config->method('getSystemValue')
			->with('app_install_overwrite', self::anything())
			->willReturn([]);

		// Key assertion: the injected l10nFactory must receive findLanguage().
		$this->l10nFactory->expects(self::atLeastOnce())
			->method('findLanguage')
			->willReturn('en');

		$response = $this->controller->listApps();

		self::assertInstanceOf(JSONResponse::class, $response);
		$data = $response->getData();
		self::assertSame('success', $data['status']);
		self::assertCount(1, $data['apps']);
		self::assertSame('fake_app', $data['apps'][0]['id']);
		self::assertSame('Fake App (en)', $data['apps'][0]['name']);
	}

	/**
	 * Also verify that the selected language actually drives translation
	 * lookup — i.e. that the injected factory's return value is what the
	 * controller uses to pick strings out of $app['translations'].
	 */
	public function testListAppsPicksTranslationForInjectedLanguage(): void {
		$this->exAppFetcher->method('get')->willReturn([$this->buildFakeApp()]);
		$this->exAppFetcher->method('getExAppsWithUpdates')->willReturn([]);

		$this->exAppService->method('getExAppsById')->willReturn([]);

		$this->config->method('getSystemValue')
			->with('app_install_overwrite', self::anything())
			->willReturn([]);

		$this->l10nFactory->method('findLanguage')->willReturn('de_DE');

		$response = $this->controller->listApps();
		$data = $response->getData();

		self::assertCount(1, $data['apps']);
		self::assertSame('Fake App (de)', $data['apps'][0]['name']);
		self::assertSame('Eine Test-App', $data['apps'][0]['description']);
	}

	public function testListAppsReadsTheInstalledExAppsOnce(): void {
		$this->exAppFetcher->method('get')->willReturn([$this->buildFakeApp(), $this->buildFakeApp(['id' => 'other_app'])]);
		$this->exAppFetcher->method('getExAppsWithUpdates')->willReturn([]);
		$this->exAppService->expects(self::never())->method('getExApp');
		$this->exAppService->expects(self::once())->method('getExAppsById')->willReturn([
			'fake_app' => new ExApp(['appid' => 'fake_app', 'version' => '0.9.0', 'name' => 'Fake App', 'enabled' => 1, 'daemon_config_name' => 'docker_daemon', 'status' => []]),
			'local_app' => new ExApp(['appid' => 'local_app', 'version' => '2.0.0', 'name' => 'Local App', 'port' => 9999, 'enabled' => 0, 'daemon_config_name' => 'docker_daemon', 'status' => []]),
		]);
		$this->exAppService->method('formatExAppInfo')->willReturn(['id' => 'local_app']);
		$this->config->method('getSystemValue')->willReturn([]);
		$this->l10nFactory->method('findLanguage')->willReturn('en');

		$apps = array_column($this->controller->listApps()->getData()['apps'], null, 'id');
		$state = static fn (string $id): array => [$apps[$id]['installed'], $apps[$id]['active'], $apps[$id]['version']];
		self::assertSame([true, true, '0.9.0'], $state('fake_app'));
		self::assertSame([false, false, '1.0.0'], $state('other_app'));
		self::assertSame([true, false, '2.0.0'], $state('local_app'));
		self::assertSame(['id' => 'local_app'], $apps['local_app']['appstoreData'], 'not the ExApp itself, which has the secret');
		self::assertCount(3, $apps);
	}

	/**
	 * force() marks an ExApp as compatible by adding its id to the
	 * `app_install_overwrite` system value. This mirrors the non-public
	 * OC\App\AppManager::overwriteNextcloudRequirement(); the same key is read
	 * back in getAppsForCategory(), so both sides must stay in sync.
	 *
	 * The id must be the one returned by cleanAppId(), not the raw input.
	 */
	public function testForceAppendsCleanedAppIdToOverwriteList(): void {
		$this->appManager->expects(self::once())
			->method('cleanAppId')
			->with('My_ExApp!')
			->willReturn('my_exapp');

		$this->config->method('getSystemValue')
			->with('app_install_overwrite', self::anything())
			->willReturn(['other_app']);

		$this->config->expects(self::once())
			->method('setSystemValue')
			->with('app_install_overwrite', ['other_app', 'my_exapp']);

		self::assertInstanceOf(JSONResponse::class, $this->controller->force('My_ExApp!'));
	}

	/**
	 * The duplicate check must compare the cleaned id against the stored list,
	 * so this passes a raw id that differs from the cleaned one.
	 */
	public function testForceDoesNotRewriteWhenAlreadyMarked(): void {
		$this->appManager->expects(self::once())
			->method('cleanAppId')
			->with('My_ExApp!')
			->willReturn('my_exapp');

		$this->config->method('getSystemValue')
			->with('app_install_overwrite', self::anything())
			->willReturn(['my_exapp']);

		$this->config->expects(self::never())->method('setSystemValue');

		self::assertInstanceOf(JSONResponse::class, $this->controller->force('My_ExApp!'));
	}

	public function testForceRecoversFromNonArrayOverwriteValue(): void {
		$this->appManager->method('cleanAppId')->willReturn('my_exapp');

		$this->config->method('getSystemValue')
			->with('app_install_overwrite', self::anything())
			->willReturn('not-an-array');

		$this->config->expects(self::once())
			->method('setSystemValue')
			->with('app_install_overwrite', ['my_exapp']);

		self::assertInstanceOf(JSONResponse::class, $this->controller->force('my_exapp'));
	}

	private function registerDockerExApp(bool $isHarp): ExApp {
		$deployConfig = $isHarp ? ['harp' => ['frp_address' => 'appapi-harp:8782']] : [];
		$exApp = new ExApp([
			'appid' => 'fake_app',
			'daemon_config_name' => 'docker_daemon',
			'enabled' => 0,
			'version' => '1.0.0',
		]);
		$exApp->setDeployConfig($deployConfig);
		$this->exAppService->method('getExApp')->with('fake_app')->willReturn($exApp);
		$this->daemonConfigService->method('getDaemonConfigByName')
			->willReturn(new DaemonConfig(['name' => 'docker_daemon', 'accepts_deploy_id' => 'docker-install', 'deploy_config' => $deployConfig]));
		$this->dockerActions->method('getAcceptsDeployId')->willReturn('docker-install');
		return $exApp;
	}

	public static function uninstallDataProvider(): array {
		return [
			'data removed' => [true, '', true],
			'data kept' => [false, '', false],
			'removal failed' => [true, 'Failed to remove ExApp', false],
		];
	}

	#[DataProvider('uninstallDataProvider')]
	public function testUninstallAppLogsTheDeletedData(bool $removeData, string $removeExAppError, bool $logged): void {
		$exApp = $this->registerDockerExApp(true);
		$this->dockerActions->method('removeExApp')->willReturn($removeExAppError);
		$this->exAppService->expects($logged ? self::once() : self::never())->method('logExAppDataDeleted')->with($exApp);
		$this->exAppService->expects(self::once())->method('unregisterExApp')->with('fake_app');

		$this->controller->uninstallApp('fake_app', $removeData);
	}

	public function testUninstallAppKeepsTheContainerOfADockerSocketProxyExApp(): void {
		$this->registerDockerExApp(false);
		$this->dockerActions->expects(self::never())->method('removeExApp');
		$this->exAppService->expects(self::never())->method('logExAppDataDeleted');
		$this->exAppService->expects(self::once())->method('unregisterExApp')->with('fake_app');

		$this->controller->uninstallApp('fake_app', true);
	}

	public static function uninstallKubernetesProvider(): array {
		return [
			'data removed' => [true, '', true],
			'data kept' => [false, '', false],
			'removal failed' => [true, 'Failed to remove K8s ExApp', false],
		];
	}

	#[DataProvider('uninstallKubernetesProvider')]
	public function testUninstallAppRemovesTheKubernetesResources(bool $removeData, string $removeError, bool $logged): void {
		$exApp = new ExApp(['appid' => 'fake_app', 'daemon_config_name' => 'k8s_daemon', 'enabled' => 0]);
		$daemonConfig = new DaemonConfig(['name' => 'k8s_daemon', 'accepts_deploy_id' => 'kubernetes-install', 'deploy_config' => ['harp' => ['exapp_direct' => true]]]);
		$this->exAppService->method('getExApp')->with('fake_app')->willReturn($exApp);
		$this->daemonConfigService->method('getDaemonConfigByName')->willReturn($daemonConfig);
		$this->dockerActions->method('getAcceptsDeployId')->willReturn('docker-install');
		$this->dockerActions->expects(self::never())->method('removeExApp');
		$this->kubernetesActions->expects(self::once())->method('removeExAppResources')
			->with($daemonConfig, 'fake_app', $removeData)->willReturn($removeError);
		$this->exAppService->expects($logged ? self::once() : self::never())->method('logExAppDataDeleted')->with($exApp);
		$this->exAppService->expects(self::once())->method('unregisterExApp')->with('fake_app');

		$this->controller->uninstallApp('fake_app', $removeData);
	}

	public function testEnableAppLogsTheInstallationWithoutTheValuesOfTheEnvironmentVariables(): void {
		$this->exAppService->method('getExApp')->with('fake_app')->willReturn(null);
		$this->exAppService->expects(self::once())->method('logExAppInstallRequested')
			->with('fake_app', 'harp_proxy', ['API_TOKEN', 'MODE'], ['/srv/models:/models:ro', '/srv/cache:/cache:rw']);
		$this->service->expects(self::once())->method('runOccCommand')
			->with(['app_api:app:register', '--silent', 'fake_app', 'harp_proxy', '--env', 'API_TOKEN=secret', '--env', 'MODE=fast',
				'--mount', '/srv/models:/models:ro', '--mount', '/srv/cache:/cache:rw'])
			->willReturn(false);

		$this->controller->enableApp('fake_app', 'harp_proxy', [
			'environment_variables' => ['API_TOKEN' => 'secret', 'MODE' => 'fast'],
			'mounts' => [
				['hostPath' => '/srv/models', 'containerPath' => '/models', 'readonly' => true],
				['hostPath' => '/srv/cache', 'containerPath' => '/cache', 'readonly' => false],
			],
		]);
	}

	public function testUpdateAppLogsTheUpdate(): void {
		$exApp = $this->registerDockerExApp(true);
		$this->exAppFetcher->method('getExAppsWithUpdates')->willReturn([['id' => 'fake_app']]);
		$this->exAppService->expects(self::once())->method('logExAppUpdateRequested')->with($exApp);
		$this->service->expects(self::once())->method('runOccCommand')->willReturn(false);

		$this->controller->updateApp('fake_app');
	}

	public function testUpdateAppCanRepeatAFinishedUpdateForTheSameVersion(): void {
		$this->registerDockerExApp(true);
		$this->exAppFetcher->method('getExAppsWithUpdates')->willReturn([['id' => 'fake_app']]);
		$this->service->method('runOccCommand')->willReturn(true);

		self::assertSame(Http::STATUS_OK, $this->controller->updateApp('fake_app')->getStatus());
	}

	public function testUpdateAppRefusesADockerSocketProxyExApp(): void {
		$this->registerDockerExApp(false);
		$this->exAppFetcher->method('getExAppsWithUpdates')->willReturn([['id' => 'fake_app']]);
		$this->exAppService->expects(self::never())->method('logExAppUpdateRequested');
		$this->service->expects(self::never())->method('runOccCommand');

		$response = $this->controller->updateApp('fake_app');
		self::assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		self::assertSame(['data' => ['message' => DockerActions::DOCKER_SOCKET_PROXY_EXAPP_ERROR]], $response->getData());
	}

	public function testGetAppLogsOfADockerSocketProxyExAppAnswersThatItIsNotSupported(): void {
		$this->registerDockerExApp(false);
		$this->dockerActions->expects(self::never())->method('initGuzzleClient');
		$this->dockerActions->expects(self::never())->method('getContainerLogs');

		$response = $this->controller->getAppLogs('fake_app');

		self::assertSame(
			json_encode(['error' => DockerActions::DOCKER_SOCKET_PROXY_EXAPP_ERROR], JSON_UNESCAPED_SLASHES),
			$response->render(),
		);
	}

	public function testEnableAppRefusesToInstallOnADockerSocketProxyDaemon(): void {
		$this->exAppService->method('getExApp')->with('fake_app')->willReturn(null);
		$this->daemonConfigService->method('getDaemonConfigByName')->with('dsp_daemon')
			->willReturn(new DaemonConfig(['name' => 'dsp_daemon', 'accepts_deploy_id' => 'docker-install', 'deploy_config' => []]));
		$this->dockerActions->method('getAcceptsDeployId')->willReturn('docker-install');
		$this->exAppService->expects(self::never())->method('logExAppInstallRequested');
		$this->service->expects(self::never())->method('runOccCommand');

		$response = $this->controller->enableApp('fake_app', 'dsp_daemon');
		self::assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
	}
}
