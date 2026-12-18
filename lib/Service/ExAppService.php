<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AppAPI\Service;

use InvalidArgumentException;
use OCA\AppAPI\AppInfo\Application;
use OCA\AppAPI\AuditLog\AuditLogger;
use OCA\AppAPI\AuditLog\Operation;
use OCA\AppAPI\Db\ExApp;
use OCA\AppAPI\Db\ExAppMapper;
use OCA\AppAPI\Fetcher\ExAppArchiveFetcher;
use OCA\AppAPI\Fetcher\ExAppFetcher;
use OCA\AppAPI\Service\ProvidersAI\TaskProcessingService;
use OCA\AppAPI\Service\UI\FilesActionsMenuService;
use OCA\AppAPI\Service\UI\InitialStateService;
use OCA\AppAPI\Service\UI\ScriptsService;
use OCA\AppAPI\Service\UI\SettingsService;
use OCA\AppAPI\Service\UI\StylesService;
use OCA\AppAPI\Service\UI\TopMenuService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use SimpleXMLElement;

class ExAppService {
	private ?ICache $cache = null;
	private AppAPIService $appAPIService;

	public function __construct(
		private readonly LoggerInterface $logger,
		ICacheFactory $cacheFactory,
		private readonly IUserManager $userManager,
		private readonly ExAppFetcher $exAppFetcher,
		private readonly ExAppArchiveFetcher $exAppArchiveFetcher,
		private readonly ExAppMapper $exAppMapper,
		private readonly TopMenuService $topMenuService,
		private readonly InitialStateService $initialStateService,
		private readonly ScriptsService $scriptsService,
		private readonly StylesService $stylesService,
		private readonly FilesActionsMenuService $filesActionsMenuService,
		private readonly TaskProcessingService $taskProcessingService,
		private readonly TalkBotsService $talkBotsService,
		private readonly SettingsService $settingsService,
		private readonly ExAppOccService $occService,
		private readonly ExAppDeployOptionsService $deployOptionsService,
		private readonly ExAppSetupCheckService $setupCheckService,
		private readonly IConfig $config,
		private readonly IAppConfig $appConfig,
		private readonly AuditLogger $auditLogger,
	) {
		if ($cacheFactory->isAvailable()) {
			$distributedCacheClass = ltrim($config->getSystemValueString('memcache.distributed', ''), '\\');
			$localCacheClass = ltrim($config->getSystemValueString('memcache.local', ''), '\\');
			if (
				($distributedCacheClass === '' && $localCacheClass !== \OC\Memcache\APCu::class)
				|| ($distributedCacheClass !== '' && $distributedCacheClass !== \OC\Memcache\APCu::class)
			) {
				$this->cache = $cacheFactory->createDistributed(Application::APP_ID . '/service');
			}
		}
		$this->taskProcessingService->setExAppService($this);
	}

	public function getExApp(string $appId, bool $fromPrimary = false): ?ExApp {
		if (!mb_check_encoding($appId, 'UTF-8')) { // PostgreSQL fails on it
			return null;
		}
		try {
			// not from the cached list, which can be outdated
			$exApp = $fromPrimary ? $this->exAppMapper->findByAppIdOnPrimary($appId) : $this->exAppMapper->findByAppId($appId);
			if ($exApp->getAppid() === $appId) { // MySQL ignores trailing spaces
				return $exApp;
			}
		} catch (DoesNotExistException) {
		} catch (Exception|MultipleObjectsReturnedException $e) {
			$this->logger->error(sprintf('Error while getting ExApp %s: %s', $appId, $e->getMessage()), ['exception' => $e]);
			if ($fromPrimary) {
				// a replica can still answer when the primary database is down
				return $this->getExApp($appId);
			}
		}
		$this->logger->debug(sprintf('ExApp "%s" not found.', $appId));
		return null;
	}

