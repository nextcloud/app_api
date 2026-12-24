<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Tests\php\Fetcher;

use OCA\AppAPI\Fetcher\ExAppFetcher;
use OCA\AppAPI\Tests\php\Controller\RegistersFakeExAppTrait;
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
}
