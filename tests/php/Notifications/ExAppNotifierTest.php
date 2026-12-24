<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Tests\php\Notifications;

use OCA\AppAPI\Notifications\ExAppNotifier;
use OCA\AppAPI\Service\ExAppService;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;
use PHPUnit\Framework\TestCase;

class ExAppNotifierTest extends TestCase {
	private function prepare(string $app): INotification {
		$exAppService = $this->createMock(ExAppService::class);
		$exAppService->expects(self::once())->method('getExAppsList')->with('enabled')->willReturn([['id' => 'test_app']]);
		$exAppService->expects(self::never())->method('getExApp');
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn($app);
		$notification->method('getSubjectParameters')->willReturn([]);

		$factory = $this->createMock(IFactory::class);
		return (new ExAppNotifier($factory, $this->createMock(IURLGenerator::class), $exAppService, $factory))->prepare($notification, 'en');
	}

	public function testPreparesNotificationsOfEnabledExApps(): void {
		self::assertSame('test_app', $this->prepare('test_app')->getApp());
	}

	public function testLeavesNotificationsOfOtherAppsAlone(): void {
		$this->expectException(UnknownNotificationException::class);
		$this->prepare('files_sharing');
	}
}
