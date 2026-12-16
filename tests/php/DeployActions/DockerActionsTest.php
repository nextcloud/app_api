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
use GuzzleHttp\Psr7\NoSeekStream;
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
	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->dockerActions = $this->createDockerActions($this->createMock(IConfig::class), $this->createMock(ICertificateManager::class));
	}

	private function createDockerActions(IConfig $config, ICertificateManager $certificateManager): DockerActions {
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('decrypt')->willReturnCallback(static fn (string $value): string => substr($value, strlen('encrypted:')));

		return new DockerActions(
			$this->logger,
			$this->appConfig,
			$config,
			$certificateManager,
			$this->createMock(IAppManager::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(AppAPICommonService::class),
			$this->createMock(ExAppService::class),
			$crypto,
			$this->createMock(ExAppDeployOptionsService::class),
		);
	}

	private const PULL_BROKEN_MID_STREAM = '{"status":"Pulling fs layer","id":"abc"}' . "\n"
		. '{"errorDetail":{"message":"short read: unexpected EOF"},"error":"short read: unexpected EOF"}' . "\r\n";
	private const PULL_COMPLETE = '{"status":"Pulling fs layer","id":"abc"}' . "\n"
		. '{"status":"Pull complete","id":"abc"}' . "\n";

	private function mockDockerResponses(Response ...$responses): MockHandler {
		// A streamed response body cannot be rewound, so Guzzle leaves it out of its exceptions
		$handler = new MockHandler(array_map(static fn (Response $r): Response => $r->withBody(new NoSeekStream($r->getBody())), $responses));
		$client = new Client(['handler' => HandlerStack::create($handler)]);
		(new ReflectionProperty(DockerActions::class, 'guzzleClient'))->setValue($this->dockerActions, $client);
		return $handler;
	}

	public function testPullImageReportsStreamErrorAfterHttpSuccess(): void {
		$this->mockDockerResponses(new Response(200, [], self::PULL_BROKEN_MID_STREAM));

		self::assertSame(
			'Failed to pull image test/app: short read: unexpected EOF',
			$this->dockerActions->pullImageInternal('http://localhost', new ExApp(), 0, 94, 'test/app'),
		);
	}

	public function testPullImageReportsDockerReasonForErrorStatus(): void {
		$this->mockDockerResponses(new Response(404, [], '{"message":"test/app: not found"}'));

		$statusCode = 0;
		self::assertSame(
			'Failed to pull image test/app, status code 404: test/app: not found',
			$this->dockerActions->pullImageInternal('http://localhost', new ExApp(), 0, 94, 'test/app', $statusCode),
		);
		self::assertSame(404, $statusCode);
	}

	public function testPullImageNamesTheDaemonWhenItRefusesThePull(): void {
		// HaRP answers a wrong shared key itself, in plain text
		$this->mockDockerResponses(new Response(401, [], '401 Unauthorized'));

		self::assertSame(
			'Failed to pull image test/app via "http://localhost": 401 Unauthorized',
			$this->dockerActions->pullImageInternal('http://localhost', new ExApp(), 0, 94, 'test/app'),
		);
	}

	public static function extendedImageFailureProvider(): array {
		return [
			'extended image breaks mid-pull' => [
				new Response(200, [], self::PULL_BROKEN_MID_STREAM),
				'Failed to pull image ghcr.io/test/app:1.0-cuda: short read: unexpected EOF, trying the base image',
			],
			'registry error for the extended image' => [
				new Response(500, [], '{"message":"connection refused"}'),
				'Failed to pull image ghcr.io/test/app:1.0-cuda, status code 500: connection refused, trying the base image',
			],
			'no extended image' => [new Response(404, [], '{"message":"ghcr.io/test/app:1.0-cuda: not found"}'), null],
		];
	}

	#[DataProvider('extendedImageFailureProvider')]
	public function testPullImageFallsBackToTheBaseImage(Response $extendedResponse, ?string $warning): void {
		$handler = $this->mockDockerResponses($extendedResponse, new Response(200, [], self::PULL_COMPLETE));
		$this->logger->expects($warning === null ? self::never() : self::once())->method('warning')->with($warning ?? '');
		$imageParams = ['image_src' => 'ghcr.io', 'image_name' => 'test/app', 'image_tag' => '1.0'];
		$daemonConfig = new DaemonConfig(['deploy_config' => ['computeDevice' => ['id' => 'cuda']]]);

		$imageId = '';
		self::assertSame('', $this->dockerActions->pullImage('http://localhost', $imageParams, new ExApp(), 0, 94, $daemonConfig, $imageId));
		self::assertSame('ghcr.io/test/app:1.0', $imageId);
		self::assertSame(0, $handler->count());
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

	public static function dockerSocketProxyProvider(): array {
		return [
			'Docker without HaRP' => ['docker-install', [], true],
			'Docker with HaRP' => ['docker-install', ['harp' => ['frp_address' => 'appapi-harp:8782']], false],
			'manual install without HaRP' => ['manual-install', [], false],
			'Kubernetes' => ['kubernetes-install', ['harp' => ['exapp_direct' => true]], false],
		];
	}

	#[DataProvider('dockerSocketProxyProvider')]
	public function testIsDockerSocketProxy(string $acceptsDeployId, array $deployConfig, bool $expected): void {
		$daemonConfig = new DaemonConfig(['accepts_deploy_id' => $acceptsDeployId, 'deploy_config' => $deployConfig]);

		self::assertSame($expected, DockerActions::isDockerSocketProxy($daemonConfig));
	}

	public static function dockerSocketProxyExAppUrlProvider(): array {
		return [
			'host network' => ['http', 'dsp:2375', ['net' => 'host'], 'http://localhost:23000', []],
			'Docker network' => ['http', 'dsp:2375', ['net' => 'nextcloud'], 'http://test-deploy:23000', []],
			'remote over HTTPS' => ['https', 'dsp.example.com:2375', ['net' => 'host', 'haproxy_password' => 'encrypted:a_password'], 'https://dsp.example.com:23000', [DockerActions::APP_API_HAPROXY_USER, 'a_password']],
			'overridden host' => ['http', 'dsp:2375', ['net' => 'host', 'additional_options' => ['OVERRIDE_APP_HOST' => '10.0.0.5']], 'http://10.0.0.5:23000', []],
		];
	}

	#[DataProvider('dockerSocketProxyExAppUrlProvider')]
	public function testResolveExAppUrlReachesADockerSocketProxyExAppDirectly(string $protocol, string $host, array $deployConfig, string $expectedUrl, array $expectedAuth): void {
		$auth = [];

		self::assertSame($expectedUrl, $this->dockerActions->resolveExAppUrl('test-deploy', $protocol, $host, $deployConfig, 23000, $auth));
		self::assertSame($expectedAuth, $auth);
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

	public static function harpProtocolProvider(): array {
		return [
			'HTTPS' => ['https', '/var/www/html/data/nextcloud.crt'],
			'HTTP' => ['http', true],
		];
	}

	#[DataProvider('harpProtocolProvider')]
	public function testInitGuzzleClientVerifiesHttpsHarpWithTheNextcloudCaBundle(string $protocol, string|bool $expectedVerify): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->with('installed', false)->willReturn(true);
		$certificateManager = $this->createMock(ICertificateManager::class);
		$certificateManager->method('getAbsoluteBundlePath')->willReturn('/var/www/html/data/nextcloud.crt');
		$dockerActions = $this->createDockerActions($config, $certificateManager);

		$dockerActions->initGuzzleClient(new DaemonConfig([
			'protocol' => $protocol,
			'host' => 'harp.example.com:8780',
			'deploy_config' => ['haproxy_password' => 'encrypted:a_shared_key', 'harp' => ['docker_socket_port' => 24000]],
		]));

		$guzzleClient = (new ReflectionProperty($dockerActions, 'guzzleClient'))->getValue($dockerActions);
		self::assertSame($expectedVerify, $guzzleClient->getConfig('verify'));
		self::assertSame('a_shared_key', $guzzleClient->getConfig('headers')['harp-shared-key']);
	}
}
