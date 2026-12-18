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
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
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
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

class DockerActionsTest extends TestCase {
	private DockerActions $dockerActions;
	private IAppConfig&MockObject $appConfig;
	private LoggerInterface&MockObject $logger;
	private ExAppService&MockObject $exAppService;

	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->exAppService = $this->createMock(ExAppService::class);
		$this->dockerActions = $this->createDockerActions($this->createMock(IConfig::class), $this->createMock(ICertificateManager::class));
	}

	/**
	 * @param list<non-empty-string> $mockedMethods
	 */
	private function createDockerActions(IConfig $config, ICertificateManager $certificateManager, array $mockedMethods = []): DockerActions&MockObject {
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('decrypt')->willReturnCallback(static fn (string $value): string => substr($value, strlen('encrypted:')));

		return $this->getMockBuilder(DockerActions::class)->onlyMethods($mockedMethods)->setConstructorArgs([
			$this->logger,
			$this->appConfig,
			$config,
			$certificateManager,
			$this->createMock(IAppManager::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(AppAPICommonService::class),
			$this->exAppService,
			$crypto,
			$this->createMock(ExAppDeployOptionsService::class),
		])->getMock();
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
			'registry error for the extended image' => [
				new Response(500, [], '{"message":"connection refused"}'),
				'Failed to pull image ghcr.io/test/app:1.0-cuda, status code 500: connection refused, trying the base image',
			],
			'no extended image' => [new Response(404, [], '{"message":"ghcr.io/test/app:1.0-cuda: not found"}'), null],
			'no extended image for this platform, Docker 27' => [new Response(200, [], '{"status":"Pulling from test/app","id":"1.0-cuda"}' . "\n"
				. '{"errorDetail":{"message":"no matching manifest for linux/arm64/v8 in the manifest list entries"},"error":"no matching manifest for linux/arm64/v8 in the manifest list entries"}' . "\n"), null],
		];
	}

	#[DataProvider('extendedImageFailureProvider')]
	public function testPullImageFallsBackToTheBaseImage(Response $extendedResponse, ?string $warning): void {
		$handler = $this->mockDockerResponses($extendedResponse, new Response(200, [], self::PULL_COMPLETE), new Response(200));
		$this->logger->expects($warning === null ? self::never() : self::once())->method('warning')->with($warning ?? '');
		$imageParams = ['image_src' => 'ghcr.io', 'image_name' => 'test/app', 'image_tag' => '1.0'];
		$daemonConfig = new DaemonConfig(['deploy_config' => ['computeDevice' => ['id' => 'cuda']]]);

		$imageId = '';
		self::assertSame('', $this->dockerActions->pullImage('http://localhost', $imageParams, new ExApp(), 0, 94, $daemonConfig, $imageId));
		self::assertSame('ghcr.io/test/app:1.0', $imageId);
		self::assertSame(0, $handler->count());
	}

	#[DataProvider('brokenDownloadProvider')]
	public function testPullImageDoesNotReplaceABrokenExtendedImageWithTheBaseImage(StreamInterface $body, string $error): void {
		$this->mockDockerResponses(new Response(200, [], $body), new Response(404));
		$daemonConfig = new DaemonConfig(['deploy_config' => ['computeDevice' => ['id' => 'cuda']]]);
		$imageId = '';

		self::assertStringContainsString($error, $this->dockerActions->pullImage(
			'http://localhost', ['image_src' => 'ghcr.io', 'image_name' => 'test/app', 'image_tag' => '1.0'], new ExApp(), 0, 94, $daemonConfig, $imageId,
		));
		self::assertSame('ghcr.io/test/app:1.0-cuda', $imageId);
	}

	public static function brokenDownloadProvider(): array {
		return ['Docker reports it' => [Utils::streamFor(self::PULL_BROKEN_MID_STREAM), 'short read: unexpected EOF']] + self::interruptedPullProvider();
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

	#[DataProvider('interruptedPullProvider')]
	public function testPullImageReportsALostConnection(StreamInterface $body, string $error): void {
		$this->mockDockerResponses(new Response(200, [], $body), new Response(404));
		$imageId = '';

		self::assertStringContainsString($error, $this->dockerActions->pullImage(
			'http://localhost', ['image_src' => 'ghcr.io', 'image_name' => 'test/app', 'image_tag' => '1.0'], new ExApp(), 0, 94, new DaemonConfig(['deploy_config' => []]), $imageId,
		));
	}

	public static function interruptedPullProvider(): array {
		return [
			'the stream just ends' => [Utils::streamFor('{"status":"Downloading","id":"abc"}' . "\n"), 'the download was interrupted'],
			'the stream cannot be read' => [new PumpStream(static fn () => throw new RuntimeException('Unable to read from stream')), 'Unable to read from stream'],
		];
	}

	public function testPullImageReportsAMissingImageOfALocalRegistry(): void {
		$this->mockDockerResponses(new Response(404));
		$daemonConfig = new DaemonConfig(['deploy_config' => ['registries' => [['from' => 'ghcr.io', 'to' => 'local']]]]);
		$imageId = '';

		self::assertStringContainsString(
			'ghcr.io/nextcloud/test-deploy:release not found',
			$this->dockerActions->pullImage('http://localhost', ['image_src' => 'ghcr.io', 'image_name' => 'nextcloud/test-deploy', 'image_tag' => 'release'], new ExApp(), 0, 94, $daemonConfig, $imageId),
		);
	}

	/**
	 * @param list<Response> $responses
	 */
	#[DataProvider('pullWithoutProgressProvider')]
	public function testPullImageWithoutProgressDoesNotWriteTheStatus(string $registry, array $responses, string $computeDevice = 'cpu'): void {
		$this->mockDockerResponses(...$responses);
		$this->exAppService->expects(self::never())->method('setAppDeployProgress');
		$daemonConfig = new DaemonConfig(['deploy_config' => ['registries' => [['from' => 'ghcr.io', 'to' => $registry]], 'computeDevice' => ['id' => $computeDevice]]]);
		$imageId = '';

		self::assertSame('', $this->dockerActions->pullImage('http://localhost', ['image_src' => 'ghcr.io', 'image_name' => 'test/app', 'image_tag' => '1.0'], new ExApp(), 0, 0, $daemonConfig, $imageId));
	}

	/**
	 * @return array<string, array{0: string, 1: list<Response>, 2?: string}>
	 */
	public static function pullWithoutProgressProvider(): array {
		return [
			'pulled' => ['ghcr.io', [new Response(200, [], self::PULL_COMPLETE), new Response(200)]],
			'on the host' => ['local', [new Response(404), new Response(200)]],
			'on the host, for the compute device' => ['local', [new Response(200)], 'cuda'],
		];
	}

	public function testAnInstallationReportsTheProgressOfTheDownload(): void {
		$this->dockerActions = $this->createDockerActions($this->createMock(IConfig::class), $this->createMock(ICertificateManager::class), ['initGuzzleClient', 'removeExApp']);
		$this->dockerActions->method('removeExApp')->willReturn('stop here');
		$this->mockDockerResponses(new Response(200, [], self::PULL_COMPLETE), new Response(200));
		$progress = [];
		$this->exAppService->method('setAppDeployProgress')->willReturnCallback(function (ExApp $exApp, int $percent) use (&$progress): void {
			$progress[] = $percent;
		});

		$this->dockerActions->deployExApp(new ExApp(), new DaemonConfig(['deploy_config' => ['harp' => []]]), [
			'image_params' => ['image_src' => 'ghcr.io', 'image_name' => 'test/app', 'image_tag' => '1.0'], 'container_params' => ['name' => 'test_app'],
		]);

		self::assertSame([0, 94, 95], $progress);
	}

	#[DataProvider('pulledImageProvider')]
	public function testDeployExAppPullsTheImageUnlessTheCallerDid(?string $imageId, int $pulls): void {
		$this->dockerActions = $this->createDockerActions($this->createMock(IConfig::class), $this->createMock(ICertificateManager::class), ['initGuzzleClient', 'pullImage', 'removeExApp']);
		$this->dockerActions->expects(self::exactly($pulls))->method('pullImage')
			->willReturnCallback(function (string $dockerUrl, array $params, ExApp $exApp, int $startPercent, int $maxPercent, DaemonConfig $daemonConfig, string &$pulledImageId): string {
				$pulledImageId = 'ghcr.io/test/app:1.0';
				return '';
			});
		$handler = $this->mockDockerResponses(new Response(500));

		$this->dockerActions->deployExApp(new ExApp(), new DaemonConfig(['deploy_config' => ['harp' => []]]), ['image_params' => [], 'container_params' => ['name' => 'test_app']], $imageId);

		self::assertSame($imageId ?? 'ghcr.io/test/app:1.0', json_decode((string)$handler->getLastRequest()->getBody(), true)['image_id']);
	}

	/**
	 * @return array<string, array{?string, int}>
	 */
	public static function pulledImageProvider(): array {
		return ['install' => [null, 1], 'update' => ['ghcr.io/test/app:2.0', 0]];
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

		$guzzleClient = (new ReflectionProperty(DockerActions::class, 'guzzleClient'))->getValue($this->dockerActions);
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

		$guzzleClient = (new ReflectionProperty(DockerActions::class, 'guzzleClient'))->getValue($dockerActions);
		self::assertSame($expectedVerify, $guzzleClient->getConfig('verify'));
		self::assertSame('a_shared_key', $guzzleClient->getConfig('headers')['harp-shared-key']);
	}
}
