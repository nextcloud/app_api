<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Command\ExApp;

use OCA\AppAPI\Db\ExApp;
use OCA\AppAPI\DeployActions\DockerActions;
use OCA\AppAPI\DeployActions\KubernetesActions;
use OCA\AppAPI\DeployActions\ManualActions;
use OCA\AppAPI\Fetcher\ExAppArchiveFetcher;
use OCA\AppAPI\Fetcher\ExAppFetcher;
use OCA\AppAPI\Service\AppAPIService;
use OCA\AppAPI\Service\DaemonConfigService;
use OCA\AppAPI\Service\ExAppDeployOptionsService;
use OCA\AppAPI\Service\ExAppService;
use OCA\AppAPI\Service\HarpService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Update extends Command {

	public function __construct(
		private readonly AppAPIService $service,
		private readonly ExAppService $exAppService,
		private readonly DaemonConfigService $daemonConfigService,
		private readonly DockerActions $dockerActions,
		private readonly KubernetesActions $kubernetesActions,
		private readonly ManualActions $manualActions,
		private readonly LoggerInterface $logger,
		private readonly ExAppArchiveFetcher $exAppArchiveFetcher,
		private readonly ExAppFetcher $exAppFetcher,
		private readonly ExAppDeployOptionsService $exAppDeployOptionsService,
		private readonly HarpService $harpService,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('app_api:app:update');
		$this->setDescription('Update ExApp');

		$this->addArgument('appid', InputArgument::OPTIONAL, 'Update the specified app');

		$this->addOption('info-xml', null, InputOption::VALUE_REQUIRED, 'Path to ExApp info.xml file (url or local absolute path)');
		$this->addOption('json-info', null, InputOption::VALUE_REQUIRED, 'ExApp info.xml in JSON format');
		$this->addOption('force-scopes', null, InputOption::VALUE_NONE, 'Force new ExApp scopes approval[deprecated]');
		$this->addOption('wait-finish', null, InputOption::VALUE_NONE, 'Wait until finish');
		$this->addOption('silent', null, InputOption::VALUE_NONE, 'Do not print to console');
		$this->addOption('all', null, InputOption::VALUE_NONE, 'Updates all enabled and updatable apps');
		$this->addOption('showonly', null, InputOption::VALUE_NONE, 'Additional flag for "--all" to only show all updatable apps');
		$this->addOption('include-disabled', null, InputOption::VALUE_NONE, 'Additional flag for "--all" to also update disabled apps');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$appId = $input->getArgument('appid');
		if (empty($appId) && !$input->getOption('all')) {
			$output->writeln('<error>Please specify an app to update or "--all" to update all updatable apps</error>');
			return 1;
		} elseif (!empty($appId) && $input->getOption('all')) {
			$output->writeln('<error>The "--all" flag is mutually exclusive with specifying app</error>');
			return 1;
		} elseif ($input->getOption('all')) {
			$initFailures = [];
			// A running ExApp is not replaced for the version it already has, even if its last update failed
			$appsWithUpdates = array_filter($this->exAppFetcher->getExAppsWithUpdates(), function (array $app) use (&$initFailures): bool {
				$exApp = $this->exAppService->getExApp($app['id']);
				if (!$exApp?->getEnabled() || $exApp->getVersion() !== $app['releases'][0]['version']) {
					return true;
				}
				$status = $exApp->getStatus();
				if (($status['action'] ?? '') === 'deploy') {
					return true;  // an interrupted update, its old container can already be stopped
				}
				if (($status['action'] ?? '') === 'init' && !empty($status['error'])) {
					$initFailures[$app['id']] = $status['error'];
				}
				return false;
			});
			if ($input->getOption('showonly')) {
				foreach ($appsWithUpdates as $appWithUpdate) {
					$output->writeln($appWithUpdate['id'] . ' new version available: ' . $appWithUpdate['releases'][0]['version']);
				}
				return 0;
			}
			if (!$input->getOption('silent')) {
				foreach ($initFailures as $appId => $error) {
					$output->writeln(sprintf('ExApp %s initialization failed, repeat the update with "occ app_api:app:update %s". Error: %s', $appId, $appId, $error));
				}
			}
			$return = 0;
			foreach ($appsWithUpdates as $appWithUpdate) {
				$result = $this->updateExApp($input, $output, $appWithUpdate['id']);
				if ($result > 0) {
					$return = $result;
				}
			}
			return $return;
		}
		return $this->updateExApp($input, $output, $appId);
	}

	private function updateExApp(InputInterface $input, OutputInterface $output, string $appId): int {
		$outputConsole = !$input->getOption('silent');
		$deployOptions = $this->exAppDeployOptionsService->formatDeployOptions(
			$this->exAppDeployOptionsService->getDeployOptions($appId)
		);
		$appInfo = $this->exAppService->getAppInfo(
			$appId, $input->getOption('info-xml'), $input->getOption('json-info'),
			$deployOptions
		);
		if (isset($appInfo['error'])) {
			$this->logger->error($appInfo['error']);
			if ($outputConsole) {
				$output->writeln($appInfo['error']);
			}
			return 1;
		}
		$appId = $appInfo['id'];  # value from $appInfo should have higher priority

		$exApp = $this->exAppService->getExApp($appId, fromPrimary: true);
		if ($exApp === null) {
			$this->logger->error(sprintf('ExApp %s not found.', $appId));
			if ($outputConsole) {
				$output->writeln(sprintf('ExApp %s not found.', $appId));
			}
			return 1;
		}

		$includeDisabledApps = $input->getOption('include-disabled');
		$skipDisabled = $input->getOption('all') && !$includeDisabledApps;
		if ($skipDisabled && !$exApp->getEnabled()) {
			$this->reportSkipped($appId, $output, $outputConsole);
			return 0;
		}

		$daemonConfig = $this->daemonConfigService->getDaemonConfigByName($exApp->getDaemonConfigName());
		if ($daemonConfig === null) {
			$this->logger->error(sprintf('Daemon config %s not found.', $exApp->getDaemonConfigName()));
			if ($outputConsole) {
				$output->writeln(sprintf('Daemon config %s not found.', $exApp->getDaemonConfigName()));
			}
			return 2;
		}

		if (DockerActions::isDockerSocketProxy($daemonConfig)) {
			$this->logger->error(sprintf('ExApp %s on daemon config %s: %s', $appId, $daemonConfig->getName(), DockerActions::DOCKER_SOCKET_PROXY_EXAPP_ERROR));
			if ($outputConsole) {
				$output->writeln(sprintf('ExApp %s on daemon config %s: %s', $appId, $daemonConfig->getName(), DockerActions::DOCKER_SOCKET_PROXY_EXAPP_ERROR));
			}
			return 2;
		}

		$actionsDeployIds = [
			$this->dockerActions->getAcceptsDeployId(),
			$this->manualActions->getAcceptsDeployId(),
			$this->kubernetesActions->getAcceptsDeployId(),
		];
		if (!in_array($daemonConfig->getAcceptsDeployId(), $actionsDeployIds)) {
			$this->logger->error(sprintf('Daemon config %s actions for %s not found.', $daemonConfig->getName(), $daemonConfig->getAcceptsDeployId()));
			if ($outputConsole) {
				$output->writeln(sprintf('Daemon config %s actions for %s not found.', $daemonConfig->getName(), $daemonConfig->getAcceptsDeployId()));
			}
			return 2;
		}

		if ($this->isAlreadyUpdated($exApp, $appInfo['version'], $output, $outputConsole)) {
			return 0;
		}

		$oldStatus = $exApp->getStatus();
		$exApp->setStatus(['type' => 'update'] + $oldStatus);
		$this->exAppService->setAppDeployProgress($exApp, 0);
		if ($exApp->getEnabled()) {
			// HaRP sends the version it knows with each request, and the running ExApp can refuse another one
			$this->harpService->harpExAppUpdate($daemonConfig, $exApp, true);
		}

		$appInfo['port'] = $exApp->getPort();
		$appInfo['secret'] = $exApp->getSecret();
		$isDocker = $daemonConfig->getAcceptsDeployId() === $this->dockerActions->getAcceptsDeployId();
		$deployParams = [];
		$imageId = '';
		$pullError = '';
		if ($isDocker) {
			// Pull the new image before touching the running ExApp, so a failed pull can simply be retried.
			// Without progress (0 to 0): each write would put back the status from before the download.
			$deployParams = $this->dockerActions->buildDeployParams($daemonConfig, $appInfo);
			$this->dockerActions->initGuzzleClient($daemonConfig);
			$pullError = $this->dockerActions->pullImage(
				$this->dockerActions->buildDockerUrl($daemonConfig), $deployParams['image_params'], $exApp, 0, 0, $daemonConfig, $imageId
			);
		}

		$oldVersion = $exApp->getVersion();
		$exApp = $this->exAppService->getExApp($appId, fromPrimary: true);
		if ($exApp === null) {
			$this->logger->error(sprintf('ExApp %s was removed during the update.', $appId));
			if ($outputConsole) {
				$output->writeln(sprintf('ExApp %s was removed during the update.', $appId));
			}
			return 1;
		}
		// Another update was faster, also to a newer version, except on a manual-install daemon, where the new version already runs and reports itself
		if ($exApp->getVersion() !== $oldVersion && $daemonConfig->getAcceptsDeployId() !== $this->manualActions->getAcceptsDeployId()
			&& version_compare($exApp->getVersion(), $appInfo['version'], '>=')
			&& $this->isAlreadyUpdated($exApp, $exApp->getVersion(), $output, $outputConsole)) {
			return 0;
		}
		$disabledMeanwhile = $skipDisabled && !$exApp->getEnabled();
		// Not when an initialization finished meanwhile (type ''), or another update stored its version and failed
		if (($pullError !== '' || $disabledMeanwhile) && $exApp->getStatus()['type'] === 'update' && $exApp->getVersion() === $oldVersion) {
			$exApp->setStatus($oldStatus);
		}
		if ($pullError !== '') {
			$this->logger->error(sprintf('ExApp %s deployment update failed. Error: %s', $appId, $pullError));
			if ($outputConsole) {
				$output->writeln(sprintf('ExApp %s deployment update failed. Error: %s', $appId, $pullError));
			}
			$this->exAppService->setStatusError($exApp, $pullError);
			return 1;
		}
		if ($disabledMeanwhile) {
			$this->exAppService->updateExApp($exApp, ['status']);
			$this->reportSkipped($appId, $output, $outputConsole);
			return 0;
		}

		// First of all changes, so that an update that runs at the same time stops
		if (!$this->exAppService->updateExAppInfo($exApp, $appInfo)) {
			$this->logger->error(sprintf('Failed to update ExApp %s info', $appId));
			if ($outputConsole) {
				$output->writeln(sprintf('Failed to update ExApp %s info', $appId));
			}
			$this->exAppService->setStatusError($exApp, 'Failed to update info');
			return 1;
		}
		// An initialization that finished during the download, or another failed update, has reset the status.
		// With init 100 the old container cannot reset it again when its initialization finishes later.
		$exApp->setStatus(['type' => 'update', 'init' => 100] + $exApp->getStatus());
		$this->exAppService->setAppDeployProgress($exApp, 0);

		$wasEnabled = $exApp->getEnabled();
		if ($wasEnabled) {
			if ($this->service->disableExApp($exApp)) {
				$this->logger->info(sprintf('ExApp %s successfully disabled.', $appId));
				if ($outputConsole) {
					$output->writeln(sprintf('ExApp %s successfully disabled.', $appId));
				}
			}
		} else {
			$this->logger->info(sprintf('ExApp %s was already disabled.', $appId));
			if ($outputConsole) {
				$output->writeln(sprintf('ExApp %s was already disabled.', $appId));
			}
		}

		$this->exAppService->removeExAppRoutes($exApp);
		if (isset($appInfo['external-app']['routes'])) {
			$this->exAppService->registerExAppRoutes($exApp, $appInfo['external-app']['routes']);
		}

		if (!empty($appInfo['external-app']['translations_folder'])) {
			$result = $this->exAppArchiveFetcher->installTranslations($appId, $appInfo['external-app']['translations_folder']);
			if ($result) {
				$this->logger->error(sprintf('Failed to install translations for %s. Reason: %s', $appId, $result));
				if ($outputConsole) {
					$output->writeln(sprintf('Failed to install translations for %s. Reason: %s', $appId, $result));
				}
			}
		}

		$auth = [];
		$harpK8sUrl = null;
		$k8sRoles = [];
		if ($isDocker) {
			$deployResult = $this->dockerActions->deployExApp($exApp, $daemonConfig, $deployParams, $imageId);
			if ($deployResult) {
				$this->logger->error(sprintf('ExApp %s deployment update failed. Error: %s', $appId, $deployResult));
				if ($outputConsole) {
					$output->writeln(sprintf('ExApp %s deployment update failed. Error: %s', $appId, $deployResult));
				}
				$this->exAppService->setStatusError($exApp, $deployResult);
				return 1;
			}

			if (!$this->dockerActions->healthcheckContainer($this->dockerActions->buildExAppContainerName($appId), $daemonConfig, true)) {
				$this->logger->error(sprintf('ExApp %s update failed. Error: %s', $appId, 'Container healthcheck failed.'));
				if ($outputConsole) {
					$output->writeln(sprintf('ExApp %s update failed. Error: %s', $appId, 'Container healthcheck failed.'));
				}
				$this->exAppService->setStatusError($exApp, 'Container healthcheck failed');
				return 1;
			}

			$exAppUrl = $this->dockerActions->resolveExAppUrl(
				$appId,
				$daemonConfig->getProtocol(),
				$daemonConfig->getHost(),
				$daemonConfig->getDeployConfig(),
				(int)explode('=', $deployParams['container_params']['env'][6])[1],
				$auth,
			);
		} elseif ($daemonConfig->getAcceptsDeployId() === $this->kubernetesActions->getAcceptsDeployId()) {
			$deployParams = $this->kubernetesActions->buildDeployParams($daemonConfig, $appInfo);
			$this->kubernetesActions->initGuzzleClient($daemonConfig);
			$harpK8sUrl = $this->kubernetesActions->buildHarpK8sUrl($daemonConfig);
			$k8sRoles = $deployParams['k8s_service_roles'] ?? [];
			$deployResult = $this->kubernetesActions->deployExApp($exApp, $daemonConfig, $deployParams);
			if ($deployResult) {
				$this->logger->error(sprintf('ExApp %s K8s deployment update failed. Error: %s', $appId, $deployResult));
				if ($outputConsole) {
					$output->writeln(sprintf('ExApp %s K8s deployment update failed. Error: %s', $appId, $deployResult));
				}
				$this->exAppService->setStatusError($exApp, 'K8s deployment update failed');
				$this->kubernetesActions->cleanupResources($harpK8sUrl, $appId, $k8sRoles);
				return 1;
			}

			$k8sConfig = $daemonConfig->getDeployConfig()['kubernetes'] ?? [];
			if (!empty($k8sRoles)) {
				$exposeResult = $this->kubernetesActions->exposeExAppRoles(
					$harpK8sUrl, $appId, (int)$appInfo['port'], $k8sConfig, $k8sRoles
				);
			} else {
				$exposeResult = $this->kubernetesActions->exposeExApp(
					$harpK8sUrl, $appId, (int)$appInfo['port'], $k8sConfig
				);
			}
			if (isset($exposeResult['error'])) {
				$this->logger->error(sprintf('ExApp %s K8s expose failed. Error: %s', $appId, $exposeResult['error']));
				if ($outputConsole) {
					$output->writeln(sprintf('ExApp %s K8s expose failed. Error: %s', $appId, $exposeResult['error']));
				}
				$this->exAppService->setStatusError($exApp, $exposeResult['error']);
				$this->kubernetesActions->cleanupResources($harpK8sUrl, $appId, $k8sRoles);
				return 1;
			}

			$exAppUrl = $this->kubernetesActions->resolveExAppUrl(
				$appId,
				$daemonConfig->getProtocol(),
				$daemonConfig->getHost(),
				$daemonConfig->getDeployConfig(),
				(int)$appInfo['port'],
				$auth,
			);
		} else {
			$this->manualActions->deployExApp($exApp, $daemonConfig);
			$exAppUrl = $this->manualActions->resolveExAppUrl(
				$appId,
				$daemonConfig->getProtocol(),
				$daemonConfig->getHost(),
				$daemonConfig->getDeployConfig(),
				(int)$appInfo['port'],
				$auth,
			);
		}

		if ($harpK8sUrl === null) {
			// HaRP can still have the address and the version of the old container
			$this->harpService->harpExAppUpdate($daemonConfig, $exApp, false);
		}

		if (!$this->service->heartbeatExApp($exAppUrl, $auth, $appId)) {
			$this->logger->error(sprintf('ExApp %s heartbeat check failed. Make sure that Nextcloud instance and ExApp can reach it other.', $appId));
			if ($outputConsole) {
				$output->writeln(sprintf('ExApp %s heartbeat check failed. Make sure that Nextcloud instance and ExApp can reach it other.', $appId));
			}
			$this->exAppService->setStatusError($exApp, 'Heartbeat check failed');
			if ($harpK8sUrl !== null) {
				$this->kubernetesActions->cleanupResources($harpK8sUrl, $appId, $k8sRoles);
			}
			return 1;
		}

		$this->logger->info(sprintf('ExApp %s update successfully deployed.', $appId));
		if ($outputConsole) {
			$output->writeln(sprintf('ExApp %s update successfully deployed.', $appId));
		}

		$this->service->dispatchExAppInitInternal($exApp);
		$disableAgain = $includeDisabledApps && !$wasEnabled;
		$initError = '';
		if ($input->getOption('wait-finish') || $disableAgain) {  // disabling stops the container, also during the initialization
			$initError = $this->exAppService->waitInitStepFinish($appId);
		}
		if ($initError) {
			$output->writeln($initError);
		} else {
			$this->logger->info(sprintf('ExApp %s successfully updated.', $appId));
			if ($outputConsole) {
				$output->writeln(sprintf('ExApp %s successfully updated.', $appId));
			}
		}

		if ($disableAgain) {
			$exApp = $this->exAppService->getExApp($appId);
			if ($exApp?->getEnabled() && $this->service->disableExApp($exApp)) {
				$this->logger->info(sprintf('ExApp %s successfully disabled after update.', $appId));
				if ($outputConsole) {
					$output->writeln(sprintf('ExApp %s successfully disabled after update.', $appId));
				}
			}
		}

		return $initError ? 1 : 0;
	}

	private function reportSkipped(string $appId, OutputInterface $output, bool $outputConsole): void {
		$this->logger->info(sprintf('ExApp %s is disabled. Update skipped (use --include-disabled to update disabled apps).', $appId));
		if ($outputConsole) {
			$output->writeln(sprintf('ExApp %s is disabled. Update skipped (use --include-disabled to update disabled apps).', $appId));
		}
	}

	/**
	 * The version is stored before the deployment, so a failed update can be repeated for the same version
	 */
	private function isAlreadyUpdated(ExApp $exApp, string $version, OutputInterface $output, bool $outputConsole): bool {
		if ($exApp->getVersion() !== $version || $exApp->isUpdateFailed()) {
			return false;
		}
		$this->logger->warning(sprintf('ExApp %s is already updated (%s)', $exApp->getAppid(), $version));
		if ($outputConsole) {
			$output->writeln(sprintf('ExApp %s is already updated (%s)', $exApp->getAppid(), $version));
		}
		return true;
	}
}
