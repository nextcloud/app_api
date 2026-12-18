<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Tests\php\Fetcher;

use OCA\AppAPI\Fetcher\ExAppFetcher;
use OCA\AppAPI\Service\ExAppService;
use OCA\AppAPI\Tests\php\Controller\RegistersFakeExAppTrait;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('DB')]
class ExAppFetcherTest extends TestCase {
	use RegistersFakeExAppTrait;

	private const TEST_APP_ID = 'phpunit_fetcher_fake';

	protected function setUp(): void {
		parent::setUp();
		$this->insertFakeExApp(self::TEST_APP_ID, 19031);
	}

	protected function tearDown(): void {
		$this->deleteFakeExApp(self::TEST_APP_ID);
		parent::tearDown();
	}

	/**
	 * The fake ExApp has version 1.0.0
	 */
	public function testGetExAppsWithUpdatesReturnsInstalledExAppsWithANewerRelease(): void {
		$fetcher = $this->createPartialMock(ExAppFetcher::class, ['get']);
		$installed = static fn (string $version): array => ['id' => self::TEST_APP_ID, 'releases' => [['version' => $version]]];
		$notInstalled = ['id' => 'phpunit_not_installed', 'releases' => [['version' => '9.0.0']]];
		$fetcher->method('get')->willReturnOnConsecutiveCalls([$notInstalled, $installed('1.0.1')], [$notInstalled, $installed('1.0.0')]);

		self::assertSame([$installed('1.0.1')], $fetcher->getExAppsWithUpdates());
		self::assertSame([], $fetcher->getExAppsWithUpdates());
	}

	/**
	 * The status is what a real update of the ExApp to 1.0.0 (or from it to 1.0.1) left
	 */
	#[DataProvider('updateStatuses')]
	public function testGetExAppsWithUpdatesLooksAtTheLastUpdate(array $status, bool $sameVersion, bool $newerVersion): void {
		$exAppService = Server::get(ExAppService::class);
		$exApp = $exAppService->getExApp(self::TEST_APP_ID);
		$exApp->setStatus($status + ['type' => 'update', 'error' => '']);
		$exAppService->updateExApp($exApp, ['status']);
		$fetcher = $this->createPartialMock(ExAppFetcher::class, ['get']);
		$release = static fn (string $version): array => [['id' => self::TEST_APP_ID, 'releases' => [['version' => $version]]]];
		$fetcher->method('get')->willReturnOnConsecutiveCalls($release('1.0.0'), $release('1.0.1'));

		self::assertSame([$sameVersion, $newerVersion], [$fetcher->getExAppsWithUpdates() !== [], $fetcher->getExAppsWithUpdates() !== []]);
	}

	/**
	 * @return array<string, array{array<string, string|int>, bool, bool}>
	 */
	public static function updateStatuses(): array {
		return [
			'deploying' => [['action' => 'deploy', 'deploy_start_time' => 1], false, false],
			'interrupted before AppAPI stored the start time' => [['action' => 'deploy'], false, true],
			'initializing' => [['action' => 'init', 'deploy_start_time' => 1], false, true],
			'failed' => [['action' => 'deploy', 'deploy_start_time' => 1, 'error' => 'container startup failed'], true, true],
			'failed, then enabled by hand' => [['action' => '', 'deploy_start_time' => 1], true, true],
		];
	}
}
