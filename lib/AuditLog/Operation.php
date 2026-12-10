<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\AuditLog;

use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * Operations of this app that are written to the admin audit log
 */
enum Operation: string {
	case ServiceCreated = 'integration_openai.service.created';
	case ServiceCredentialsUpdated = 'integration_openai.service_credentials.updated';
	case ServiceUpdated = 'integration_openai.service.updated';
	case ServiceDeleted = 'integration_openai.service.deleted';
	case UserCredentialsUpdated = 'integration_openai.user_credentials.updated';
	case QuotaRuleCreated = 'integration_openai.quota_rule.created';
	case QuotaRuleUpdated = 'integration_openai.quota_rule.updated';
	case QuotaRuleDeleted = 'integration_openai.quota_rule.deleted';
	case AdminConfigUpdated = 'integration_openai.admin_config.updated';
	case QuotaUsageExported = 'integration_openai.quota_usage.exported';

	/**
	 * Builds the audit event; the operation is attached on servers whose event supports it (Nextcloud 36+).
	 * Null parameters are logged as empty strings, as admin_audit drops entries with null parameters.
	 *
	 * @param array<string, string|int|null> $parameters named scalar parameters
	 */
	public function event(string $message, array $parameters = []): CriticalActionPerformedEvent {
		$parameters = array_map(static fn (string|int|null $value): string|int => $value ?? '', $parameters);
		$arguments = [$message, $parameters, false];
		if (method_exists(CriticalActionPerformedEvent::class, 'getOperation')) {
			$arguments[] = $this->value;
		}
		return new CriticalActionPerformedEvent(...$arguments);
	}
}
