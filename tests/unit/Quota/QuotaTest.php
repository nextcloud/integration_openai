<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 *
 * This unit test is designed to test the pool quota functionality
 * and the notifications for when quota is exceeded
 */

namespace OCA\OpenAi\Tests\Unit\Quota;

use Exception;
use OCA\OpenAi\AppInfo\Application;
use OCA\OpenAi\Db\EntityType;
use OCA\OpenAi\Db\QuotaUsageMapper;
use OCA\OpenAi\Service\AudioTranscodingService;
use OCA\OpenAi\Service\ContentChunkParserService;
use OCA\OpenAi\Service\OpenAiAPIService;
use OCA\OpenAi\Service\OpenAiFileService;
use OCA\OpenAi\Service\OpenAiSettingsService;
use OCA\OpenAi\Service\QuotaRuleService;
use OCA\OpenAi\Service\ServiceConfig;
use OCA\OpenAi\Service\ServicesService;
use OCA\OpenAi\Service\StreamingService;
use OCP\Files\File;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\Notification\IManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Test\TestCase;
use Test\Util\User\Dummy;
use Throwable;

#[Group('DB')]
class QuotaTest extends TestCase {
	public const APP_NAME = 'integration_openai';
	public const TEST_USER1 = 'testuser1';
	public const TEST_USER2 = 'testuser2';

