<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Tests\Unit\AuditLog;

use Exception;
use OCA\OpenAi\AuditLog\Operation;
use OCA\OpenAi\Controller\QuotaRuleController;
use OCA\OpenAi\Controller\ServiceController;
use OCA\OpenAi\Db\QuotaRuleMapper;
use OCA\OpenAi\Db\QuotaUsageMapper;
use OCA\OpenAi\Db\QuotaUserMapper;
use OCA\OpenAi\Service\OpenAiAPIService;
use OCA\OpenAi\Service\OpenAiSettingsService;
use OCA\OpenAi\Service\QuotaRuleService;
use OCA\OpenAi\Service\ServiceConfig;
use OCA\OpenAi\Service\ServicesService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\ICrypto;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AuditLoggingTest extends TestCase {
	/** @var list<CriticalActionPerformedEvent> */
	private array $events = [];
	private IEventDispatcher&MockObject $eventDispatcher;

	protected function setUp(): void {
		parent::setUp();
		$this->events = [];
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (object $event): void {
				$this->assertInstanceOf(CriticalActionPerformedEvent::class, $event);
				$this->events[] = $event;
			});
	}

	private function assertSingleEvent(Operation $operation, string $message, array $parameters): void {
		$this->assertCount(1, $this->events);
		$this->assertSame($message, $this->events[0]->getLogMessage());
		$this->assertSame($parameters, $this->events[0]->getParameters());
		if (method_exists($this->events[0], 'getOperation')) {
			$this->assertSame($operation->value, $this->events[0]->getOperation());
		}
	}

	private function servicesService(string $stored = '[]', ?IConfig $config = null): ServicesService {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(function () use (&$stored): string {
			return $stored;
		});
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value) use (&$stored): bool {
			$stored = $value;
			return true;
		});
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->createMock(ICache::class));
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnArgument(0);
		$crypto->method('decrypt')->willReturnArgument(0);
		$quotaRuleMapper = $this->createMock(QuotaRuleMapper::class);
		$quotaRuleMapper->method('getRulesOfService')->willReturn([]);
		return new ServicesService(
			$config ?? $this->createMock(IConfig::class),
			$appConfig,
			$cacheFactory,
			$crypto,
			$this->createMock(IDBConnection::class),
			$this->createMock(LoggerInterface::class),
			$quotaRuleMapper,
			$this->createMock(QuotaUserMapper::class),
			$this->eventDispatcher,
		);
	}

	public function testServiceCreated(): void {
		$service = $this->servicesService()->addService();

		$this->assertSingleEvent(Operation::ServiceCreated, 'OpenAI service %s was created', ['serviceId' => $service->getId()]);
	}

	public function testServiceDeleted(): void {
		$this->servicesService('[{"id":"s3"}]')->deleteService('s3');

		$this->assertSingleEvent(Operation::ServiceDeleted, 'OpenAI service %s was deleted', ['serviceId' => 's3']);
	}

	public function testUnknownServiceDeletionIsNotLogged(): void {
		try {
			$this->servicesService()->deleteService('s3');
			$this->fail('Expected an exception');
		} catch (Exception) {
		}
		$this->assertSame([], $this->events);
	}

	public function testUserCredentialsUpdated(): void {
		$this->servicesService('[{"id":"s1"}]')->setUserCredentials('alice', 's1', ['api_key' => 'secret-key']);

		$this->assertSingleEvent(Operation::UserCredentialsUpdated, 'User %s updated their credentials for OpenAI service %s', [
			'userId' => 'alice',
			'serviceId' => 's1',
		]);
		$this->assertStringNotContainsString('secret-key', json_encode($this->events[0]->getParameters()));
	}

	private function serviceController(ServicesService $servicesService, ?OpenAiAPIService $apiService = null): ServiceController {
		return new ServiceController(
			'integration_openai',
			$this->createMock(IRequest::class),
			$servicesService,
			$apiService ?? $this->createMock(OpenAiAPIService::class),
			$this->eventDispatcher,
			'admin',
		);
	}

	public function testServiceUpdated(): void {
		$servicesService = $this->createMock(ServicesService::class);
		$servicesService->method('updateService')->willReturn(ServiceConfig::fromArray('s1', []));

		$this->serviceController($servicesService)->update('s1', ['name' => ServiceConfig::SECRET_PLACEHOLDER, 'text_model' => 'x']);

		$this->assertSingleEvent(Operation::ServiceUpdated, 'OpenAI service %s was updated, submitted settings: %s', [
			'serviceId' => 's1',
			'submittedKeys' => 'name, text_model',
		]);
	}

	public function testServiceCredentialsUpdatedLogsKeysOnly(): void {
		$servicesService = $this->createMock(ServicesService::class);
		$servicesService->method('updateService')->willReturn(ServiceConfig::fromArray('s1', []));

		$this->serviceController($servicesService)->updateSensitive('s1', [
			'url' => 'https://example.com/v1',
			'api_key' => 'secret-key',
			'basic_password' => ServiceConfig::SECRET_PLACEHOLDER,
		]);

		$this->assertSingleEvent(Operation::ServiceCredentialsUpdated, 'OpenAI service %s was updated, submitted settings: %s', [
			'serviceId' => 's1',
			'submittedKeys' => 'url, api_key',
		]);
	}

	public function testFailedServiceUpdateIsNotLogged(): void {
		$servicesService = $this->createMock(ServicesService::class);
		$servicesService->method('updateService')->willThrowException(new Exception('Unknown service: s1'));

		$this->serviceController($servicesService)->update('s1', ['name' => 'Local']);

		$this->assertSame([], $this->events);
	}

	public function testAutoDetectedModalitiesAreLoggedAsUpdate(): void {
		$servicesService = $this->createMock(ServicesService::class);
		$servicesService->method('getServiceOrFail')->willReturn(ServiceConfig::fromArray('s1', []));
		$apiService = $this->createMock(OpenAiAPIService::class);
		$apiService->method('autoDetectModalities')->willReturn(['image_enabled' => true, 'stt_enabled' => false, 'tts_enabled' => false]);

		$this->serviceController($servicesService, $apiService)->autoDetectModalities('s1');

		$this->assertSingleEvent(Operation::ServiceUpdated, 'OpenAI service %s was updated, changed keys: %s', [
			'serviceId' => 's1',
			'changedKeys' => 'image_enabled, stt_enabled, tts_enabled',
		]);
	}

	private function existingRuleMapper(): QuotaRuleMapper {
		$quotaRuleMapper = $this->createMock(QuotaRuleMapper::class);
		$quotaRuleMapper->method('ruleExists')->with(7)->willReturn(true);
		$quotaRuleMapper->method('deleteRule')->with(7)->willReturn(1);
		return $quotaRuleMapper;
	}

	private function quotaRuleService(QuotaRuleMapper $quotaRuleMapper, ?QuotaUserMapper $quotaUserMapper = null): QuotaRuleService {
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->createMock(ICache::class));
		$servicesService = $this->createMock(ServicesService::class);
		$servicesService->method('getService')->willReturn(ServiceConfig::fromArray('s1', []));
		return new QuotaRuleService(
			$quotaRuleMapper,
			$quotaUserMapper ?? $this->createMock(QuotaUserMapper::class),
			$this->createMock(IGroupManager::class),
			$cacheFactory,
			$this->createMock(IUserManager::class),
			$this->createMock(QuotaUsageMapper::class),
			$this->createMock(IL10N::class),
			$this->createMock(LoggerInterface::class),
			$servicesService,
			$this->eventDispatcher,
		);
	}

	public function testQuotaRuleCreated(): void {
		$quotaRuleMapper = $this->createMock(QuotaRuleMapper::class);
		$quotaRuleMapper->method('addRule')->willReturn(7);

		$this->quotaRuleService($quotaRuleMapper)->addRule('s1');

		$this->assertSingleEvent(Operation::QuotaRuleCreated, 'OpenAI quota rule %d was created for service %s', [
			'ruleId' => 7,
			'serviceId' => 's1',
		]);
	}

	public function testQuotaRuleUpdated(): void {
		$this->quotaRuleService($this->existingRuleMapper())->updateRule(7, [
			'type' => 0,
			'amount' => 1000,
			'priority' => 1,
			'pool' => false,
			'service_id' => 's1',
			'entities' => [],
		]);

		$this->assertSingleEvent(Operation::QuotaRuleUpdated, 'OpenAI quota rule %d of service %s was updated: type %d, amount %d', [
			'ruleId' => 7,
			'serviceId' => 's1',
			'type' => 0,
			'amount' => 1000,
		]);
	}

	public function testInvalidQuotaRuleUpdateIsNotLogged(): void {
		try {
			$this->quotaRuleService($this->createMock(QuotaRuleMapper::class))->updateRule(7, [
				'type' => 0,
				'amount' => -1,
				'priority' => 1,
				'pool' => false,
				'service_id' => 's1',
				'entities' => [],
			]);
			$this->fail('Expected an exception');
		} catch (Exception) {
		}
		$this->assertSame([], $this->events);
	}

	public function testUnknownQuotaRuleUpdateIsNotLogged(): void {
		$this->quotaRuleService($this->createMock(QuotaRuleMapper::class))->updateRule(7, [
			'type' => 0,
			'amount' => 1000,
			'priority' => 1,
			'pool' => false,
			'service_id' => 's1',
			'entities' => [],
		]);

		$this->assertSame([], $this->events);
	}

	public function testQuotaRuleUpdateIsLoggedWhenTheEntityWriteFails(): void {
		$quotaUserMapper = $this->createMock(QuotaUserMapper::class);
		$quotaUserMapper->method('setUsers')->willThrowException(new Exception('entity write failed'));

		try {
			$this->quotaRuleService($this->existingRuleMapper(), $quotaUserMapper)->updateRule(7, [
				'type' => 0,
				'amount' => 1000,
				'priority' => 1,
				'pool' => false,
				'service_id' => 's1',
				'entities' => [],
			]);
			$this->fail('Expected an exception');
		} catch (Exception) {
		}
		$this->assertCount(1, $this->events);
		$this->assertSame(['ruleId' => 7, 'serviceId' => 's1', 'type' => 0, 'amount' => 1000], $this->events[0]->getParameters());
	}

	public function testQuotaRuleDeleted(): void {
		$this->quotaRuleService($this->existingRuleMapper())->deleteRule(7);

		$this->assertSingleEvent(Operation::QuotaRuleDeleted, 'OpenAI quota rule %d was deleted', ['ruleId' => 7]);
	}

	public function testUnknownQuotaRuleDeletionIsNotLogged(): void {
		$this->quotaRuleService($this->createMock(QuotaRuleMapper::class))->deleteRule(7);

		$this->assertSame([], $this->events);
	}

	public function testAdminConfigUpdated(): void {
		$service = new OpenAiSettingsService($this->createMock(IConfig::class), $this->createMock(IAppConfig::class), $this->eventDispatcher);

		$service->setAdminConfig(['usage_storage_time' => 30]);

		$this->assertSingleEvent(Operation::AdminConfigUpdated, 'OpenAI admin settings were changed: %s', ['changedKeys' => 'usage_storage_time']);
	}

	public function testQuotaUsageExported(): void {
		$quotaRuleService = $this->createMock(QuotaRuleService::class);
		$quotaRuleService->method('getQuotaUsage')->willReturn([['Name', 'Usage']]);
		$controller = new QuotaRuleController('integration_openai', $this->createMock(IRequest::class), $quotaRuleService, $this->eventDispatcher);

		$controller->getQuotaUsage(100, 200, 0);

		$this->assertSingleEvent(Operation::QuotaUsageExported, 'OpenAI quota usage from %d to %d of quota type %d was exported for service %s', [
			'startDate' => 100,
			'endDate' => 200,
			'type' => 0,
			'serviceId' => '',
		]);
	}
}
