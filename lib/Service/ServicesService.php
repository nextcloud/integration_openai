<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Service;

use Exception;
use OCA\OpenAi\AppInfo\Application;
use OCA\OpenAi\AuditLog\Operation;
use OCA\OpenAi\Db\QuotaRuleMapper;
use OCA\OpenAi\Db\QuotaUserMapper;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Stores and retrieves the list of connected OpenAI-compatible services.
 *
 * The services are kept as a JSON list in a single app config value, with the
 * secrets of each service encrypted. Every service has an immutable ID which
 * is part of the IDs of the task processing providers it exposes, so renaming
 * a service or changing its URL does not invalidate the admin's provider
 * preferences.
 */
class ServicesService {
	/** App config key holding the JSON list of connected services */
	public const SERVICES_CONFIG_KEY = 'services';

	/**
	 * Prefixes of the app config keys holding the measured processing time of
	 * a service. The ID of the service is appended to them, so that a slow
	 * service does not skew the runtime estimate of a fast one.
	 */
	public const TEXT_PROCESSING_TIME_KEY = 'text_generation_time';
	public const IMAGE_PROCESSING_TIME_KEY = 'image_generation_time';
	public const PROCESSING_TIME_KEYS = [self::TEXT_PROCESSING_TIME_KEY, self::IMAGE_PROCESSING_TIME_KEY];

	/** @var ServiceConfig[]|null */
	private ?array $servicesCache = null;

	public function __construct(
		private IUserConfig $userConfig,
		private IAppConfig $appConfig,
		private ICacheFactory $cacheFactory,
		private ICrypto $crypto,
		private LoggerInterface $logger,
		private QuotaRuleMapper $quotaRuleMapper,
		private QuotaUserMapper $quotaUserMapper,
		private IEventDispatcher $eventDispatcher,
	) {
	}

	/**
	 * All configured services, in the order the admin created them
	 *
	 * @return ServiceConfig[]
	 */
	public function getServices(): array {
		if ($this->servicesCache !== null) {
			return $this->servicesCache;
		}
		$services = [];
		foreach ($this->getStoredServices() as $values) {
			foreach (ServiceConfig::SECRET_PROPERTIES as $secret) {
				$values[$secret] = $this->decrypt($values[$secret] ?? '');
			}
			$services[] = ServiceConfig::fromArray($values['id'], $values);
		}
		$this->servicesCache = $services;
		return $services;
	}

	/**
	 * The stored rows of the service list, with the secrets still encrypted.
	 *
	 * @return list<array<string, mixed>> rows that have a string 'id'
	 */
	private function getStoredServices(): array {
		$storedString = $this->appConfig->getValueString(Application::APP_ID, self::SERVICES_CONFIG_KEY, '[]', lazy: true);
		try {
			$stored = json_decode($storedString, true, flags: JSON_THROW_ON_ERROR);
		} catch (Throwable $e) {
			$this->logger->error('Could not decode the stored service list', ['exception' => $e]);
			$stored = [];
		}
		if (!is_array($stored)) {
			$stored = [];
		}

		$rows = [];
		foreach ($stored as $values) {
			if (!is_array($values) || !isset($values['id']) || !is_string($values['id'])) {
				continue;
			}
			$rows[] = $values;
		}
		return $rows;
	}

	public function getService(string $id): ?ServiceConfig {
		foreach ($this->getServices() as $service) {
			if ($service->getId() === $id) {
				return $service;
			}
		}
		return null;
	}

	/**
	 * @throws Exception if the service does not exist
	 */
	public function getServiceOrFail(string $id): ServiceConfig {
		$service = $this->getService($id);
		if ($service === null) {
			throw new Exception('Unknown service: ' . $id);
		}
		return $service;
	}