	public function registerExApp(array $appInfo): ?ExApp {
		$exApp = new ExApp([
			'appid' => $appInfo['id'],
			'version' => $appInfo['version'],
			'name' => $appInfo['name'],
			'daemon_config_name' => $appInfo['daemon_config_name'],
			'port' => $appInfo['port'],
			'secret' => $appInfo['secret'],
			'status' => json_encode(['deploy' => 0, 'init' => 0, 'action' => '', 'type' => 'install', 'error' => '']),
			'created_time' => time(),
		]);
		try {
			$this->exAppMapper->insert($exApp);
			$exApp = $this->exAppMapper->findByAppId($appInfo['id']);
			$this->cache?->remove('/ex_apps');
			if (isset($appInfo['external-app']['routes'])) {
				$exApp->setRoutes($this->registerExAppRoutes($exApp, $appInfo['external-app']['routes'])->getRoutes() ?? []);
			}
			$this->auditLogger->log(Operation::ExAppRegistered, 'ExApp %s (version %s) was registered on deploy daemon %s', [
				'appId' => $exApp->getAppid(),
				'version' => $exApp->getVersion(),
				'daemonName' => $exApp->getDaemonConfigName(),
				'port' => $exApp->getPort(),
			]);
			return $exApp;
		} catch (Exception|MultipleObjectsReturnedException|DoesNotExistException $e) {
			$this->logger->error(sprintf('Error while registering ExApp %s: %s', $appInfo['id'], $e->getMessage()));
			return null;
		}
	}

	public function unregisterExApp(string $appId): bool {
		$exApp = $this->getExApp($appId);
		if ($exApp === null) {
			return false;
		}
		$this->talkBotsService->unregisterExAppTalkBots($exApp); // TODO: Think about internal Events for clean and flexible unregister ExApp callbacks
		$this->filesActionsMenuService->unregisterExAppFileActions($appId);
		$this->topMenuService->unregisterExAppMenuEntries($appId);
		$this->initialStateService->deleteExAppInitialStates($appId);
		$this->scriptsService->deleteExAppScripts($appId);
		$this->stylesService->deleteExAppStyles($appId);
		$this->taskProcessingService->unregisterExAppTaskProcessingProviders($appId);
		$this->settingsService->unregisterExAppForms($appId);
		$this->setupCheckService->optOut($appId);
		$this->exAppArchiveFetcher->removeExAppFolder($appId);
		$this->occService->unregisterExAppOccCommands($appId);
		$this->deployOptionsService->removeExAppDeployOptions($appId);
		$this->unregisterExAppWebhooks($appId);
		$r = $this->exAppMapper->deleteExApp($appId);
		if ($r !== 1) {
			$this->logger->error(sprintf('Error while unregistering %s ExApp from the database.', $appId));
		}
		$rmRoutes = $this->removeExAppRoutes($exApp);
		if ($rmRoutes === null) {
			$this->logger->error(sprintf('Error while unregistering %s ExApp routes from the database.', $appId));
		}
		$this->cache?->remove('/ex_apps');
		if ($r === 1) {
			$this->auditLogger->log(Operation::ExAppUnregistered, 'ExApp %s was unregistered', [
				'appId' => $appId,
			]);
		}
		return $r === 1 && $rmRoutes !== null;
	}

	public function getExAppFreePort(): int {
		try {
			$ports = $this->exAppMapper->getUsedPorts();
			for ($port = 23000; $port <= 23999; $port++) {
				if (!in_array($port, $ports)) {
					return $port;
				}
			}
		} catch (Exception) {
		}
		return 0;
	}

	public function enableExAppInternal(ExApp $exApp): bool {
		$exApp->setEnabled(1);
		$status = $exApp->getStatus();
		$status['error'] = '';
		if (($status['action'] ?? '') !== 'init') {
			$status['action'] = '';  // left by a failed deployment
		}
		$exApp->setStatus($status);
		return $this->updateExApp($exApp, ['enabled', 'status']);
	}

	public function disableExAppInternal(ExApp $exApp): bool {
		$exApp->setEnabled(0);
		return $this->updateExApp($exApp, ['enabled']);
	}