	private OpenAiAPIService $openAiApiService;
	private OpenAiSettingsService $openAiSettingsService;
	/**
	 * @var MockObject|IManager
	 */
	private $notificationManager;
	/**
	 * @var MockObject|ICacheFactory
	 */
	private $cacheFactory;
	/**
	 * @var MockObject|IClient
	 */
	private $iClient;
	/**
	 * @var array<int, array{name: string, contents: mixed}> multipart parts of the latest captured POST
	 */
	private array $capturedMultipart = [];
	private QuotaUsageMapper $quotaUsageMapper;
	private AudioTranscodingService&MockObject $audioTranscodingService;
	private QuotaRuleService $quotaRuleService;
	private ServicesService $servicesService;
	private ServiceConfig $service;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$backend = new Dummy();
		$backend->createUser(self::TEST_USER1, self::TEST_USER1);
		$backend->createUser(self::TEST_USER2, self::TEST_USER2);
		\OCP\Server::get(IUserManager::class)->registerBackend($backend);
	}

	protected function setUp(): void {
		parent::setUp();

		$this->loginAsUser(self::TEST_USER1);

		$this->openAiSettingsService = \OCP\Server::get(OpenAiSettingsService::class);

		$this->quotaUsageMapper = \OCP\Server::get(QuotaUsageMapper::class);

		$this->notificationManager = $this->createMock(IManager::class);

		$this->cacheFactory = $this->createMock(ICacheFactory::class);

		$this->quotaRuleService = \OCP\Server::get(QuotaRuleService::class);

		$this->audioTranscodingService = $this->createMock(AudioTranscodingService::class);

		$this->servicesService = \OCP\Server::get(ServicesService::class);
		$this->service = $this->servicesService->addService(['name' => 'Quota test service']);

		$clientService = $this->createMock(IClientService::class);
		$this->iClient = $this->createMock(\OCP\Http\Client\IClient::class);
		$clientService->method('newClient')->willReturn($this->iClient);

		$this->openAiApiService = new OpenAiAPIService(
			\OCP\Server::get(LoggerInterface::class),
			$this->createMock(IL10N::class),
			\OCP\Server::get(IAppConfig::class),
			$this->cacheFactory,
			\OCP\Server::get(QuotaUsageMapper::class),
			$this->openAiSettingsService,
			new StreamingService(
				$this->createMock(IL10N::class),
				new ContentChunkParserService(),
			),
			new ContentChunkParserService(),
			new OpenAiFileService(
				$this->createMock(IL10N::class),
				$this->createMock(\OCP\Files\IRootFolder::class),
				$this->createMock(\OCP\TaskProcessing\IManager::class),
				$this->createMock(LoggerInterface::class),
			),
			$this->notificationManager,
			\OCP\Server::get(QuotaRuleService::class),
			$this->servicesService,
			$this->audioTranscodingService,
			$clientService,
			true
		);
	}

	protected function tearDown(): void {
		$this->servicesService->deleteService($this->service->getId());
		$this->quotaRuleService->clearCache();
		parent::tearDown();
	}

	public static function tearDownAfterClass(): void {
		// Delete quota usage for test user
		$quotaUsageMapper = \OCP\Server::get(QuotaUsageMapper::class);
		try {
			$quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
		} catch (\OCP\Db\Exception|RuntimeException|Exception|Throwable $e) {
			// Ignore
		}
		$rules = \OCP\Server::get(QuotaRuleService::class)->getRules();
		foreach ($rules as $rule) {
			\OCP\Server::get(QuotaRuleService::class)->deleteRule($rule['id']);
		}

		$backend = new Dummy();
		$backend->deleteUser(self::TEST_USER1);
		$backend->deleteUser(self::TEST_USER2);
		\OCP\Server::get(IUserManager::class)->removeBackend($backend);

		parent::tearDownAfterClass();
	}
	public function testNotification(): void {
		// the quota amounts belong to the service
		$this->service = $this->servicesService->updateService($this->service->getId(), ['quotas' => [1, 1, 1, 1]]);
		$this->quotaRuleService->clearCache();
		$cache = $this->createMock(ICache::class);
		$this->cacheFactory->method('createLocal')->willReturn($cache);
		$key = 'quota_exceeded_' . self::TEST_USER1 . '_' . Application::QUOTA_TYPE_TEXT . '_' . $this->service->getId();

		$cache->expects($this->any())->method('get')->with($key)->willReturnOnConsecutiveCalls(null, true, true);
		$cache->expects($this->once())->method('set')->with($key, true, 3600);

		$this->notificationManager->expects($this->once())->method('notify');
		$this->assertFalse($this->openAiApiService->isQuotaExceeded(self::TEST_USER1, Application::QUOTA_TYPE_TEXT, $this->service));
		$this->quotaUsageMapper->createQuotaUsage(self::TEST_USER1, Application::QUOTA_TYPE_TEXT, 100, -1, $this->service->getId());

		// Send notification
		$this->assertTrue($this->openAiApiService->isQuotaExceeded(self::TEST_USER1, Application::QUOTA_TYPE_TEXT, $this->service));
		// Try again to make sure a notification is only sent once
		$this->assertTrue($this->openAiApiService->isQuotaExceeded(self::TEST_USER1, Application::QUOTA_TYPE_TEXT, $this->service));
		// Clear quota usage
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTranscriptionQuotaIsCheckedBeforeTranscoding(): void {
		$this->service = $this->servicesService->updateService($this->service->getId(), ['quotas' => [0, 0, 1, 0]]);
		$this->quotaRuleService->clearCache();
		$this->cacheFactory->method('createLocal')->willReturn($this->createMock(ICache::class));
		$this->quotaUsageMapper->createQuotaUsage(self::TEST_USER1, Application::QUOTA_TYPE_TRANSCRIPTION, 100, -1, $this->service->getId());

		$this->audioTranscodingService->expects($this->never())->method('prepareForTranscription');

		try {
			$this->openAiApiService->transcribeFile(self::TEST_USER1, $this->service, $this->createMock(File::class));
			$this->fail('Expected the transcription quota to be exceeded');
		} catch (Exception $e) {
			$this->assertSame(\OCP\AppFramework\Http::STATUS_TOO_MANY_REQUESTS, $e->getCode());
		} finally {
			$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
		}
	}

	public function testQuotaIsCountedPerService(): void {
		$this->service = $this->servicesService->updateService($this->service->getId(), ['quotas' => [10, 0, 0, 0]]);
		$otherService = $this->servicesService->addService(['name' => 'Other quota test service', 'quotas' => [10, 0, 0, 0]]);
		$this->quotaRuleService->clearCache();
		$cache = $this->createMock(ICache::class);
		$this->cacheFactory->method('createLocal')->willReturn($cache);

		// usage on one service does not count against the quota of the other
		$this->quotaUsageMapper->createQuotaUsage(self::TEST_USER1, Application::QUOTA_TYPE_TEXT, 100, -1, $this->service->getId());
		$this->assertTrue($this->openAiApiService->isQuotaExceeded(self::TEST_USER1, Application::QUOTA_TYPE_TEXT, $this->service));
		$this->assertFalse($this->openAiApiService->isQuotaExceeded(self::TEST_USER1, Application::QUOTA_TYPE_TEXT, $otherService));

		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
		$this->servicesService->deleteService($otherService->getId());
	}
	public function testQuotaPool(): void {
		// Create a quota rule for both test users as a pool
		$this->service = $this->servicesService->updateService($this->service->getId(), ['quotas' => [1000, 1, 1, 1]]);
		$this->quotaRuleService->clearCache();
		$rule = $this->quotaRuleService->addRule($this->service->getId());
		$rule['type'] = Application::QUOTA_TYPE_TEXT;
		$rule['amount'] = 10;
		$rule['pool'] = true;
		$rule['entities'] = [
			[
				'entity_id' => self::TEST_USER1,
				'entity_type' => EntityType::USER->value,
			],
			[
				'entity_id' => self::TEST_USER2,
				'entity_type' => EntityType::USER->value,
			]
		];
		$this->quotaRuleService->updateRule($rule['id'], $rule);

		$this->assertFalse($this->openAiApiService->isQuotaExceeded(self::TEST_USER1, Application::QUOTA_TYPE_TEXT, $this->service));
		$this->quotaUsageMapper->createQuotaUsage(self::TEST_USER1, Application::QUOTA_TYPE_TEXT, 100, $rule['id'], $this->service->getId());

		$this->assertTrue($this->openAiApiService->isQuotaExceeded(self::TEST_USER1, Application::QUOTA_TYPE_TEXT, $this->service));
		// Check other user
		$this->assertTrue($this->openAiApiService->isQuotaExceeded(self::TEST_USER2, Application::QUOTA_TYPE_TEXT, $this->service));
		// Clear quota usage
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER2);
	}

	public function testRuleOnlyAppliesToItsOwnService(): void {
		// the rule raises the quota of its own service well above the one the
		// other service allows, so which of the two applies is unambiguous
		$this->service = $this->servicesService->updateService($this->service->getId(), ['quotas' => [10, 0, 0, 0]]);
		$otherService = $this->servicesService->addService(['name' => 'Other quota rule test service', 'quotas' => [10, 0, 0, 0]]);
		$this->quotaRuleService->clearCache();
		$cache = $this->createMock(ICache::class);
		$this->cacheFactory->method('createLocal')->willReturn($cache);

		$rule = $this->quotaRuleService->addRule($this->service->getId());
		$rule['type'] = Application::QUOTA_TYPE_TEXT;
		$rule['amount'] = 1000;
		$rule['entities'] = [
			[
				'entity_id' => self::TEST_USER1,
				'entity_type' => EntityType::USER->value,
			],
		];
		$this->quotaRuleService->updateRule($rule['id'], $rule);

		$this->quotaUsageMapper->createQuotaUsage(self::TEST_USER1, Application::QUOTA_TYPE_TEXT, 100, -1, $this->service->getId());
		$this->quotaUsageMapper->createQuotaUsage(self::TEST_USER1, Application::QUOTA_TYPE_TEXT, 100, -1, $otherService->getId());

		// the rule grants 1000 units on its own service
		$this->assertFalse($this->openAiApiService->isQuotaExceeded(self::TEST_USER1, Application::QUOTA_TYPE_TEXT, $this->service));
		// the other service is untouched by it and keeps its own quota of 10
		$this->assertTrue($this->openAiApiService->isQuotaExceeded(self::TEST_USER1, Application::QUOTA_TYPE_TEXT, $otherService));

		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
		$this->quotaRuleService->deleteRule($rule['id']);
		$this->servicesService->deleteService($otherService->getId());
	}

	public function testRulesAreDeletedWithTheirService(): void {
		$service = $this->servicesService->addService(['name' => 'Disposable quota rule test service']);
		$rule = $this->quotaRuleService->addRule($service->getId());
		$rule['type'] = Application::QUOTA_TYPE_TEXT;
		$rule['amount'] = 10;
		$rule['entities'] = [
			[
				'entity_id' => self::TEST_USER1,
				'entity_type' => EntityType::USER->value,
			],
		];
		$this->quotaRuleService->updateRule($rule['id'], $rule);

		$this->servicesService->deleteService($service->getId());

		$ruleIds = array_column($this->quotaRuleService->getRules(), 'id');
		$this->assertNotContains($rule['id'], $ruleIds);
	}

	/**
	 * A single audio chunk for the mocked transcoding service.
	 */
	private function fakeAudioChunks(): \Generator {
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, 'data');
		rewind($stream);
		yield ['stream' => $stream, 'size' => 4, 'extension' => 'mp3', 'offset' => 0.0];
	}

	/**
	 * A JSON response whose body carries `text` and `duration` but no
	 * `segments`, like a word-only `timestamp_granularities` request.
	 */
	private function jsonResponse(array $body): \OCP\Http\Client\IResponse&MockObject {
		$response = $this->createMock(\OCP\Http\Client\IResponse::class);
		$response->method('getBody')->willReturn(json_encode($body));
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getHeader')->with('Content-Type')->willReturn('application/json');
		return $response;
	}

	private function captureMultipart(\OCP\Http\Client\IResponse $response): void {
		$this->iClient->method('post')->willReturnCallback(function ($url, $options) use ($response) {
			$this->capturedMultipart = $options['multipart'] ?? [];
			return $response;
		});
	}

	/**
	 * @return string[] the `name` of every captured multipart part
	 */
	private function multipartPartNames(): array {
		return array_column($this->capturedMultipart, 'name');
	}

	public function testTranscriptionQuotaUsesDurationWhenSegmentsAreMissing(): void {
		// a word-only timestamp_granularities response carries `words` and
		// `duration` but no `segments` — the quota must still be recorded
		$this->service = $this->servicesService->updateService($this->service->getId(), [
			'api_key' => 'test-key',
			'stt_extra_params' => '{"timestamp_granularities":["word"]}',
		]);

		$file = $this->createMock(File::class);
		$this->audioTranscodingService->method('prepareForTranscription')->willReturn($this->fakeAudioChunks());
		$this->captureMultipart($this->jsonResponse([
			'text' => 'Hello',
			'words' => [['word' => 'Hello', 'start' => 0.0, 'end' => 0.4]],
			'duration' => 12.6,
		]));

		$result = $this->openAiApiService->transcribeFile(self::TEST_USER1, $this->service, $file);

		$this->assertSame('Hello', $result);
		$this->assertSame(13, $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TRANSCRIPTION));
		$this->assertContains('timestamp_granularities[]', $this->multipartPartNames());

		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testSubtitleRequestDropsTimestampGranularities(): void {
		// OpenAI rejects timestamp_granularities unless the response format is
		// verbose_json, so it must not be sent on subtitle (srt/vtt) requests
		$this->service = $this->servicesService->updateService($this->service->getId(), [
			'api_key' => 'test-key',
			'stt_extra_params' => '{"timestamp_granularities":["word","segment"]}',
		]);

		$file = $this->createMock(File::class);
		$this->audioTranscodingService->method('prepareForTranscription')->willReturn($this->fakeAudioChunks());

		$response = $this->createMock(\OCP\Http\Client\IResponse::class);
		$response->method('getBody')->willReturn("1\n00:00:01,000 --> 00:00:04,000\nHello\n");
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getHeader')->with('Content-Type')->willReturn('text/plain');
		$this->captureMultipart($response);

		$this->openAiApiService->transcribeFile(self::TEST_USER1, $this->service, $file, responseFormat: 'srt');

		foreach ($this->multipartPartNames() as $name) {
			$this->assertStringNotContainsString('timestamp_granularities', $name);
		}

		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testImageEditExtraParamsCannotShadowTheImageUpload(): void {
		// "image" is reserved as "image[]" for the upload: a scalar extra of
		// that name must not add a text field next to the file parts
		$this->service = $this->servicesService->updateService($this->service->getId(), [
			'api_key' => 'test-key',
			'image_edit_extra_params' => '{"image":"https://example.com/ref.png","background":"transparent"}',
		]);

		$this->captureMultipart($this->jsonResponse(['data' => [['url' => 'https://example.com/out.png']]]));

		$this->openAiApiService->requestImageEdit(
			self::TEST_USER1,
			$this->service,
			'make it brighter',
			[['content' => 'PNGDATA', 'mimeType' => 'image/png']],
			Application::DEFAULT_IMAGE_MODEL_ID,
		);

		$names = $this->multipartPartNames();
		$this->assertContains('image[]', $names);
		$this->assertNotContains('image', $names);
		$this->assertContains('background', $names);
	}

	public function testBracketedListNamesAreNotDoubled(): void {
		// the API reference writes list fields as "name[]"; typing them that
		// way must not produce "name[][]"
		$this->service = $this->servicesService->updateService($this->service->getId(), [
			'api_key' => 'test-key',
			'stt_extra_params' => '{"timestamp_granularities[]":["word","segment"]}',
		]);

		$file = $this->createMock(File::class);
		$this->audioTranscodingService->method('prepareForTranscription')->willReturn($this->fakeAudioChunks());
		$this->captureMultipart($this->jsonResponse([
			'text' => 'Hello',
			'segments' => [['end' => 4.0]],
		]));

		$this->openAiApiService->transcribeFile(self::TEST_USER1, $this->service, $file);

		$names = $this->multipartPartNames();
		$this->assertContains('timestamp_granularities[]', $names);
		$this->assertNotContains('timestamp_granularities[][]', $names);
		$this->assertNotContains('timestamp_granularities', $names);

		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testBracketedScalarNameKeepsItsSuffix(): void {
		// a scalar value typed under a list-style name still goes out with the
		// "[]" the admin declared — some APIs expect it even for one value
		$this->service = $this->servicesService->updateService($this->service->getId(), [
			'api_key' => 'test-key',
			'stt_extra_params' => '{"timestamp_granularities[]":"word"}',
		]);

		$file = $this->createMock(File::class);
		$this->audioTranscodingService->method('prepareForTranscription')->willReturn($this->fakeAudioChunks());
		$this->captureMultipart($this->jsonResponse([
			'text' => 'Hello',
			'segments' => [['end' => 4.0]],
		]));

		$this->openAiApiService->transcribeFile(self::TEST_USER1, $this->service, $file);

		$names = $this->multipartPartNames();
		$this->assertContains('timestamp_granularities[]', $names);
		$this->assertNotContains('timestamp_granularities', $names);

		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

}
