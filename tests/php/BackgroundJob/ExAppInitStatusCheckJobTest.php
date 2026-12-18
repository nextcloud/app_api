<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Tests\php\BackgroundJob;

use OCA\AppAPI\BackgroundJob\ExAppInitStatusCheckJob;
use OCA\AppAPI\Db\ExApp;
use OCA\AppAPI\Db\ExAppMapper;
use OCA\AppAPI\Service\AppAPIService;
use OCA\AppAPI\Service\ExAppService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class ExAppInitStatusCheckJobTest extends TestCase {
	private const NOW = 1_800_000_000;

	private ExAppMapper&MockObject $mapper;
	private AppAPIService&MockObject $service;
	private ExAppService&MockObject $exAppService;
	/** @var array<string, string> */
	private array $config = [];

	protected function setUp(): void {
		parent::setUp();

		$this->mapper = $this->createMock(ExAppMapper::class);
		$this->service = $this->createMock(AppAPIService::class);
		$this->exAppService = $this->createMock(ExAppService::class);
	}

	private function runJob(array $status): void {
		$exApp = new ExApp();
		$exApp->setAppid('test_app');
		$exApp->setStatus($status);
		$this->mapper->method('findAll')->willReturn([$exApp]);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAllValues')
			->willReturnCallback(fn (string $app, string $prefix): array => array_intersect_key($this->config, [$prefix => true]));

		$job = new ExAppInitStatusCheckJob($time, $this->mapper, $this->service, $this->exAppService, $appConfig);
		(new ReflectionMethod($job, 'run'))->invoke($job, null);
	}

	public static function interruptedDeployments(): array {
		return [
			'pulling the image' => [['deploy' => 0, 'init' => 0, 'action' => 'deploy', 'type' => 'install', 'error' => '']],
			'waiting for the heartbeat' => [['deploy' => 100, 'init' => 0, 'action' => 'healthcheck', 'type' => 'install', 'error' => '']],
			'updating' => [['deploy' => 0, 'init' => 100, 'action' => 'deploy', 'type' => 'update', 'error' => '', 'init_start_time' => self::NOW - 86400]],
		];
	}

	#[DataProvider('interruptedDeployments')]
	public function testDeploymentPastTheTimeoutGetsAnError(array $status): void {
		$this->exAppService->expects(self::once())->method('setAppDeployProgress')
			->with(self::anything(), 0, 'ExApp test_app deployment timed out (90m)');
		$this->service->expects(self::never())->method('setAppInitProgress');

		$this->runJob($status + ['deploy_start_time' => self::NOW - 90 * 60]);
	}

	public static function deploymentsLeftAlone(): array {
		return [
			'still within the timeout' => [['action' => 'deploy', 'error' => '', 'deploy_start_time' => self::NOW - 89 * 60]],
			'already failed' => [['action' => 'deploy', 'error' => 'Image pull failed', 'deploy_start_time' => self::NOW - 86400]],
			'deployed and initialized' => [['action' => '', 'error' => '', 'deploy_start_time' => self::NOW - 86400]],
		];
	}

	#[DataProvider('deploymentsLeftAlone')]
	public function testDeploymentIsLeftAlone(array $status): void {
		$this->exAppService->expects(self::never())->method('setAppDeployProgress');

		$this->runJob($status + ['deploy' => 0, 'init' => 100, 'type' => 'install']);
	}

	public function testDeployTimeoutIsConfigurable(): void {
		$this->config['deploy_timeout'] = '180';
		$this->exAppService->expects(self::never())->method('setAppDeployProgress');

		$this->runJob(['deploy' => 0, 'init' => 0, 'action' => 'deploy', 'type' => 'install', 'error' => '', 'deploy_start_time' => self::NOW - 179 * 60]);
	}

	public static function invalidTimeouts(): array {
		return [
			'zero' => ['0'],
			'negative' => ['-5'],
			'not a number' => ['abc'],
			'empty' => [''],
		];
	}

	#[DataProvider('invalidTimeouts')]
	public function testInvalidDeployTimeoutUsesTheDefault(string $value): void {
		$this->config['deploy_timeout'] = $value;
		$this->exAppService->expects(self::never())->method('setAppDeployProgress');

		$this->runJob(['deploy' => 0, 'init' => 0, 'action' => 'deploy', 'type' => 'install', 'error' => '', 'deploy_start_time' => self::NOW - 89 * 60]);
	}

	public function testInvalidInitTimeoutUsesTheDefault(): void {
		$this->config['init_timeout'] = '0';
		$this->service->expects(self::never())->method('setAppInitProgress');

		$this->runJob(['deploy' => 100, 'init' => 50, 'action' => 'init', 'type' => 'install', 'error' => '',
			'deploy_start_time' => self::NOW - 86400, 'init_start_time' => self::NOW - 39 * 60]);
	}

	#[TestWith(['init'])]
	#[TestWith([''])]  // enabled by hand after an interrupted update
	public function testInitializationPastTheTimeoutStillGetsAnError(string $action): void {
		$this->service->expects(self::once())->method('setAppInitProgress')
			->with(self::anything(), 0, self::stringContains('initialization timed out'));
		$this->exAppService->expects(self::never())->method('setAppDeployProgress');

		$this->runJob(['deploy' => 100, 'init' => 50, 'action' => $action, 'type' => 'install', 'error' => '',
			'deploy_start_time' => self::NOW - 86400, 'init_start_time' => self::NOW - 40 * 60]);
	}

	#[TestWith(['deploy'])]
	#[TestWith(['healthcheck'])]
	public function testARunningUpdateDoesNotGetTheTimeoutOfTheInstalledVersion(string $action): void {
		$this->service->expects(self::never())->method('setAppInitProgress');
		$this->exAppService->expects(self::never())->method('setAppDeployProgress');

		$this->runJob(['deploy' => 0, 'init' => 0, 'action' => $action, 'type' => 'update', 'error' => '',
			'deploy_start_time' => self::NOW - 60, 'init_start_time' => self::NOW - 86400]);
	}
}
