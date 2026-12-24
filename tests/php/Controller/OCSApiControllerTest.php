<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Tests\php\Controller;

use OCA\AppAPI\AuditLog\AuditLogger;
use OCA\AppAPI\Controller\OCSApiController;
use OCA\AppAPI\Db\ExApp;
use OCA\AppAPI\Service\AppAPIService;
use OCA\AppAPI\Service\ExAppService;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class OCSApiControllerTest extends TestCase {
	/**
	 * The new status depends on the stored one, which a database replica may not have yet.
	 */
	#[DataProvider('setAppInitProgressProvider')]
	public function testInitProgressIsAddedToTheStatusOfThePrimaryDatabase(string $method, array $arguments): void {
		$exApp = new ExApp(['appid' => 'test_app']);
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->with('ex-app-id')->willReturn('test_app');
		$exAppService = $this->createMock(ExAppService::class);
		$exAppService->expects(self::once())->method('getExApp')->with('test_app', true)->willReturn($exApp);
		$appAPIService = $this->createMock(AppAPIService::class);
		$appAPIService->expects(self::once())->method('setAppInitProgress')->with(self::identicalTo($exApp), 100);

		$controller = new OCSApiController($request, $this->createMock(LoggerInterface::class), $appAPIService,
			$this->createMock(IConfig::class), $exAppService, $this->createMock(IURLGenerator::class), $this->createMock(AuditLogger::class));

		self::assertSame(Http::STATUS_OK, $controller->$method(...$arguments)->getStatus());
	}

	public static function setAppInitProgressProvider(): array {
		return [
			'current endpoint' => ['setAppInitProgress', [100]],
			'deprecated endpoint' => ['setAppInitProgressDeprecated', ['test_app', 100]],
		];
	}
}