	/**
	 * Logs an installation started in the web interface, which registers the ExApp in an occ process without a user
	 *
	 * @param list<string> $environmentVariableNames
	 * @param list<string> $mounts in the form `HOST_PATH:CONTAINER_PATH:ro|rw`
	 */
	public function logExAppInstallRequested(string $appId, string $daemonName, array $environmentVariableNames = [], array $mounts = []): void {
		$this->auditLogger->log(Operation::ExAppInstallRequested, 'Installation of ExApp %s on deploy daemon %s was requested', [
			'appId' => $appId,
			'daemonName' => $daemonName,
			'environmentVariables' => implode(', ', $environmentVariableNames),
			'mounts' => implode(', ', $mounts),
		]);
	}

	/**
	 * Logs an update started in the web interface, which updates the ExApp in an occ process without a user
	 */
	public function logExAppUpdateRequested(ExApp $exApp): void {
		$this->auditLogger->log(Operation::ExAppUpdateRequested, 'Update of ExApp %s was requested', [
			'appId' => $exApp->getAppid(),
			'oldVersion' => $exApp->getVersion(),
		]);
	}

	/**
	 * Logs a removal started in the web interface, which unregisters the ExApp in an occ process without a user
	 */
	public function logExAppUninstallRequested(ExApp $exApp): void {
		$this->auditLogger->log(Operation::ExAppUninstallRequested, 'Removal of ExApp %s from deploy daemon %s was requested', [
			'appId' => $exApp->getAppid(),
			'daemonName' => $exApp->getDaemonConfigName(),
		]);
	}

	/**
	 * Logs the deletion of the data volume of an ExApp on its deploy daemon
	 */
	public function logExAppDataDeleted(ExApp $exApp): void {
		$this->auditLogger->log(Operation::ExAppDataDeleted, 'Data of ExApp %s was deleted from deploy daemon %s', [
			'appId' => $exApp->getAppid(),
			'daemonName' => $exApp->getDaemonConfigName(),
		]);
	}

	public function getExAppsByDaemonName(string $daemonName): array {
		try {
			return array_filter($this->exAppMapper->findAll(), function (ExApp $exApp) use ($daemonName) {
				return $exApp->getDaemonConfigName() === $daemonName;
			});
		} catch (Exception $e) {
			$this->logger->error(sprintf('Error while getting ExApps list. Error: %s', $e->getMessage()), ['exception' => $e]);
			return [];
		}
	}

	/**
	 * Get info of the enabled or of all ExApps, which can be up to a minute old
	 */
	public function getExAppsList(string $list = 'enabled'): array {
		$exApps = $this->getExApps();
		if ($list === 'enabled') {
			$exApps = array_values(array_filter($exApps, function (ExApp $exApp) {
				return $exApp->getEnabled() === 1;
			}));
		}
		return array_map(function (ExApp $exApp) {
			return $this->formatExAppInfo($exApp);
		}, $exApps);
	}

	public function formatExAppInfo(ExApp $exApp): array {
		return [
			'id' => $exApp->getAppid(),
			'name' => $exApp->getName(),
			'version' => $exApp->getVersion(),
			'enabled' => filter_var($exApp->getEnabled(), FILTER_VALIDATE_BOOLEAN),
			'status' => $exApp->getStatus(),
		];
	}

	public function getNCUsersList(): ?array {
		return array_map(function (IUser $user) {
			return $user->getUID();
		}, $this->userManager->searchDisplayName(''));
	}

	public function updateExAppInfo(ExApp $exApp, array $appInfo): bool {
		$oldVersion = $exApp->getVersion();
		$exApp->setVersion($appInfo['version']);
		$exApp->setName($appInfo['name']);
		if (!$this->updateExApp($exApp, ['version', 'name'])) {
			return false;
		}
		$this->auditLogger->log(Operation::ExAppUpdated, 'ExApp %s was updated', [
			'appId' => $exApp->getAppid(),
			'oldVersion' => $oldVersion,
			'newVersion' => $exApp->getVersion(),
		]);
		return true;
	}

