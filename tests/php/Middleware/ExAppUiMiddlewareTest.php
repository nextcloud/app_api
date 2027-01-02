<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Tests\php\Middleware;

use OCA\AppAPI\Controller\TopMenuController;
use OCA\AppAPI\Middleware\ExAppUiMiddleware;
use OCP\INavigationManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

class ExAppUiMiddlewareTest extends TestCase {
	private IURLGenerator $urlGenerator;
	private ExAppUiMiddleware $middleware;
	private TopMenuController $controller;

	protected function setUp(): void {
		parent::setUp();
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->urlGenerator->method('getWebroot')->willReturn('/cloud');

		$this->middleware = new ExAppUiMiddleware(
			$this->createMock(IRequest::class),
			$this->createMock(INavigationManager::class),
			$this->urlGenerator,
		);

		$this->controller = $this->createMock(TopMenuController::class);
		$this->controller->postprocess = true;
	}

	public function testKeepsWebrootInStylesheetUrl(): void {
		$output = $this->middleware->beforeOutput(
			$this->controller,
			'viewExAppPage',
			'<link href="/cloud/apps/app_api/css/proxy/my_app/css/style.css?v=1">',
		);

		$this->assertSame('<link href="/cloud/index.php/apps/app_api/proxy/my_app/css/style.css?v=1">', $output);
	}

	public function testKeepsWebrootInScriptUrl(): void {
		$this->controller->jsProxyMap = [0 => 'my_app/js/main'];

		$output = $this->middleware->beforeOutput(
			$this->controller,
			'viewExAppPage',
			'<script src="/cloud/apps/app_api/js/proxy_js/0.js?v=1"></script>',
		);

		$this->assertSame('<script src="/cloud/index.php/apps/app_api/proxy/my_app/js/main.js?v=1"></script>', $output);
	}
}
