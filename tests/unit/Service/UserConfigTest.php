<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The user config of the app is stored through IUserConfig: per-service
 * credentials encrypted with ICrypto and every value lazy loaded. These
 * tests cover that stored format and the migration that converts rows
 * written by the deprecated IConfig API.
 */

namespace OCA\OpenAi\Tests\Unit\Service;

use OCA\OpenAi\AppInfo\Application;
use OCA\OpenAi\Migration\Version060002Date20261215160423;
use OCA\OpenAi\Service\OpenAiSettingsService;
use OCA\OpenAi\Service\ServiceConfig;
use OCA\OpenAi\Service\ServicesService;
use OCP\Config\IUserConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;
use Test\Util\User\Dummy;

#[Group('DB')]
class UserConfigTest extends TestCase {
	private const TEST_USER = 'ucfg_test_user';
	private const TEST_USER2 = 'ucfg_test_user2';

	private ServicesService $servicesService;
	private OpenAiSettingsService $settingsService;
	private IUserConfig $userConfig;
	private IDBConnection $db;
	private ICrypto $crypto;

	/** @var ServiceConfig[] services created by a test, removed in tearDown() */
	private array $createdServices = [];

	private static Dummy $userBackend;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::$userBackend = new Dummy();
		self::$userBackend->createUser(self::TEST_USER, self::TEST_USER);
		self::$userBackend->createUser(self::TEST_USER2, self::TEST_USER2);
		\OCP\Server::get(\OCP\IUserManager::class)->registerBackend(self::$userBackend);
	}

	protected function setUp(): void {
		parent::setUp();
		$this->servicesService = \OCP\Server::get(ServicesService::class);
		$this->settingsService = \OCP\Server::get(OpenAiSettingsService::class);
		$this->userConfig = \OCP\Server::get(IUserConfig::class);
		$this->db = \OCP\Server::get(IDBConnection::class);
		$this->crypto = \OCP\Server::get(ICrypto::class);
	}

	protected function tearDown(): void {
		foreach ($this->createdServices as $service) {
			try {
				$this->servicesService->deleteService($service->getId());
			} catch (\Exception) {
				// the test may have deleted it itself
			}
		}
		$this->createdServices = [];
		foreach ([self::TEST_USER, self::TEST_USER2] as $userId) {
			foreach ($this->userConfig->getKeys($userId, Application::APP_ID) as $key) {
				$this->userConfig->deleteUserConfig($userId, Application::APP_ID, $key);
			}
		}
		parent::tearDown();
	}

	public static function tearDownAfterClass(): void {
		self::$userBackend->deleteUser(self::TEST_USER);
		self::$userBackend->deleteUser(self::TEST_USER2);
		\OCP\Server::get(\OCP\IUserManager::class)->removeBackend(self::$userBackend);
		parent::tearDownAfterClass();
	}

	private function createService(): ServiceConfig {
		$service = $this->servicesService->addService(['url' => 'https://api.example.com/v1']);
		$this->createdServices[] = $service;
		return $service;
	}

	/**
	 * The stored form of a user config value, straight from the database
	 *
	 * @return array{configvalue: string, type: int, flags: int, lazy: int}|null
	 */
	private function storedUserValue(string $userId, string $key): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('configvalue', 'type', 'flags', 'lazy')
			->from('preferences')
			->where($qb->expr()->eq('userid', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('appid', $qb->createNamedParameter(Application::APP_ID, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter($key, IQueryBuilder::PARAM_STR)));
		$result = $qb->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	public function testUserSecretsAreStoredEncryptedAndLazy(): void {
		$id = $this->createService()->getId();

		$this->servicesService->setUserCredentials(self::TEST_USER, $id, [
			'api_key' => 'sk-live-123',
			'basic_user' => 'bob',
			'basic_password' => 's3cret',
		]);

		$this->assertSame('sk-live-123', $this->servicesService->getUserApiKey(self::TEST_USER, $id));
		$this->assertSame('bob', $this->servicesService->getUserBasicUser(self::TEST_USER, $id));
		$this->assertSame('s3cret', $this->servicesService->getUserBasicPassword(self::TEST_USER, $id));

		// secrets are ICrypto ciphertext at rest, never the plaintext
		$storedKey = $this->storedUserValue(self::TEST_USER, 'service_' . $id . '_api_key');
		$this->assertNotNull($storedKey);
		$this->assertNotSame('sk-live-123', $storedKey['configvalue']);
		$this->assertSame('sk-live-123', $this->crypto->decrypt($storedKey['configvalue']));
		$this->assertSame(0, (int)$storedKey['flags']);
		$this->assertSame(1, (int)$storedKey['lazy']);

		// a non-secret value is stored in plaintext but lazy loaded as well
		$storedUser = $this->storedUserValue(self::TEST_USER, 'service_' . $id . '_basic_user');
		$this->assertNotNull($storedUser);
		$this->assertSame('bob', $storedUser['configvalue']);
		$this->assertSame(0, (int)$storedUser['flags']);
		$this->assertSame(1, (int)$storedUser['lazy']);
	}

	public function testUserCredentialsUpdateAndDelete(): void {
		$id = $this->createService()->getId();

		$this->servicesService->setUserCredentials(self::TEST_USER, $id, ['api_key' => 'first']);
		// the placeholder the frontend sends back never overwrites the secret
		$this->servicesService->setUserCredentials(self::TEST_USER, $id, ['api_key' => ServiceConfig::SECRET_PLACEHOLDER]);
		$this->assertSame('first', $this->servicesService->getUserApiKey(self::TEST_USER, $id));

		$this->servicesService->setUserCredentials(self::TEST_USER, $id, ['api_key' => 'second']);
		$this->assertSame('second', $this->servicesService->getUserApiKey(self::TEST_USER, $id));

		// an empty value deletes the key
		$this->servicesService->setUserCredentials(self::TEST_USER, $id, ['api_key' => '']);
		$this->assertSame('', $this->servicesService->getUserApiKey(self::TEST_USER, $id));
		$this->assertNull($this->storedUserValue(self::TEST_USER, 'service_' . $id . '_api_key'));
	}

	public function testUserCredentialsApplyToService(): void {
		$service = $this->createService();
		$id = $service->getId();

		$this->assertFalse($this->servicesService->userHasOwnCredentials(self::TEST_USER, $service));

		$this->servicesService->setUserCredentials(self::TEST_USER, $id, ['api_key' => 'mine']);
		$applied = $this->servicesService->applyUserCredentials($service, self::TEST_USER);

		$this->assertSame('mine', $applied->getApiKey());
		$this->assertTrue($this->servicesService->userHasOwnCredentials(self::TEST_USER, $service));
		$this->assertFalse($this->servicesService->userHasOwnCredentials(self::TEST_USER2, $service));

		$frontend = $this->servicesService->getUserCredentialsForFrontend(self::TEST_USER);
		$this->assertSame(ServiceConfig::SECRET_PLACEHOLDER, $frontend[$id]['api_key']);
		$this->assertSame('', $frontend[$id]['basic_password']);
	}

	public function testDeleteServiceDropsAllUserCredentials(): void {
		$id = $this->createService()->getId();
		foreach ([self::TEST_USER, self::TEST_USER2] as $userId) {
			$this->servicesService->setUserCredentials($userId, $id, [
				'api_key' => 'k',
				'basic_user' => 'u',
				'basic_password' => 'p',
			]);
		}

		$this->servicesService->deleteService($id);

		foreach ([self::TEST_USER, self::TEST_USER2] as $userId) {
			$this->assertSame([], $this->userConfig->getValues($userId, Application::APP_ID, 'service_' . $id . '_'));
		}
	}

	public function testLexiconForcesLazyStorageOnOutOfBandWrites(): void {
		$id = $this->createService()->getId();

		// a write through the legacy API requesting a non-lazy row — what
		// occ user:setting or a restored backup produces — is stored lazy
		// anyway, so the lazy reads of the getters still find it
		$this->userConfig->setValueString(self::TEST_USER, Application::APP_ID, 'stt_language', 'fr', lazy: false);
		$row = $this->storedUserValue(self::TEST_USER, 'stt_language');
		$this->assertNotNull($row);
		$this->assertSame(1, (int)$row['lazy']);
		$this->assertSame('fr', $this->settingsService->getUserSTTLanguage(self::TEST_USER));

		// same for the per-service credential keys the lexicon declares
		// dynamically from the configured services
		$this->userConfig->setValueString(self::TEST_USER, Application::APP_ID, 'service_' . $id . '_api_key', 'sk-occ', lazy: false);
		$row = $this->storedUserValue(self::TEST_USER, 'service_' . $id . '_api_key');
		$this->assertNotNull($row);
		$this->assertSame(1, (int)$row['lazy']);
	}

	public function testSttLanguage(): void {
		$this->assertSame('detect_language', $this->settingsService->getUserSTTLanguage(self::TEST_USER));
		$this->assertSame('detect_language', $this->settingsService->getUserSTTLanguage(null));

		$this->settingsService->setUserSTTLanguage(self::TEST_USER, 'fr');
		$this->assertSame('fr', $this->settingsService->getUserSTTLanguage(self::TEST_USER));

		$stored = $this->storedUserValue(self::TEST_USER, 'stt_language');
		$this->assertNotNull($stored);
		$this->assertSame(1, (int)$stored['lazy']);
		$this->assertSame(0, (int)$stored['flags']);
	}

	/**
	 * A row written by the old code: non-lazy, unflagged, type-mixed
	 */
	private function seedLegacyUserValue(string $userId, string $key, string $value): void {
		// insert the row directly: setUserValue goes through the config
		// lexicon and stores lazy, which is the migration's output, not
		// the legacy state it must convert
		$qb = $this->db->getQueryBuilder();
		$qb->insert('preferences')
			->values([
				'userid' => $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR),
				'appid' => $qb->createNamedParameter(Application::APP_ID, IQueryBuilder::PARAM_STR),
				'configkey' => $qb->createNamedParameter($key, IQueryBuilder::PARAM_STR),
				'configvalue' => $qb->createNamedParameter($value, IQueryBuilder::PARAM_STR),
				'type' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
				'flags' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
				'lazy' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
		// the user config caches keep no trace of the seeding path
		$this->userConfig->clearCacheAll();
	}

	private function runMigration(): void {
		\OCP\Server::get(Version060002Date20261215160423::class)->postSchemaChange(
			$this->createMock(IOutput::class),
			fn () => null,
			[],
		);
	}

	public function testMigrationConvertsLegacyRows(): void {
		$id = $this->createService()->getId();
		$this->seedLegacyUserValue(self::TEST_USER, 'service_' . $id . '_api_key', $this->crypto->encrypt('legacy-key'));
		$this->seedLegacyUserValue(self::TEST_USER, 'service_' . $id . '_basic_user', 'bob');
		$this->seedLegacyUserValue(self::TEST_USER, 'service_' . $id . '_basic_password', $this->crypto->encrypt('legacy-pass'));
		$this->seedLegacyUserValue(self::TEST_USER, 'stt_language', 'de');

		// the seeds are non-lazy like the rows the migration meets in
		// production, or the lazy assertions below could not fail
		$this->assertSame(0, (int)$this->storedUserValue(self::TEST_USER, 'service_' . $id . '_api_key')['lazy']);

		$this->runMigration();

		// secrets keep their ICrypto ciphertext and become lazy
		$this->assertSame('legacy-key', $this->servicesService->getUserApiKey(self::TEST_USER, $id));
		$this->assertSame('legacy-pass', $this->servicesService->getUserBasicPassword(self::TEST_USER, $id));
		$storedKey = $this->storedUserValue(self::TEST_USER, 'service_' . $id . '_api_key');
		$this->assertNotNull($storedKey);
		$this->assertSame('legacy-key', $this->crypto->decrypt($storedKey['configvalue']));
		$this->assertSame(0, (int)$storedKey['flags']);
		$this->assertSame(1, (int)$storedKey['lazy']);

		// non-secrets stay plaintext but become lazy
		$this->assertSame('bob', $this->servicesService->getUserBasicUser(self::TEST_USER, $id));
		$this->assertSame(1, (int)$this->storedUserValue(self::TEST_USER, 'service_' . $id . '_basic_user')['lazy']);
		$this->assertSame('de', $this->settingsService->getUserSTTLanguage(self::TEST_USER));

		// re-running the migration is a no-op
		$this->runMigration();
		$this->assertSame('legacy-key', $this->servicesService->getUserApiKey(self::TEST_USER, $id));
		$this->assertSame('de', $this->settingsService->getUserSTTLanguage(self::TEST_USER));
	}

	public function testUndecryptableSecretReadsAsAbsent(): void {
		$id = $this->createService()->getId();

		// a stored value that is not valid ICrypto ciphertext, e.g. after
		// corruption, reads back as an absent credential
		$this->userConfig->setValueString(self::TEST_USER, Application::APP_ID, 'service_' . $id . '_api_key', '!!!not-ciphertext!!!', lazy: true);
		$this->userConfig->clearCacheAll();

		$this->assertSame('', $this->servicesService->getUserApiKey(self::TEST_USER, $id));
	}

	public function testMigrationKeepsValuesVerbatim(): void {
		// the migration only changes the storage format; a value that cannot
		// be decrypted is kept as it is and still reads as an absent credential
		$this->seedLegacyUserValue(self::TEST_USER, 'service_s9_api_key', '!!!not-ciphertext!!!');
		$this->seedLegacyUserValue(self::TEST_USER, 'service_s9_basic_user', 'bob');

		$this->runMigration();

		$stored = $this->storedUserValue(self::TEST_USER, 'service_s9_api_key');
		$this->assertNotNull($stored);
		$this->assertSame('!!!not-ciphertext!!!', $stored['configvalue']);
		$this->assertSame(1, (int)$stored['lazy']);
		$this->assertSame('', $this->servicesService->getUserApiKey(self::TEST_USER, 's9'));
		$this->assertSame('bob', $this->storedUserValue(self::TEST_USER, 'service_s9_basic_user')['configvalue'] ?? null);
	}
}