	public function updateExApp(ExApp $exApp, array $fields = ['version', 'name', 'port', 'status', 'enabled']): bool {
		try {
			$this->exAppMapper->updateExApp($exApp, $fields);
			$this->cache?->remove('/ex_apps');
			if (in_array('enabled', $fields) || in_array('version', $fields)) {
				$this->resetCaches();
			}
			return true;
		} catch (Exception $e) {
			$this->logger->error(sprintf('Failed to update "%s" ExApp info.', $exApp->getAppid()), ['exception' => $e]);
			$this->cache?->remove('/ex_apps');
			$this->resetCaches();
		}
		return false;
	}

	public function getLatestExAppInfoFromAppstore(string $appId, string &$extractedDir): ?SimpleXMLElement {
		$exApps = $this->exAppFetcher->get();
		$exAppAppstoreData = array_filter($exApps, function (array $exAppItem) use ($appId) {
			return $exAppItem['id'] === $appId && count($exAppItem['releases']) > 0;
		});
		if (empty($exAppAppstoreData)) {
			return null;
		}
		$exAppAppstoreData = end($exAppAppstoreData);
		$exAppReleaseInfo = end($exAppAppstoreData['releases']);
		if ($exAppReleaseInfo !== false) {
			return $this->exAppArchiveFetcher->downloadInfoXml($exAppAppstoreData, $extractedDir);
		}
		return null;
	}

	private function resetCaches(): void {
		$this->topMenuService->resetCacheEnabled();
		$this->filesActionsMenuService->resetCacheEnabled();
		$this->settingsService->resetCacheEnabled();
		$this->occService->resetCacheEnabled();
		$this->taskProcessingService->resetCacheEnabled();
	}

