<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\BackgroundJob;

use OCA\AppAPI\AppInfo\Application;
use OCA\AppAPI\Db\ExAppMapper;
use OCA\AppAPI\Service\AppAPIService;
use OCA\AppAPI\Service\ExAppService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\DB\Exception;
use OCP\IAppConfig;

class ExAppInitStatusCheckJob extends TimedJob {
	private const everyMinuteInterval = 60;

	public function __construct(
		ITimeFactory $time,
		private readonly ExAppMapper $mapper,
		private readonly AppAPIService $service,
		private readonly ExAppService $exAppService,
		private readonly IAppConfig $appConfig,
	) {
		parent::__construct($time);

		$this->setInterval(self::everyMinuteInterval);
	}

	protected function run($argument): void {
		// Set a timeout error on ExApps whose deployment runs longer than deploy_timeout minutes
		// or whose initialization runs longer than init_timeout minutes
		try {
			$exApps = $this->mapper->findAll();
			$now = $this->time->getTime();
			$deployTimeoutMinutes = $this->getTimeoutMinutes('deploy_timeout', 90);
			$initTimeoutMinutesSetting = $this->getTimeoutMinutes('init_timeout', 40);
			foreach ($exApps as $exApp) {
				$status = $exApp->getStatus();
				$deploying = in_array($status['action'] ?? '', ['deploy', 'healthcheck'], true);
				if ($deploying && isset($status['deploy_start_time'])
					&& empty($status['error']) && $now >= $status['deploy_start_time'] + $deployTimeoutMinutes * 60) {
					// a failing deployment sets its own error, so this one was interrupted
					$this->exAppService->setAppDeployProgress(
						$exApp, 0, sprintf('ExApp %s deployment timed out (%dm)', $exApp->getAppid(), $deployTimeoutMinutes)
					);
					continue;
				}
				// During the download of an update the init values are those of the installed version
				if (!$deploying && isset($status['init']) && $status['init'] !== 100) {
					if (!isset($status['init_start_time'])) {
						continue;
					}
					if ($exApp->getAppid() === Application::TEST_DEPLOY_APPID) {
						$initTimeoutSeconds = 30;  // Check for smaller timeout(half of minute) for test deploy app
					} else {
						$initTimeoutSeconds = (int)($initTimeoutMinutesSetting * 60);
					}
					if (($now >= ($status['init_start_time'] + $initTimeoutSeconds)) && (empty($status['error']))) {
						$this->service->setAppInitProgress(
							$exApp, 0, sprintf('ExApp %s initialization timed out (%sm)', $exApp->getAppid(), $initTimeoutSeconds)
						);
					}
				}
			}
		} catch (Exception) {
		}
	}

	private function getTimeoutMinutes(string $key, int $default): int {
		// getAllValues returns the value whatever type it was stored with, getValueString throws for a typed one
		$minutes = intval($this->appConfig->getAllValues(Application::APP_ID, $key)[$key] ?? $default);
		return $minutes > 0 ? $minutes : $default;
	}
}
