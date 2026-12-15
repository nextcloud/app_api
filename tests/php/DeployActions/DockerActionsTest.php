<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Tests\php\DeployActions;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OCA\AppAPI\AppInfo\Application;
use OCA\AppAPI\Db\DaemonConfig;
use OCA\AppAPI\Db\ExApp;
use OCA\AppAPI\DeployActions\DockerActions;
use OCA\AppAPI\Service\AppAPICommonService;
use OCA\AppAPI\Service\ExAppDeployOptionsService;
use OCA\AppAPI\Service\ExAppService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\ICertificateManager;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use ReflectionProperty;

class DockerActionsTest extends TestCase {
	private DockerActions $dockerActions;
	private IAppConfig&MockObject $appConfig;

	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(IAppConfig::class);

		$this->dockerActions = new DockerActions(
			$this->createMock(LoggerInterface::class),
			$this->appConfig,
			$this->createMock(IConfig::class),
			$this->createMock(ICertificateManager::class),
			$this->createMock(IAppManager::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(AppAPICommonService::class),
			$this->createMock(ExAppService::class),
			$this->createMock(ITempManager::class),
			$this->createMock(ICrypto::class),
			$this->createMock(ExAppDeployOptionsService::class),
		);
	}

	public function testPullImageReportsStreamErrorAfterHttpSuccess(): void {
		$body = '{"status":"Pulling fs layer","id":"abc"}' . "\n"
			. '{"errorDetail":{"message":"pull denied"},"error":"pull denied"}' . "\n";
		$handler = new MockHandler([new Response(200, [], $body)]);
		$client = new Client(['handler' => HandlerStack::create($handler)]);
		(new ReflectionProperty(DockerActions::class, 'guzzleClient'))->setValue($this->dockerActions, $client);

		self::assertSame('pull denied', $this->dockerActions->pullImageInternal('http://localhost', new ExApp(), 0, 94, 'test/app'));
	}

	public function testPullImageReportsStreamErrorOverLocalSocket(): void {
		$body = '{"status":"Pulling fs layer","id":"abc"}' . "\n"
			. '{"errorDetail":{"message":"pull denied"},"error":"pull denied"}' . "\n";
		$handler = new MockHandler([new Response(200, [], $body)]);
		$client = new Client(['handler' => HandlerStack::create($handler)]);
		(new ReflectionProperty(DockerActions::class, 'guzzleClient'))->setValue($this->dockerActions, $client);
		(new ReflectionProperty(DockerActions::class, 'useSocket'))->setValue($this->dockerActions, true);

		self::assertSame('pull denied', $this->dockerActions->pullImageInternal('http://localhost', new ExApp(), 0, 94, 'test/app'));
	}

	public function testGetDockerApiVersionReturnsDefaultWhenNoConfigSet(): void {
		$this->appConfig->expects(self::once())
			->method('getValueString')
			->with(Application::APP_ID, 'docker_api_version', '', true)
			->willReturn('');

		self::assertSame(DockerActions::DOCKER_API_VERSION, $this->dockerActions->getDockerApiVersion());
	}

	public function testGetDockerApiVersionReturnsCustomVersionFromConfig(): void {
		$this->appConfig->expects(self::once())
			->method('getValueString')
			->with(Application::APP_ID, 'docker_api_version', '', true)
			->willReturn('v1.43');

		self::assertSame('v1.43', $this->dockerActions->getDockerApiVersion());
	}

	public function testBuildApiUrlUsesDefaultVersion(): void {
		$this->appConfig->method('getValueString')
			->with(Application::APP_ID, 'docker_api_version', '', true)
			->willReturn('');

		$url = $this->dockerActions->buildApiUrl('http://localhost', '_ping');

		self::assertSame('http://localhost/' . DockerActions::DOCKER_API_VERSION . '/_ping', $url);
	}

	public function testBuildApiUrlUsesCustomVersion(): void {
		$this->appConfig->method('getValueString')
			->with(Application::APP_ID, 'docker_api_version', '', true)
			->willReturn('v1.43');

		$url = $this->dockerActions->buildApiUrl('http://localhost', '_ping');

		self::assertSame('http://localhost/v1.43/_ping', $url);
	}

	public function testBuildApiUrlWithContainerRoute(): void {
		$this->appConfig->method('getValueString')
			->with(Application::APP_ID, 'docker_api_version', '', true)
			->willReturn('v1.41');

		$url = $this->dockerActions->buildApiUrl(
			'http://localhost:8780',
			sprintf('containers/%s/json', 'nc_app_test')
		);

		self::assertSame('http://localhost:8780/v1.41/containers/nc_app_test/json', $url);
	}

	public static function imageNameProvider(): array {
		return [
			'no registry mappings' => [[], 'ghcr.io'],
			'mapped registry' => [[['from' => 'ghcr.io', 'to' => 'registry.example.com/']], 'registry.example.com'],
			'mapping of another registry' => [[['from' => 'docker.io', 'to' => 'registry.example.com']], 'ghcr.io'],
			'local keeps the image name' => [[['from' => 'ghcr.io', 'to' => 'local']], 'ghcr.io'],
		];
	}