	public function getAppInfo(string $appId, ?string $infoXml, ?string $jsonInfo, ?array $deployOptions = null): array {
		$extractedDir = '';
		if ($jsonInfo !== null) {
			$appInfo = json_decode($jsonInfo, true);
			if (!$appInfo) {
				return ['error' => 'Invalid app info provided in JSON format'];
			}
			# fill 'id' if it is missing(this field was called `appid` in previous versions in json)
			$appInfo['id'] = $appInfo['id'] ?? $appId;
			# during manual install JSON can have all values at root level
			foreach (['docker-install', 'translations_folder', 'routes', 'k8s-service-roles', 'environment-variables'] as $key) {
				if (isset($appInfo[$key])) {
					$appInfo['external-app'][$key] = $appInfo[$key];
					unset($appInfo[$key]);
				}
			}
		} else {
			if ($infoXml !== null) {
				$infoXmlContents = file_get_contents($infoXml);
				if ($infoXmlContents === false) {
					return ['error' => sprintf('Failed to read info.xml from %s', $infoXml)];
				}
				$xmlAppInfo = simplexml_load_string($infoXmlContents);
				if ($xmlAppInfo === false) {
					return ['error' => sprintf('Failed to load info.xml from %s', $infoXml)];
				}
			} else {
				$xmlAppInfo = $this->getLatestExAppInfoFromAppstore($appId, $extractedDir);
				if (empty($xmlAppInfo)) {
					return ['error' => sprintf('Failed to get app info for `%s` from the Appstore', $appId)];
				}
			}
			$appInfo = json_decode(json_encode((array)$xmlAppInfo), true);
			if (is_array($appInfo['name'] ?? null)) {
				$defaultNames = $xmlAppInfo->xpath('name[not(@lang) or @lang="en"]');
				$appInfo['name'] = (string)($defaultNames[0] ?? $xmlAppInfo->name);
			}
			if (isset($appInfo['external-app']['routes']['route'])) {
				if (isset($appInfo['external-app']['routes']['route'][0])) {
					$appInfo['external-app']['routes'] = $appInfo['external-app']['routes']['route'];
				} else {
					$appInfo['external-app']['routes'] = [$appInfo['external-app']['routes']['route']];
				}
			}
			if (isset($appInfo['external-app']['k8s-service-roles']['role'])) {
				$roles = $appInfo['external-app']['k8s-service-roles']['role'];
				if (!isset($roles[0])) {
					$roles = [$roles];
				}
				$appInfo['external-app']['k8s-service-roles'] = array_map(function ($role) {
					return [
						'name' => (string)($role['name'] ?? ''),
						'display-name' => (string)($role['display-name'] ?? $role['name'] ?? ''),
						'env' => (string)($role['env'] ?? ''),
						'expose' => filter_var($role['expose'] ?? 'false', FILTER_VALIDATE_BOOLEAN),
					];
				}, $roles);
			}
			if (isset($deployOptions['mounts'])) {
				$appInfo['external-app']['mounts'] = $deployOptions['mounts'];
			}
			if ($extractedDir) {
				if (file_exists($extractedDir . '/l10n')) {
					$appInfo['translations_folder'] = $extractedDir . '/l10n';
				} else {
					$this->logger->info(sprintf('Application %s does not support translations', $appId));
				}
			}
		}
		// Advanced deploy options; runs for both the XML and the JSON path so the
		// environment-variables contract of the returned appInfo is input-format independent
		if (isset($appInfo['external-app']['environment-variables']['variable'])) {
			$variables = $appInfo['external-app']['environment-variables']['variable'];
			if (!is_array($variables)) {
				return ['error' => sprintf("ExApp '%s' has invalid environment variable definition. 'variable' must be an object or a list of objects, got %s", $appId, get_debug_type($variables))];
			}
			try {
				$appInfo['external-app']['environment-variables'] = ExAppEnvVarsHelper::normalizeAndValidate(
					$variables, $deployOptions['environment_variables'] ?? []
				);
			} catch (InvalidArgumentException $e) {
				return ['error' => sprintf("ExApp '%s' has invalid environment variable definition. %s", $appId, $e->getMessage())];
			}
		}
		if (isset($appInfo['external-app']['routes'])) {
			if (!is_array($appInfo['external-app']['routes'])) {
				return ['error' => sprintf("ExApp '%s' has invalid route definition. 'routes' must be a list of route objects, got %s", $appId, get_debug_type($appInfo['external-app']['routes']))];
			}
			try {
				$appInfo['external-app']['routes'] = ExAppRouteHelper::normalizeAndValidate($appInfo['external-app']['routes']);
			} catch (InvalidArgumentException $e) {
				return ['error' => sprintf("ExApp '%s' has invalid route definition. %s", $appId, $e->getMessage())];
			}
		}
		return $appInfo;
	}

	public function setAppDeployProgress(ExApp $exApp, int $progress, string $error = ''): void {
		if ($progress < 0 || $progress > 100) {
			throw new InvalidArgumentException('Invalid ExApp deploy status progress value');
		}
		$status = $exApp->getStatus();
		if ($progress !== 0 && isset($status['deploy']) && $status['deploy'] === 100) {
			return;
		}
		if ($error !== '') {
			$this->logger->error(sprintf('ExApp %s deploying failed. Error: %s', $exApp->getAppid(), $error));
			$status['error'] = $error;
		} else {
			if ($progress === 0) {
				$status['action'] = 'deploy';
				$status['deploy_start_time'] = time();
				$status['error'] = '';
			}
			$status['deploy'] = $progress;
		}
		if ($progress === 100) {
			$status['action'] = 'healthcheck';
		}
		$exApp->setStatus($status);
		$this->updateExApp($exApp, ['status']);
	}

