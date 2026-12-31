<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Service;

use OCA\OpenAi\AppInfo\Application;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\L10N\IFactory;

/**
 * Resolves an IL10N bound to the task user's language.
 *
 * The injected IL10N resolves to the server default language in background
 * jobs, where no user session exists, so user-facing messages must go
 * through this instead.
 */
class TaskUserL10n {

	/** @var array<string, IL10N> */
	private array $cache = [];

	public function __construct(
		private IUserManager $userManager,
		private IFactory $l10nFactory,
		private IL10N $l,
	) {
	}

	public function get(?string $userId): IL10N {
		if ($userId === null) {
			return $this->l;
		}
		if (!isset($this->cache[$userId])) {
			$user = $this->userManager->get($userId);
			if ($user === null) {
				return $this->l;
			}
			$this->cache[$userId] = $this->l10nFactory->get(Application::APP_ID, $this->l10nFactory->getUserLanguage($user));
		}
		return $this->cache[$userId];
	}
}