	public function hasOpenAiService(): bool {
		// This answers the public capabilities endpoint, so it reads the stored
		// rows directly: going through getServices() would decrypt every
		// secret of every service just to look at the URLs.
		foreach ($this->getStoredServices() as $values) {
			$withoutSecrets = array_diff_key($values, array_flip(ServiceConfig::SECRET_PROPERTIES));
			if (ServiceConfig::fromArray($values['id'], $withoutSecrets)->isUsingOpenAi()) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Create a new service
	 *
	 * @param array<string, mixed> $values
	 * @throws Exception if a value has an invalid type
	 */
	public function addService(array $values = []): ServiceConfig {
		$this->validate($values);
		$services = $this->getServices();
		$services[] = ServiceConfig::fromArray($this->generateId(), $values);
		$this->storeServices($services);
		$service = $this->getServiceOrFail(end($services)->getId());
		$this->eventDispatcher->dispatchTyped(Operation::ServiceCreated->event('OpenAI service %s was created', [
			'serviceId' => $service->getId(),
		]));
		return $service;
	}

	/**
	 * Update the given properties of an existing service. Properties that are
	 * not present in $values are left untouched. A secret set to the
	 * placeholder value is left untouched as well, so the frontend can send
	 * back the redacted representation it received.
	 *
	 * @param array<string, mixed> $values
	 * @throws Exception if the service does not exist or a value has an invalid type
	 */
	public function updateService(string $id, array $values): ServiceConfig {
		$this->validate($values);
		foreach (ServiceConfig::SECRET_PROPERTIES as $secret) {
			if (($values[$secret] ?? null) === ServiceConfig::SECRET_PLACEHOLDER) {
				unset($values[$secret]);
			}
		}
		$services = $this->getServices();
		$found = false;
		foreach ($services as $index => $service) {
			if ($service->getId() === $id) {
				$services[$index] = $service->with($values);
				$found = true;
				break;
			}
		}
		if (!$found) {
			throw new Exception('Unknown service: ' . $id);
		}
		$this->storeServices($services);
		return $this->getServiceOrFail($id);
	}

	/**
	 * @throws Exception if the service does not exist
	 */
	public function deleteService(string $id): void {
		$services = $this->getServices();
		$remaining = array_values(array_filter(
			$services,
			static fn (ServiceConfig $service) => $service->getId() !== $id,
		));
		if (count($remaining) === count($services)) {
			throw new Exception('Unknown service: ' . $id);
		}
		$this->storeServices($remaining);
		foreach (self::PROCESSING_TIME_KEYS as $key) {
			$this->appConfig->deleteKey(Application::APP_ID, $key . '_' . $id);
		}
		$this->deleteAllUserCredentials($id);
		$this->deleteQuotaRules($id);
		$this->eventDispatcher->dispatchTyped(Operation::ServiceDeleted->event('OpenAI service %s was deleted', [
			'serviceId' => $id,
		]));
	}

	/**
	 * Drop the quota rules of a service that is gone: they govern that service
	 * alone, so there is nothing left for them to limit.
	 */
	private function deleteQuotaRules(string $id): void {
		try {
			foreach ($this->quotaRuleMapper->getRulesOfService($id) as $rule) {
				$this->quotaUserMapper->deleteByRuleId($rule->getId());
			}
			$this->quotaRuleMapper->deleteRulesOfService($id);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Could not delete the quota rules of the removed service ' . $id,
				['exception' => $e],
			);
		}
	}

	/**
	 * Drop the credentials every user provided for a service that is gone, so
	 * that no secret material is left behind.
	 *
	 * The recorded quota usage of the service is deliberately kept: it is real
	 * usage, it still shows up in the usage export of the period it happened
	 * in, and the cleanup job prunes it with the rest of the usage history.
	 */
	private function deleteAllUserCredentials(string $id): void {
		try {
			foreach (['api_key', 'basic_user', 'basic_password'] as $key) {
				$this->userConfig->deleteKey(Application::APP_ID, $this->userKey($id, $key));
			}
		} catch (Throwable $e) {
			$this->logger->warning(
				'Could not delete the user credentials of the removed service ' . $id,
				['exception' => $e],
			);
		}
	}

	/**
	 * Replace the whole service list. Used by the migration from the
	 * single-service configuration.
	 *
	 * @param ServiceConfig[] $services
	 */
	public function setServices(array $services): void {
		$this->storeServices(array_values($services));
	}

	/**
	 * Representation of all services for the admin frontend, without secrets
	 *
	 * @return list<array<string, mixed>>
	 */
	public function getServicesForFrontend(): array {
		return array_values(array_map(
			static fn (ServiceConfig $service) => $service->jsonSerializeRedacted(),
			$this->getServices(),
		));
	}

	/**
	 * Return the service as it should be used for requests on behalf of
	 * $userId: with the user's own credentials if they configured any.
	 */
	public function applyUserCredentials(ServiceConfig $service, ?string $userId): ServiceConfig {
		if ($userId === null) {
			return $service;
		}
		$values = [];
		$apiKey = $this->getUserApiKey($userId, $service->getId());
		if ($apiKey !== '') {
			$values['api_key'] = $apiKey;
		}
		$basicUser = $this->getUserBasicUser($userId, $service->getId());
		$basicPassword = $this->getUserBasicPassword($userId, $service->getId());
		if ($basicUser !== '' && $basicPassword !== '') {
			$values['basic_user'] = $basicUser;
			$values['basic_password'] = $basicPassword;
		}
		return $values === [] ? $service : $service->with($values);
	}

	/**
	 * Whether the user provided their own credentials for this service, which
	 * exempts them from the quotas.
	 *
	 * Only the credentials that requests to this service actually use count:
	 * an API key stored for a service that authenticates with basic auth is
	 * never sent, so it must not lift the quotas while the admin's
	 * credentials pay for the requests.
	 */
	public function userHasOwnCredentials(?string $userId, ServiceConfig $service): bool {
		if ($userId === null) {
			return false;
		}
		if ($service->usesBasicAuth()) {
			return $this->getUserBasicUser($userId, $service->getId()) !== ''
				&& $this->getUserBasicPassword($userId, $service->getId()) !== '';
		}
		return $this->getUserApiKey($userId, $service->getId()) !== '';
	}

	public function getUserApiKey(string $userId, string $serviceId): string {
		return $this->getUserSecret($userId, $serviceId, 'api_key');
	}

	public function getUserBasicUser(string $userId, string $serviceId): string {
		return $this->userConfig->getValueString($userId, Application::APP_ID, $this->userKey($serviceId, 'basic_user'), lazy: true);
	}

	public function getUserBasicPassword(string $userId, string $serviceId): string {
		return $this->getUserSecret($userId, $serviceId, 'basic_password');
	}

	/**
	 * The per-service credentials of a user, for the personal settings page.
	 * Secrets are redacted.
	 *
	 * @return array<string, array{api_key: string, basic_user: string, basic_password: string}>
	 */
	public function getUserCredentialsForFrontend(string $userId): array {
		$credentials = [];
		foreach ($this->getServices() as $service) {
			$apiKey = $this->getUserApiKey($userId, $service->getId());
			$basicPassword = $this->getUserBasicPassword($userId, $service->getId());
			$credentials[$service->getId()] = [
				'api_key' => $apiKey === '' ? '' : ServiceConfig::SECRET_PLACEHOLDER,
				'basic_user' => $this->getUserBasicUser($userId, $service->getId()),
				'basic_password' => $basicPassword === '' ? '' : ServiceConfig::SECRET_PLACEHOLDER,
			];
		}
		return $credentials;
	}

	/**
	 * Store the credentials a user provided for one service
	 *
	 * @param array<string, mixed> $values with any of the keys api_key, basic_user, basic_password
	 * @throws Exception if the service does not exist
	 */
	public function setUserCredentials(string $userId, string $serviceId, array $values): void {
		$this->getServiceOrFail($serviceId);
		foreach (['api_key', 'basic_user', 'basic_password'] as $key) {
			if (!isset($values[$key]) || !is_string($values[$key])) {
				continue;
			}
			$value = $values[$key];
			if ($value === ServiceConfig::SECRET_PLACEHOLDER) {
				continue;
			}
			$configKey = $this->userKey($serviceId, $key);
			if ($value === '') {
				$this->userConfig->deleteUserConfig($userId, Application::APP_ID, $configKey);
				continue;
			}
			$this->userConfig->setValueString(
				$userId, Application::APP_ID, $configKey,
				$key === 'basic_user' ? $value : $this->crypto->encrypt($value),
				lazy: true,
			);
		}
		$this->eventDispatcher->dispatchTyped(Operation::UserCredentialsUpdated->event('User %s updated their credentials for OpenAI service %s', [
			'userId' => $userId,
			'serviceId' => $serviceId,
		]));
	}

	/**
	 * @param ServiceConfig[] $services
	 */
	private function storeServices(array $services): void {
		$stored = array_map(function (ServiceConfig $service) {
			$values = $service->jsonSerialize();
			foreach (ServiceConfig::SECRET_PROPERTIES as $secret) {
				$values[$secret] = $values[$secret] === '' ? '' : $this->crypto->encrypt($values[$secret]);
			}
			return $values;
		}, $services);
		$this->appConfig->setValueString(
			Application::APP_ID,
			self::SERVICES_CONFIG_KEY,
			json_encode($stored, JSON_THROW_ON_ERROR),
			lazy: true,
			sensitive: true,
		);
		$this->servicesCache = null;
		// the quota amounts of a service are part of the cached fallback quota
		// rule, so a changed quota would otherwise not be enforced
		$this->cacheFactory->createDistributed(Application::APP_ID)
			->clear(Application::QUOTA_RULES_CACHE_PREFIX);
	}

	/**
	 * @param array<string, mixed> $values
	 * @throws Exception if a value has an invalid type
	 */
	private function validate(array $values): void {
		foreach ($values as $key => $value) {
			if ($key === 'id') {
				// the ID is not writable
				continue;
			}
			if (!isset(ServiceConfig::PROPERTY_TYPES[$key])) {
				throw new Exception('Invalid service property: ' . $key);
			}
			$expected = ServiceConfig::PROPERTY_TYPES[$key];
			if (in_array($key, ['use_max_completion_tokens_param', 'image_request_auth'], true) && $value === null) {
				// null means "decide based on the service URL"
				continue;
			}
			if (gettype($value) !== $expected) {
				throw new Exception('Invalid type for ' . $key . '. Expected ' . $expected . ', got ' . gettype($value));
			}
		}
		foreach (['llm_extra_params', 'image_extra_params', 'image_edit_extra_params', 'stt_extra_params', 'tts_extra_params'] as $extraParamsKey) {
			if (!isset($values[$extraParamsKey]) || $values[$extraParamsKey] === '') {
				continue;
			}
			$decodedExtraParams = json_decode((string)$values[$extraParamsKey]);
			// services upgraded from versions that wrote the parameters as a
			// JSON list carry "[]": an empty list is the same as no parameters
			if ($decodedExtraParams === []) {
				continue;
			}
			if (!$decodedExtraParams instanceof \stdClass) {
				throw new Exception($extraParamsKey . ' must be a JSON object');
			}
			$decodedExtraParams = get_object_vars($decodedExtraParams);
			// 'audio' is stream_format's documented non-streamed value — only
			// an actual streaming mode must be rejected
			if ($extraParamsKey !== 'llm_extra_params' && (!empty($decodedExtraParams['stream']) || ($decodedExtraParams['stream_format'] ?? null) === 'sse')) {
				throw new Exception($extraParamsKey . ' cannot enable streaming: this endpoint does not support streamed responses');
			}
		}
		if (isset($values['url']) && $values['url'] !== '' && !filter_var($values['url'], FILTER_VALIDATE_URL)) {
			throw new Exception('Invalid service URL');
		}
		if (isset($values['default_image_size']) && $values['default_image_size'] !== ''
			&& preg_match('/^\d+x\d+$/', (string)$values['default_image_size']) !== 1) {
			throw new Exception('Invalid image size value. Expected the format <width>x<height>');
		}
	}

	/**
	 * The ID of the next service.
	 *
	 * IDs are never reused, so the counter is the source of truth. It is
	 * still checked against the IDs that are actually taken: an upgrade that
	 * was aborted between writing the service list and the counter would
	 * otherwise hand out an ID that is already in use.
	 */
	private function generateId(): string {
		$taken = [];
		foreach ($this->getStoredServices() as $values) {
			$taken[$values['id']] = true;
		}
		$counter = $this->appConfig->getValueInt(Application::APP_ID, 'service_id_counter', 0);
		do {
			$counter++;
			$id = 's' . $counter;
		} while (isset($taken[$id]));
		$this->appConfig->setValueInt(Application::APP_ID, 'service_id_counter', $counter);
		return $id;
	}

	private function userKey(string $serviceId, string $key): string {
		return 'service_' . $serviceId . '_' . $key;
	}

	private function getUserSecret(string $userId, string $serviceId, string $key): string {
		return $this->decrypt(
			$this->userConfig->getValueString($userId, Application::APP_ID, $this->userKey($serviceId, $key), lazy: true)
		);
	}

	private function decrypt(mixed $value): string {
		if (!is_string($value) || $value === '') {
			return '';
		}
		try {
			return $this->crypto->decrypt($value);
		} catch (Throwable $e) {
			$this->logger->warning('Could not decrypt a stored secret', ['exception' => $e]);
			return '';
		}
	}
}