	#[DataProvider('imageNameProvider')]
	public function testBuildBaseImageName(array $registries, string $expectedRegistry): void {
		$imageParams = ['image_src' => 'ghcr.io', 'image_name' => 'nextcloud/test-deploy', 'image_tag' => 'release'];
		$daemonConfig = new DaemonConfig(['deploy_config' => ['registries' => $registries]]);

		self::assertSame(
			$expectedRegistry . '/nextcloud/test-deploy:release',
			$this->dockerActions->buildBaseImageName($imageParams, $daemonConfig),
		);
	}

	#[DataProvider('imageNameProvider')]
	public function testBuildExtendedImageName(array $registries, string $expectedRegistry): void {
		$imageParams = ['image_src' => 'ghcr.io', 'image_name' => 'nextcloud/test-deploy', 'image_tag' => 'release'];
		$daemonConfig = new DaemonConfig([
			'deploy_config' => ['registries' => $registries, 'computeDevice' => ['id' => 'cuda']],
		]);

		$buildExtendedImageName = new ReflectionMethod($this->dockerActions, 'buildExtendedImageName');
		self::assertSame(
			$expectedRegistry . '/nextcloud/test-deploy:release-cuda',
			$buildExtendedImageName->invoke($this->dockerActions, $imageParams, $daemonConfig),
		);
	}

	public function testBuildExtendedImageNameWithoutComputeDevice(): void {
		$imageParams = ['image_src' => 'ghcr.io', 'image_name' => 'nextcloud/test-deploy', 'image_tag' => 'release'];
		$daemonConfig = new DaemonConfig(['deploy_config' => ['registries' => []]]);

		$buildExtendedImageName = new ReflectionMethod($this->dockerActions, 'buildExtendedImageName');
		self::assertNull($buildExtendedImageName->invoke($this->dockerActions, $imageParams, $daemonConfig));
	}

	public static function shouldPullImageProvider(): array {
		$local = ['from' => 'ghcr.io', 'to' => 'local'];
		return [
			'no registry mappings' => [[], true],
			'mapped to a mirror' => [[['from' => 'ghcr.io', 'to' => 'registry.example.com']], true],
			'mapped to local' => [[$local], false],
			'local mapping of another registry' => [[['from' => 'docker.io', 'to' => 'local']], true],
			'malformed entries are ignored' => [['ghcr.io', ['from' => 'ghcr.io'], ['to' => 'local'], $local], false],
			'legacy duplicate source: the first entry wins' => [
				[$local, ['from' => 'ghcr.io', 'to' => 'registry.example.com']],
				false,
			],
			'local with a trailing slash' => [[['from' => 'ghcr.io', 'to' => 'local/']], false],
			'legacy duplicate source, mirror first: the mirror is pulled' => [
				[['from' => 'ghcr.io', 'to' => 'registry.example.com'], $local],
				true,
			],
		];
	}

	#[DataProvider('shouldPullImageProvider')]
	public function testShouldPullImage(array $registries, bool $expected): void {
		$imageParams = ['image_src' => 'ghcr.io', 'image_name' => 'nextcloud/test-deploy', 'image_tag' => 'release'];
		$daemonConfig = new DaemonConfig(['deploy_config' => ['registries' => $registries]]);

		$shouldPullImage = new ReflectionMethod($this->dockerActions, 'shouldPullImage');
		self::assertSame($expected, $shouldPullImage->invoke($this->dockerActions, $imageParams, $daemonConfig));
	}

	public function testBuildDeployParamsRoundsTheResourceLimits(): void {
		// What the admin settings store for a CPU limit of 1.07.
		$daemonConfig = new DaemonConfig(['deploy_config' => [
			'computeDevice' => ['id' => 'cpu'],
			'resourceLimits' => ['nanoCPUs' => 1.07 * 1000000000],
		]]);
		$appInfo = ['id' => 'test-deploy', 'name' => 'Test Deploy', 'version' => '1.0.0', 'port' => 23000, 'secret' => 'secret', 'external-app' => []];

		$params = $this->dockerActions->buildDeployParams($daemonConfig, $appInfo);

		self::assertSame(['nanoCPUs' => 1070000000], $params['container_params']['resourceLimits']);
	}

	public function testInitGuzzleClientForHarpWithoutKey(): void {
		// What "Check connection" sends for a HaRP daemon before a key is typed.
		$daemonConfig = new DaemonConfig([
			'protocol' => 'http',
			'host' => 'localhost:8780',
			'deploy_config' => ['haproxy_password' => '', 'harp' => ['docker_socket_port' => 24000]],
		]);

		$this->dockerActions->initGuzzleClient($daemonConfig);

		$guzzleClient = (new ReflectionProperty($this->dockerActions, 'guzzleClient'))->getValue($this->dockerActions);
		self::assertNull($guzzleClient->getConfig('auth'));
		self::assertSame('', $guzzleClient->getConfig('headers')['harp-shared-key']);
	}
}
