<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/*
 * Tests upgrading this app from an older release, the way the app store
 * update does it.
 *
 *   php upgrade-test.php <server root> seed
 *     Run with the old release installed: stores an admin configuration
 *     through the old release's own code.
 *
 *   php upgrade-test.php <server root> upgrade <new app dir>
 *     Boots Nextcloud with the old release loaded, swaps the app folder for
 *     <new app dir> and runs the upgrade in the same process. This is what
 *     `occ app:update` and the web updater do, so classes of the old release
 *     that were loaded during boot (like the Application class) stay in use
 *     while the migrations of the new release run.
 *
 *   php upgrade-test.php <server root> verify
 *     Run in a fresh process after the upgrade: checks the migrated state.
 */

use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\Server;

const APP_ID = 'integration_openai';

function fail(string $message): never {
	fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
	exit(1);
}

function check(bool $condition, string $message): void {
	if (!$condition) {
		fail($message);
	}
	echo 'ok: ' . $message . PHP_EOL;
}

[$script, $serverRoot, $command] = array_pad($argv, 3, null);
if ($serverRoot === null || $command === null) {
	fail('usage: php ' . $script . ' <server root> seed|upgrade <new app dir>|verify');
}
$serverRoot = rtrim($serverRoot, '/');

require_once $serverRoot . '/lib/base.php';

// The server only logs uncaught exceptions, so the test would pass without this
set_exception_handler(static function (Throwable $e): never {
	fail('unhandled exception: ' . $e);
});

/** Same as occ: loads every enabled app, which boots their Application classes */
Server::get(IAppManager::class)->loadApps();

$appManager = Server::get(IAppManager::class);
$appConfig = Server::get(IAppConfig::class);
// getAppVersion() reads the version of the code on disk
$installedVersion = $appConfig->getValueString(APP_ID, 'installed_version');
echo 'Installed version of ' . APP_ID . ': ' . $installedVersion . PHP_EOL;

switch ($command) {
	case 'seed':
		if (version_compare($installedVersion, '6.0.0', '<')) {
			// Single service configuration, with an image generation override
			// that becomes a service of its own
			Server::get(\OCA\OpenAi\Service\OpenAiSettingsService::class)->setAdminConfig([
				'url' => 'https://llm.example.com/v1',
				'service_name' => 'Main service',
				'api_key' => 'main-secret',
				'default_completion_model_id' => 'main-text-model',
				'max_tokens' => 1234,
				'image_url' => 'https://images.example.com/v1',
				'image_service_name' => 'Image service',
				'image_api_key' => 'image-secret',
			]);
		} else {
			$servicesService = Server::get(\OCA\OpenAi\Service\ServicesService::class);
			$servicesService->addService([
				'name' => 'Main service',
				'url' => 'https://llm.example.com/v1',
				'api_key' => 'main-secret',
				'max_tokens' => 1234,
			]);
			$servicesService->addService([
				'name' => 'Image service',
				'url' => 'https://images.example.com/v1',
				'api_key' => 'image-secret',
			]);
		}
		echo 'Seeded the configuration of ' . $installedVersion . PHP_EOL;
		break;

	case 'upgrade':
		$newAppDir = $argv[3] ?? fail('missing <new app dir>');
		check(
			class_exists(\OCA\OpenAi\AppInfo\Application::class, false),
			'the Application class of the old release is loaded before the upgrade',
		);

		// Swap the app folder like the app store download does
		$appPath = $appManager->getAppPath(APP_ID);
		$backupPath = sys_get_temp_dir() . '/' . APP_ID . '-old-' . getmypid();
		if (!rename($appPath, $backupPath) || !rename($newAppDir, $appPath)) {
			fail('could not swap ' . $appPath . ' for ' . $newAppDir);
		}

		check($appManager->upgradeApp(APP_ID), 'upgradeApp() succeeded');
		break;

	case 'verify':
		$expectedVersion = $appManager->getAppVersion(APP_ID, false);
		check($installedVersion === $expectedVersion, 'installed version is ' . $expectedVersion . ' (got ' . $installedVersion . ')');
		check($appManager->isEnabledForAnyone(APP_ID), 'app is still enabled');

		$services = Server::get(\OCA\OpenAi\Service\ServicesService::class)->getServices();
		check(count($services) === 2, 'two services are configured (got ' . count($services) . ')');

		$main = $services[0];
		check($main->getName() === 'Main service', 'main service name');
		check($main->getUrl() === 'https://llm.example.com/v1', 'main service URL');
		check($main->getApiKey() === 'main-secret', 'main service API key');
		check($main->getMaxTokens() === 1234, 'main service max tokens');

		$image = $services[1];
		check($image->getName() === 'Image service', 'image service name');
		check($image->getUrl() === 'https://images.example.com/v1', 'image service URL');
		check($image->getApiKey() === 'image-secret', 'image service API key');

		foreach (['url', 'api_key', 'image_url', 'image_api_key'] as $key) {
			check(!$appConfig->hasKey(APP_ID, $key, lazy: null), 'obsolete config key "' . $key . '" was removed');
		}
		break;

	default:
		fail('unknown command ' . $command);
}
