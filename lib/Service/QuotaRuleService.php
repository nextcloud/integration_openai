<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Service;

use Exception;
use OCA\OpenAi\AppInfo\Application;
use OCA\OpenAi\AuditLog\Operation;
use OCA\OpenAi\Db\EntityType;
use OCA\OpenAi\Db\QuotaRuleMapper;
use OCA\OpenAi\Db\QuotaUsageMapper;
use OCA\OpenAi\Db\QuotaUserMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\ICacheFactory;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class QuotaRuleService {
	public function __construct(
		private QuotaRuleMapper $quotaRuleMapper,
		private QuotaUserMapper $quotaUserMapper,
		private IGroupManager $groupManager,
		private ICacheFactory $cacheFactory,
		private IUserManager $userManager,
		private QuotaUsageMapper $quotaUsageMapper,
		private IL10N $l10n,
		private LoggerInterface $logger,
		private ServicesService $servicesService,
		private IEventDispatcher $eventDispatcher,
	) {
	}

	/**
	 * Returns the quota rule of a service that applies to the given user.
	 *
	 * Quota rules belong to one service: the budget a matching rule grants is
	 * spent on that service alone. When no rule of the service matches, the
	 * quota configured on the service itself applies, which is signalled by a
	 * null 'id'.
	 *
	 * @param int $quotaType
	 * @param string $userId It can be an empty string
	 * @param ServiceConfig $service the service the request is made to
	 * @return array{amount: int, pool: bool|int, id: int|null}
	 */
	public function getRule(int $quotaType, string $userId, ServiceConfig $service) {
		$cache = $this->cacheFactory->createDistributed(Application::APP_ID);
		$cacheKey = Application::QUOTA_RULES_CACHE_PREFIX . $quotaType . '-' . $userId . '-' . $service->getId();
		$rule = $cache->get($cacheKey);
		if ($rule === null) {
			try {
				$user = $this->userManager->get($userId);
				if ($user === null) {
					// re-use the db exception for not found users
					throw new DoesNotExistException('User not found: ' . $userId);
				}
				$groups = $this->groupManager->getUserGroupIds($user);
				$rule = $this->quotaRuleMapper->getRule($quotaType, $userId, $groups, $service->getId())->jsonSerialize();
			} catch (DoesNotExistException|MultipleObjectsReturnedException) {
				$rule = [
					'amount' => $service->getQuota($quotaType),
					'pool' => false,
					'id' => null,
				];
			}
			$cache->set($cacheKey, $rule);
		}
		return $rule;
	}

	/**
	 * Clears the cache for the quota rules
	 */
	public function clearCache(): void {
		$cache = $this->cacheFactory->createDistributed(Application::APP_ID);
		$cache->clear(Application::QUOTA_RULES_CACHE_PREFIX);
	}

	/**
	 * @return array
	 * @throws Exception
	 */
	public function getRules(): array {
		$rules = $this->quotaRuleMapper->getRules();
		$userManager = $this->userManager;
		return array_map(function ($rule) use ($userManager) {
			$entities = $this->quotaUserMapper->getUsers($rule->getId());
			$result = $rule->jsonSerialize();
			$result['entities'] = array_map(static function ($u) use ($userManager) {
				$displayName = $u->getEntityId();
				if ($u->getEntityType() === EntityType::USER->value) {
					$user = $userManager->get($u->getEntityId());
					$displayName = $user->getDisplayName();
				}
				return [
					'display_name' => $displayName,
					'entity_type' => $u->getEntityType(),
					'entity_id' => $u->getEntityId(),
					'id' => $u->getEntityType() . '-' . $u->getEntityId(),
				];
			}, $entities);
			$result['pool'] = $result['pool'] === 1;
			return $result;
		}, $rules);
	}

	/**
	 * @param string|null $serviceId the service the rule applies to, the first
	 *                               configured one when none is given
	 * @return array created rule with entities
	 * @throws Exception
	 */
	public function addRule(?string $serviceId = null): array {
		if ($serviceId === null) {
			$services = $this->servicesService->getServices();
			if ($services === []) {
				throw new Exception('No service to add a quota rule for');
			}
			$serviceId = $services[0]->getId();
		} else {
			$this->validateService($serviceId);
		}
		$id = $this->quotaRuleMapper->addRule(0, 0, 0, 0, $serviceId);
		$this->clearCache();
		$this->eventDispatcher->dispatchTyped(Operation::QuotaRuleCreated->event('OpenAI quota rule %d was created for service %s', [
			'ruleId' => $id,
			'serviceId' => $serviceId,
		]));
		return [
			'id' => $id,
			'type' => 0,
			'amount' => 0,
			'priority' => 0,
			'pool' => false,
			'service_id' => $serviceId,
			'entities' => [],
		];
	}

	/**
	 * @param int $id
	 * @param array $rule
	 * @return array updated rule with entities
	 * @throws Exception
	 */
	public function updateRule(int $id, array $rule): array {
		$this->validateRuleBasics($rule);
		$this->validateService($rule['service_id']);
		$this->validateEntities($rule['entities']);
		$exists = $this->quotaRuleMapper->ruleExists($id);
		$this->quotaRuleMapper->updateRule($id, $rule['type'], $rule['amount'], $rule['priority'], $rule['pool'], $rule['service_id']);
		try {
			$this->quotaUserMapper->setUsers($id, $rule['entities']);
		} finally {
			if ($exists) {
				$this->eventDispatcher->dispatchTyped(Operation::QuotaRuleUpdated->event('OpenAI quota rule %d of service %s was updated: type %d, amount %d', [
					'ruleId' => $id,
					'serviceId' => $rule['service_id'],
					'type' => $rule['type'],
					'amount' => $rule['amount'],
				]));
			}
		}
		$rule['id'] = $id;
		$this->clearCache();
		return $rule;
	}

	/**
	 * @param int $id
	 * @throws Exception
	 */
	public function deleteRule(int $id): void {
		$this->quotaUserMapper->deleteByRuleId($id);
		$deleted = $this->quotaRuleMapper->deleteRule($id);
		$this->clearCache();
		if ($deleted > 0) {
			$this->eventDispatcher->dispatchTyped(Operation::QuotaRuleDeleted->event('OpenAI quota rule %d was deleted', [
				'ruleId' => $id,
			]));
		}
	}

	/**
	 * Validate the basic parts of a quota rule: type and amount
	 *
	 * @param array $rule with keys 'type' and 'amount'
	 *
	 * @throws Exception if the type is invalid or the amount is less than 0
	 */
	private function validateRuleBasics(array $rule): void {
		$validTypes = [
			Application::QUOTA_TYPE_TEXT,
			Application::QUOTA_TYPE_IMAGE,
			Application::QUOTA_TYPE_TRANSCRIPTION,
			Application::QUOTA_TYPE_SPEECH,
		];
		if (!in_array($rule['type'], $validTypes, true)) {
			throw new Exception('Invalid quota type');
		}
		if ($rule['amount'] < 0) {
			throw new Exception('Amount must be >= 0');
		}
	}

	/**
	 * Validate the service a quota rule applies to
	 *
	 * @throws Exception if no such service is configured
	 */
	private function validateService(string $serviceId): void {
		if ($this->servicesService->getService($serviceId) === null) {
			throw new Exception('Unknown service: ' . $serviceId);
		}
	}

	/**
	 * Validate the entities of a quota rule
	 *
	 * @param array $entities contains each entity as an array with keys 'entity_type' and 'entity_id'
	 *
	 * @throws Exception if an entity is invalid
	 */
	private function validateEntities(array $entities) {
		foreach ($entities as $e) {
			if (!is_array($e)) {
				$this->logger->warning('Invalid entity', $e);
				throw new Exception('Invalid entity');
			}
			if (!isset($e['entity_type'], $e['entity_id']) || EntityType::tryFrom($e['entity_type']) === null || !is_string($e['entity_id'])) {
				$this->logger->warning('Invalid entity', $e);
				throw new Exception('Invalid entity');
			}
		}
	}
	public function getQuotaUsage(int $startDate, int $endDate, int $type, ?string $serviceId = null): array {
		$data = [[$this->l10n->t('Name'), $this->l10n->t('Usage')]];
		$users = $this->quotaUsageMapper->getUsersQuotaUsage($startDate, $endDate, $type, $serviceId);
		$pools = $this->quotaUsageMapper->getPoolsQuotaUsage($startDate, $endDate, $type, $serviceId);
		$usersIdx = 0;
		$poolsIdx = 0;
		while ($usersIdx < count($users) && $poolsIdx < count($pools)) {
			if ($users[$usersIdx]['usage'] > $pools[$poolsIdx]['usage']) {
				$data[] = [$users[$usersIdx]['user_id'], $users[$usersIdx]['usage']];
				$usersIdx++;
			} else {
				$data[] = [$this->l10n->t('Quota pool for rule %d', $pools[$poolsIdx]['pool']), $pools[$poolsIdx]['usage']];
				$poolsIdx++;
			}
		}
		while ($usersIdx < count($users)) {
			$data[] = [$users[$usersIdx]['user_id'], $users[$usersIdx]['usage']];
			$usersIdx++;
		}
		while ($poolsIdx < count($pools)) {
			$data[] = [$this->l10n->t('Quota pool for rule %d', $pools[$poolsIdx]['pool']), $pools[$poolsIdx]['usage']];
			$poolsIdx++;
		}
		return $data;
	}
}
