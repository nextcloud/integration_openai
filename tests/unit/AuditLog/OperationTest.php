<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Tests\Unit\AuditLog;

use OCA\OpenAi\AuditLog\Operation;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;

class OperationTest extends TestCase {
	public static function assertOperation(Operation $operation, CriticalActionPerformedEvent $event): void {
		if (method_exists($event, 'getOperation')) {
			self::assertSame($operation->value, $event->getOperation());
		}
	}

	public function testOperationIdsMatchTheServerFormat(): void {
		foreach (Operation::cases() as $operation) {
			$this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $operation->value);
			$this->assertStringStartsWith('integration_openai.', $operation->value);
		}
	}

	public function testEventCarriesMessageParametersAndOperation(): void {
		$event = Operation::ServiceCreated->event('OpenAI service %s was created', ['serviceId' => 's1']);

		$this->assertSame('OpenAI service %s was created', $event->getLogMessage());
		$this->assertSame(['serviceId' => 's1'], $event->getParameters());
		$this->assertFalse($event->getObfuscateParameters());
		self::assertOperation(Operation::ServiceCreated, $event);
	}

	public function testNullParameterBecomesEmptyString(): void {
		$event = Operation::QuotaUsageExported->event('%d %s', ['startDate' => 1, 'serviceId' => null]);

		$this->assertSame(['startDate' => 1, 'serviceId' => ''], $event->getParameters());
	}
}