	public function waitInitStepFinish(string $appId): string {
		// getAllValues also finds the value that the settings page stores as lazy
		$timeoutMinutes = (int)($this->appConfig->getAllValues(Application::APP_ID, 'init_timeout')['init_timeout'] ?? 40);
		$timeoutMinutes = $timeoutMinutes > 0 ? $timeoutMinutes : 40;
		while (true) {
			$exApp = $this->getExApp($appId);
			if ($exApp === null) {
				return sprintf('ExApp %s not found.', $appId);
			}
			$status = $exApp->getStatus();
			if (isset($status['error']) && $status['error'] !== '') {
				return sprintf('ExApp %s initialization step failed. Error: %s', $appId, $status['error']);
			}
			if ($status['init'] === 100) {
				return '';
			}
			if (!$exApp->getEnabled()) {
				return sprintf('ExApp %s was disabled during its initialization.', $appId);
			}
			// ExAppInitStatusCheckJob does the same, but background jobs can be off
			if (isset($status['init_start_time']) && time() >= $status['init_start_time'] + $timeoutMinutes * 60) {
				$error = sprintf('ExApp %s initialization timed out (%dm)', $appId, $timeoutMinutes);
				$this->setStatusError($exApp, $error);
				return $error;
			}
			usleep(100000); // 0.1s
		}
	}

	public function setStatusError(ExApp $exApp, string $error): void {
		$status = $exApp->getStatus();
		$status['error'] = $error;
		$exApp->setStatus($status);
		$this->updateExApp($exApp, ['status']);
	}

	/**
	 * Get list of registered ExApps, which can be up to a minute old. Use `getExApp()` for a single ExApp.
	 *
	 * @return ExApp[]
	 */
	public function getExApps(): array {
		try {
			$cacheKey = '/ex_apps';
			$records = $this->cache?->get($cacheKey);
			if ($records !== null) {
				return array_map(function ($record) {
					return $record instanceof ExApp ? $record : new ExApp($record);
				}, $records);
			}
			$records = $this->exAppMapper->findAll();
			$this->cache?->set($cacheKey, $records, Application::CACHE_TTL);
			return $records;
		} catch (Exception) {
			return [];
		}
	}

	/**
	 * Get all ExApps by their id, read from the database with one query
	 *
	 * @return array<string, ExApp>
	 */
	public function getExAppsById(): array {
		try {
			$exApps = $this->exAppMapper->findAll();
			return array_combine(array_map(static fn (ExApp $exApp): string => $exApp->getAppid(), $exApps), $exApps);
		} catch (Exception $e) {
			$this->logger->error(sprintf('Error while getting ExApps: %s', $e->getMessage()), ['exception' => $e]);
			return [];
		}
	}

	/**
	 * Drop the cached list of ExApps, which also holds the settings of their deploy daemons
	 */
	public function resetExAppsCache(): void {
		$this->cache?->remove('/ex_apps');
	}

	public function registerExAppRoutes(ExApp $exApp, array $routes): ?ExApp {
		try {
			$this->exAppMapper->registerExAppRoutes($exApp, $routes);
			return $this->exAppMapper->findByAppId($exApp->getAppid());
		} catch (Exception|MultipleObjectsReturnedException|DoesNotExistException $e) {
			$this->logger->error(sprintf('Error while registering ExApp %s routes: %s. Routes: %s', $exApp->getAppid(), $e->getMessage(), json_encode($routes)));
			return null;
		}
	}

	public function removeExAppRoutes(ExApp $exApp): ?ExApp {
		try {
			$this->exAppMapper->removeExAppRoutes($exApp);
			$exApp->setRoutes([]);
			return $exApp;
		} catch (Exception) {
			return null;
		}
	}

	/**
	 * @psalm-suppress UndefinedClass
	 */
	private function unregisterExAppWebhooks(string $appId): void {
		try {
			$webhookListenerMapper = \OCP\Server::get(\OCA\WebhookListeners\Db\WebhookListenerMapper::class);
			$webhookListenerMapper->deleteByAppId($appId);
		} catch (ContainerExceptionInterface|NotFoundExceptionInterface $e) {
		} catch (Exception $e) {
			$this->logger->debug(sprintf('Error while unregistering ExApp %s webhooks: %s', $appId, $e->getMessage()));
		}
	}

	public function setAppAPIService(AppAPIService $appAPIService): void {
		$this->appAPIService = $appAPIService;
		$this->taskProcessingService->setAppAPIService($this->appAPIService);
	}
}
