<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi;

use OCA\OpenAi\AppInfo\Application;
use OCA\OpenAi\Service\ServicesService;
use OCP\Config\Lexicon\Entry;
use OCP\Config\Lexicon\ILexicon;
use OCP\Config\Lexicon\Strictness;
use OCP\Config\ValueType;
use OCP\IAppConfig;

/**
 * Config lexicon for the OpenAI/LocalAI integration.
 *
 * The user config reads of this app are all lazy, so every write to these
 * keys must store lazy rows — including writes made out of band through the
 * deprecated IConfig API (occ user:setting), backup restores or other apps.
 * The lexicon lets core replace the requested storage shape on both reads
 * and writes.
 *
 * {@see ILexicon}
 */
class ConfigLexicon implements ILexicon {
	public const STT_LANGUAGE_KEY = 'stt_language';

	private const USER_CREDENTIAL_KEYS = ['api_key', 'basic_user', 'basic_password'];

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	#[\Override]
	public function getStrictness(): Strictness {
		return Strictness::IGNORE;
	}

	#[\Override]
	public function getAppConfigs(): array {
		return [];
	}

	#[\Override]
	public function getUserConfigs(): array {
		$entries = [
			new Entry(self::STT_LANGUAGE_KEY, ValueType::STRING, 'detect_language', 'Language used for speech-to-text transcription', true),
		];
		// Credential keys carry the ID of their service, so they can only be
		// declared once the services are listed here.
		$stored = json_decode(
			$this->appConfig->getValueString(Application::APP_ID, ServicesService::SERVICES_CONFIG_KEY, '[]', lazy: true),
			true,
		);
		if (is_array($stored)) {
			foreach ($stored as $service) {
				$id = $service['id'] ?? null;
				if (!is_string($id) || $id === '') {
					continue;
				}
				foreach (self::USER_CREDENTIAL_KEYS as $key) {
					$entries[] = new Entry('service_' . $id . '_' . $key, ValueType::STRING, '', 'User credential for service ' . $id, true);
				}
			}
		}
		return $entries;
	}
}
