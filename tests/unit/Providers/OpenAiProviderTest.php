<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 *
 * This unit test is designed to test the functionality of all providers
 * exposed by the app. It does not test the
 * actual openAI/LocalAI api calls, but rather mocks them.
 */

namespace OCA\OpenAi\Tests\Unit\Provider;

use OCA\OpenAi\AppInfo\Application;
use OCA\OpenAi\Db\QuotaUsageMapper;
use OCA\OpenAi\Service\ChunkService;
use OCA\OpenAi\Service\ContentChunkParserService;
use OCA\OpenAi\Service\OpenAiAPIService;
use OCA\OpenAi\Service\OpenAiFileService;
use OCA\OpenAi\Service\OpenAiSettingsService;
use OCA\OpenAi\Service\QuotaRuleService;
use OCA\OpenAi\Service\ServiceConfig;
use OCA\OpenAi\Service\ServicesService;
use OCA\OpenAi\Service\StreamingService;
use OCA\OpenAi\Service\TranslateService;
use OCA\OpenAi\Service\WatermarkingService;
use OCA\OpenAi\TaskProcessing\AudioToAudioTranslateProvider;
use OCA\OpenAi\TaskProcessing\ChangeToneProvider;
use OCA\OpenAi\TaskProcessing\EmojiProvider;
use OCA\OpenAi\TaskProcessing\HeadlineProvider;
use OCA\OpenAi\TaskProcessing\ImageToImageProvider;
use OCA\OpenAi\TaskProcessing\MultimodalChatWithToolsProvider;
use OCA\OpenAi\TaskProcessing\ProofreadProvider;
use OCA\OpenAi\TaskProcessing\ReformatParagraphsProvider;
use OCA\OpenAi\TaskProcessing\SummaryProvider;
use OCA\OpenAi\TaskProcessing\TextToImageProvider;
use OCA\OpenAi\TaskProcessing\TextToSpeechProvider;
use OCA\OpenAi\TaskProcessing\TextToTextProvider;
use OCA\OpenAi\TaskProcessing\TranslateProvider;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\FileShaped;
use OCP\TaskProcessing\SynchronousProviderOptions;
use OCP\TaskProcessing\TaskTypes\TextToTextReformatParagraphs;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;
use Test\Util\User\Dummy;

#[Group('DB')]
class OpenAiProviderTest extends TestCase {
	public const APP_NAME = 'integration_openai';
	public const TEST_USER1 = 'testuser';
	public const OPENAI_API_BASE = 'https://api.openai.com/v1/';
	public const AUTHORIZATION_HEADER = 'Bearer This is a PHPUnit test API key';
	public const TEXT_MODEL = Application::DEFAULT_COMPLETION_MODEL_ID;
	public const IMAGE_MODEL = Application::DEFAULT_IMAGE_MODEL_ID;
	public const STT_MODEL = Application::DEFAULT_TRANSCRIPTION_MODEL_ID;
	public const TTS_MODEL = Application::DEFAULT_SPEECH_MODEL_ID;

	private OpenAiAPIService $openAiApiService;
	private OpenAiSettingsService $openAiSettingsService;
	private ServicesService $servicesService;
	/** The service all providers of this test belong to */
	private ServiceConfig $service;
	private ChunkService $chunkService;
	private StreamingService $streamingService;
	private ContentChunkParserService $contentChunkParserService;
	private TranslateService $translateService;
	/**
	 * @var MockObject|IClient
	 */
	private $iClient;
	/**
	 * @var MockObject|\OCP\Files\IRootFolder
	 */
	private $rootFolder;
	private QuotaUsageMapper $quotaUsageMapper;
	/**
	 * @var MockObject|\OCP\Notification\IManager
	 */
	private $notificationManager;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$backend = new Dummy();
		$backend->createUser(self::TEST_USER1, self::TEST_USER1);
		\OCP\Server::get(\OCP\IUserManager::class)->registerBackend($backend);
	}

	protected function setUp(): void {
		parent::setUp();

		$this->loginAsUser(self::TEST_USER1);

		$this->openAiSettingsService = \OCP\Server::get(OpenAiSettingsService::class);

		$this->chunkService = \OCP\Server::get(ChunkService::class);
		$this->contentChunkParserService = new ContentChunkParserService();
		$this->streamingService = new StreamingService(
			$this->createMock(\OCP\IL10N::class),
			$this->contentChunkParserService,
		);

		$this->quotaUsageMapper = \OCP\Server::get(QuotaUsageMapper::class);

		// We'll hijack the client service and subsequently iClient to return a mock response from the OpenAI API
		$clientService = $this->createMock(IClientService::class);
		$this->iClient = $this->createMock(IClient::class);
		$clientService->method('newClient')->willReturn($this->iClient);

		$this->servicesService = \OCP\Server::get(ServicesService::class);
		// the OpenAI API, exposing one model per modality
		$this->service = $this->servicesService->addService([
			'text_models' => [self::TEXT_MODEL],
			'image_models' => [self::IMAGE_MODEL],
			'stt_models' => [self::STT_MODEL],
			'tts_models' => [self::TTS_MODEL],
			'multimodal_image_enabled' => true,
		]);

		$this->rootFolder = $this->createMock(\OCP\Files\IRootFolder::class);

		// without ffmpeg, so that the audio is uploaded as it is whatever the test machine has installed
		$binaryFinder = $this->createMock(\OCP\IBinaryFinder::class);
		$binaryFinder->method('findBinaryPath')->willReturn(false);
		$config = $this->createMock(\OCP\IConfig::class);
		$config->method('getSystemValueString')->willReturn('');
		$audioTranscodingService = new \OCA\OpenAi\Service\AudioTranscodingService(
			$binaryFinder, $config, \OCP\Server::get(\OCP\ITempManager::class),
			$this->createMock(\OCP\IL10N::class), $this->createMock(\Psr\Log\LoggerInterface::class),
			$this->createMock(\OCP\IAppConfig::class),
		);
		$this->openAiApiService = new OpenAiAPIService(
			\OCP\Server::get(\Psr\Log\LoggerInterface::class),
			$this->createMock(\OCP\IL10N::class),
			\OCP\Server::get(IAppConfig::class),
			\OCP\Server::get(ICacheFactory::class),
			\OCP\Server::get(QuotaUsageMapper::class),
			$this->openAiSettingsService,
			$this->streamingService,
			$this->contentChunkParserService,
			new OpenAiFileService(
				$this->createMock(\OCP\IL10N::class),
				$this->rootFolder,
				$this->createMock(\OCP\TaskProcessing\IManager::class),
				$this->createMock(\Psr\Log\LoggerInterface::class),
			),
			$this->notificationManager = $this->createMock(\OCP\Notification\IManager::class),
			\OCP\Server::get(QuotaRuleService::class),
			$this->servicesService,
			$audioTranscodingService,
			$clientService,
			true,
		);

		$this->translateService = new TranslateService(
			\OCP\Server::get(\Psr\Log\LoggerInterface::class),
			$this->openAiApiService,
			$this->chunkService,
			\OCP\Server::get(ICacheFactory::class),
		);

		// the user's own API key is used for the requests of this service
		$this->servicesService->setUserCredentials(self::TEST_USER1, $this->service->getId(), [
			'api_key' => 'This is a PHPUnit test API key',
		]);
	}

	/**
	 * IRootFolder::getUserFolder() returns IUserFolder (introduced in Nextcloud 36)
	 * but Folder on older server versions, so mock the one available.
	 */
	private function createUserFolderMock(): \OCP\Files\Folder {
		$class = interface_exists(\OCP\Files\IUserFolder::class)
			? \OCP\Files\IUserFolder::class
			: \OCP\Files\Folder::class;
		return $this->createMock($class);
	}

	protected function tearDown(): void {
		// quota usage accumulates across tests of this class: a test that
		// fails before its own cleanup would otherwise poison the next run
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
		$this->servicesService->setUserCredentials(self::TEST_USER1, $this->service->getId(), [
			'api_key' => '',
			'basic_user' => '',
			'basic_password' => '',
		]);
		$this->servicesService->deleteService($this->service->getId());
		parent::tearDown();
	}

	public static function tearDownAfterClass(): void {
		// Delete quota usage for test user
		$quotaUsageMapper = \OCP\Server::get(QuotaUsageMapper::class);
		try {
			$quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
		} catch (\OCP\Db\Exception|\RuntimeException|\Exception|\Throwable $e) {
			// Ignore
		}

		$backend = new \Test\Util\User\Dummy();
		$backend->deleteUser(self::TEST_USER1);
		\OCP\Server::get(\OCP\IUserManager::class)->removeBackend($backend);

		parent::tearDownAfterClass();
	}

	public function testFreePromptProvider(): void {
		$freePromptProvider = new TextToTextProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->service,
			self::TEXT_MODEL,
		);

		$prompt = 'This is a test prompt';

		$response = '{
			"id": "chatcmpl-123",
			"object": "chat.completion",
			"created": 1677652288,
			"model": "gpt-3.5-turbo-0613",
			"system_fingerprint": "fp_44709d6fcb",
			"choices": [
			  {
				"index": 0,
				"message": {
				  "role": "assistant",
				  "content": "This is a test response."
				},
				"finish_reason": "stop"
			  }
			],
			"usage": {
			  "prompt_tokens": 9,
			  "completion_tokens": 12,
			  "total_tokens": 21
			}
		  }';

		$url = self::OPENAI_API_BASE . 'chat/completions';
		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [['role' => 'user', 'content' => $prompt]],
			'stream' => false,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $freePromptProvider->process(self::TEST_USER1, ['input' => $prompt], fn () => true, new SynchronousProviderOptions(preferStreaming: false));
		$this->assertEquals('This is a test response.', $result['output']);

		// Check that token usage is logged properly
		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TEXT);
		$this->assertEquals(21, $usage);
		// Clear quota usage
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testCreateStreamedChatCompletionReturnsStructuredChatResult(): void {
		$stream = fopen('php://temp', 'r+');
		if ($stream === false) {
			throw new \RuntimeException('Could not open temp stream');
		}

		fwrite($stream, "data: {\"choices\":[{\"index\":0,\"delta\":{\"content\":\"This is \"}}]}\n\n");
		fwrite($stream, "data: {\"choices\":[{\"index\":0,\"delta\":{\"content\":\"a test response.\"},\"finish_reason\":\"stop\"}],\"usage\":{\"total_tokens\":21}}\n\n");
		fwrite($stream, "data: [DONE]\n\n");
		rewind($stream);

		$url = self::OPENAI_API_BASE . 'chat/completions';
		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json', 'Accept' => 'text/event-stream'], 'stream' => true, 'version' => '1.1', 'curl' => [\CURLOPT_HTTP_VERSION => \CURL_HTTP_VERSION_1_1]];
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [['role' => 'user', 'content' => 'This is a test prompt']],
			'stream' => true,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
			'stream_options' => ['include_usage' => true],
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($stream);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->willReturnMap([
			['Content-Type', 'text/event-stream'],
		]);

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$generator = $this->openAiApiService->createStreamedChatCompletion(self::TEST_USER1, $this->service, Application::DEFAULT_MODEL_ID, 'This is a test prompt');
		$chunks = iterator_to_array($generator, false);

		$this->assertSame([
			['kind' => 'content', 'text' => 'This is ', 'index' => 0],
			['kind' => 'content', 'text' => 'a test response.', 'index' => 0],
		], $chunks);
		$this->assertSame([
			'messages' => ['This is a test response.'],
			'reasoning_messages' => [],
			'tool_calls' => [],
			'audio_messages' => [],
			'images' => [],
		], $generator->getReturn());

		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TEXT);
		$this->assertEquals(21, $usage);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testCreateStreamedChatCompletionCanYieldStructuredReasoningChunks(): void {
		$stream = fopen('php://temp', 'r+');
		if ($stream === false) {
			throw new \RuntimeException('Could not open temp stream');
		}

		fwrite($stream, "data: {\"choices\":[{\"index\":0,\"delta\":{\"reasoning_content\":\"Thinking... \"}}]}\n\n");
		fwrite($stream, "data: {\"choices\":[{\"index\":0,\"delta\":{\"content\":\"Answer \"}}]}\n\n");
		fwrite($stream, "data: {\"choices\":[{\"index\":0,\"delta\":{\"reasoning_content\":\"done.\",\"content\":\"ready\"},\"finish_reason\":\"stop\"}],\"usage\":{\"total_tokens\":21}}\n\n");
		fwrite($stream, "data: [DONE]\n\n");
		rewind($stream);

		$url = self::OPENAI_API_BASE . 'chat/completions';
		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json', 'Accept' => 'text/event-stream'], 'stream' => true, 'version' => '1.1', 'curl' => [\CURLOPT_HTTP_VERSION => \CURL_HTTP_VERSION_1_1]];
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [['role' => 'user', 'content' => 'This is a test prompt']],
			'stream' => true,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
			'stream_options' => ['include_usage' => true],
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($stream);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->willReturnMap([
			['Content-Type', 'text/event-stream'],
		]);

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$generator = $this->openAiApiService->createStreamedChatCompletion(
			self::TEST_USER1,
			$this->service,
			Application::DEFAULT_MODEL_ID,
			'This is a test prompt',
		);
		$chunks = iterator_to_array($generator, false);

		$this->assertSame([
			['kind' => 'reasoning_content', 'text' => 'Thinking... ', 'index' => 0],
			['kind' => 'content', 'text' => 'Answer ', 'index' => 0],
			['kind' => 'content', 'text' => 'ready', 'index' => 0],
			['kind' => 'reasoning_content', 'text' => 'done.', 'index' => 0],
		], $chunks);
		$this->assertSame([
			'messages' => ['Answer ready'],
			'reasoning_messages' => ['Thinking... done.'],
			'tool_calls' => [],
			'audio_messages' => [],
			'images' => [],
		], $generator->getReturn());

		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TEXT);
		$this->assertEquals(21, $usage);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	/**
	 * Mistral may stream delta.content as a list of typed chunks instead of a plain string
	 */
	public function testCreateStreamedChatCompletionExtractsMistralTypedTextContent(): void {
		$stream = fopen('php://temp', 'r+');
		if ($stream === false) {
			throw new \RuntimeException('Could not open temp stream');
		}

		$deltas = [
			['role' => 'assistant', 'content' => ''],
			['content' => [['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'The user asks about Amsterdam.']]]]],
			['content' => [['type' => 'text', 'text' => 'Amsterdam was founded around 1000 CE']]],
			['content' => [['type' => 'reference', 'reference_ids' => [1, 3]], ['type' => 'text', 'text' => '. It is worth ']]],
			['content' => 'visiting.'],
		];
		foreach ($deltas as $delta) {
			fwrite($stream, 'data: ' . json_encode(['choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => null]]]) . "\n\n");
		}
		fwrite($stream, 'data: ' . json_encode(['choices' => [['index' => 0, 'delta' => ['content' => ''], 'finish_reason' => 'stop']], 'usage' => ['total_tokens' => 21]]) . "\n\n");
		fwrite($stream, "data: [DONE]\n\n");
		rewind($stream);

		$url = self::OPENAI_API_BASE . 'chat/completions';
		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json', 'Accept' => 'text/event-stream'], 'stream' => true, 'version' => '1.1', 'curl' => [\CURLOPT_HTTP_VERSION => \CURL_HTTP_VERSION_1_1]];
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [['role' => 'user', 'content' => 'Tell me more about Amsterdam']],
			'stream' => true,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
			'stream_options' => ['include_usage' => true],
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($stream);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->willReturnMap([
			['Content-Type', 'text/event-stream'],
		]);

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$generator = $this->openAiApiService->createStreamedChatCompletion(
			self::TEST_USER1,
			$this->service,
			Application::DEFAULT_MODEL_ID,
			'Tell me more about Amsterdam',
		);
		$chunks = iterator_to_array($generator, false);

		$this->assertSame([
			['kind' => 'content', 'text' => 'Amsterdam was founded around 1000 CE', 'index' => 0],
			['kind' => 'content', 'text' => '. It is worth ', 'index' => 0],
			['kind' => 'content', 'text' => 'visiting.', 'index' => 0],
		], $chunks);
		$this->assertSame([
			'messages' => ['Amsterdam was founded around 1000 CE. It is worth visiting.'],
			'reasoning_messages' => [],
			'tool_calls' => [],
			'audio_messages' => [],
			'images' => [],
		], $generator->getReturn());

		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TEXT);
		$this->assertEquals(21, $usage);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testEmojiProvider(): void {
		$emojiProvider = new EmojiProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->service,
			self::TEXT_MODEL,
		);

		$prompt = 'This is a test prompt';

		$response = '{
			"id": "chatcmpl-123",
			"object": "chat.completion",
			"created": 1677652288,
			"model": "gpt-3.5-turbo-0613",
			"system_fingerprint": "fp_44709d6fcb",
			"choices": [
			  {
				"index": 0,
				"message": {
				  "role": "assistant",
				  "content": "This is a test response."
				},
				"finish_reason": "stop"
			  }
			],
			"usage": {
			  "prompt_tokens": 9,
			  "completion_tokens": 12,
			  "total_tokens": 21
			}
		}';

		$url = self::OPENAI_API_BASE . 'chat/completions';

		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$message = 'Give me an emoji for the following text. Output only the emoji without any other characters.' . "\n\n" . $prompt;
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [['role' => 'user', 'content' => $message]],
			'stream' => false,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $emojiProvider->process(self::TEST_USER1, ['input' => $prompt], fn () => true);
		$this->assertEquals('This is a test response.', $result['output']);

		// Check that token usage is logged properly
		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TEXT);
		$this->assertEquals(21, $usage);
		// Clear quota usage
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testHeadlineProvider(): void {
		$headlineProvider = new HeadlineProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->service,
			self::TEXT_MODEL,
		);

		$prompt = 'This is a test prompt';

		$response = '{
			"id": "chatcmpl-123",
			"object": "chat.completion",
			"created": 1677652288,
			"model": "gpt-3.5-turbo-0613",
			"system_fingerprint": "fp_44709d6fcb",
			"choices": [
			  {
				"index": 0,
				"message": {
				  "role": "assistant",
				  "content": "This is a test response."
				},
				"finish_reason": "stop"
			  }
			],
			"usage": {
			  "prompt_tokens": 9,
			  "completion_tokens": 12,
			  "total_tokens": 21
			}
		}';

		$url = self::OPENAI_API_BASE . 'chat/completions';

		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$message = 'Give me the headline of the following text in its original language. Do not output the language. Output only the headline without any quotes or additional punctuation.' . "\n\n" . $prompt;
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [['role' => 'user', 'content' => $message]],
			'stream' => false,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $headlineProvider->process(self::TEST_USER1, ['input' => $prompt], fn () => true);
		$this->assertEquals('This is a test response.', $result['output']);

		// Check that token usage is logged properly
		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TEXT);
		$this->assertEquals(21, $usage);
		// Clear quota usage
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testChangeToneProvider(): void {
		$changeToneProvider = new ChangeToneProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->chunkService,
			$this->service,
			self::TEXT_MODEL,
		);

		$textInput = 'This is a test prompt';
		$toneInput = 'friendlier';

		$response = '{
			"id": "chatcmpl-123",
			"object": "chat.completion",
			"created": 1677652288,
			"model": "gpt-3.5-turbo-0613",
			"system_fingerprint": "fp_44709d6fcb",
			"choices": [
			  {
				"index": 0,
				"message": {
				  "role": "assistant",
				  "content": "This is a test response."
				},
				"finish_reason": "stop"
			  }
			],
			"usage": {
			  "prompt_tokens": 9,
			  "completion_tokens": 12,
			  "total_tokens": 21
			}
		}';

		$url = self::OPENAI_API_BASE . 'chat/completions';

		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$message = "Reformulate the following text in a $toneInput tone in its original language. Output only the reformulation. Here is the text:" . "\n\n" . $textInput . "\n\n" . 'Do not mention the used language in your reformulation. Here is your reformulation in the same language:';
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [['role' => 'user', 'content' => $message]],
			'stream' => false,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $changeToneProvider->process(self::TEST_USER1, ['input' => $textInput, 'tone' => $toneInput ], fn () => true, new SynchronousProviderOptions(preferStreaming: false));
		$this->assertEquals('This is a test response.', $result['output']);

		// Check that token usage is logged properly
		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TEXT);
		$this->assertEquals(21, $usage);
		// Clear quota usage
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testSummaryProvider(): void {
		$summaryProvider = new SummaryProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->chunkService,
			$this->service,
			self::TEXT_MODEL,
		);

		$prompt = 'This is a test prompt';

		$response = '{
            "id": "chatcmpl-123",
            "object": "chat.completion",
            "created": 1677652288,
            "model": "gpt-3.5-turbo-0613",
            "system_fingerprint": "fp_44709d6fcb",
            "choices": [
              {
                "index": 0,
                "message": {
                  "role": "assistant",
                  "content": "This is a test response."
                },
                "finish_reason": "stop"
              }
            ],
            "usage": {
              "prompt_tokens": 9,
              "completion_tokens": 12,
              "total_tokens": 21
            }
        }';

		$url = self::OPENAI_API_BASE . 'chat/completions';

		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [
				['role' => 'system', 'content' => SummaryProvider::DEFAULT_SYSTEM_PROMPT],
				['role' => 'user', 'content' => $prompt],
			],
			'stream' => false,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $summaryProvider->process(self::TEST_USER1, ['input' => $prompt], fn () => true);
		$this->assertEquals('This is a test response.', $result['output']);

		// Check that token usage is logged properly
		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TEXT);
		$this->assertEquals(21, $usage);
		// Clear quota usage
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testSummaryProviderWithAdminSystemPrompt(): void {
		$adminSystemPrompt = 'You are a helpful assistant that summarizes text in Polish.';
		$service = $this->service->with(['system_prompt_summary' => $adminSystemPrompt]);

		$summaryProvider = new SummaryProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->chunkService,
			$service,
			self::TEXT_MODEL,
		);

		$prompt = 'This is a test prompt';

		$response = '{
            "id": "chatcmpl-123",
            "object": "chat.completion",
            "created": 1677652288,
            "model": "gpt-3.5-turbo-0613",
            "system_fingerprint": "fp_44709d6fcb",
            "choices": [
              {
                "index": 0,
                "message": {
                  "role": "assistant",
                  "content": "This is a test response."
                },
                "finish_reason": "stop"
              }
            ],
            "usage": {
              "prompt_tokens": 9,
              "completion_tokens": 12,
              "total_tokens": 21
            }
        }';

		$url = self::OPENAI_API_BASE . 'chat/completions';

		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [
				['role' => 'system', 'content' => $adminSystemPrompt . ' '],
				['role' => 'user', 'content' => $prompt],
			],
			'stream' => false,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $summaryProvider->process(self::TEST_USER1, ['input' => $prompt], fn () => true);
		$this->assertEquals('This is a test response.', $result['output']);

		// Check that token usage is logged properly
		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TEXT);
		$this->assertEquals(21, $usage);
		// Clear quota usage
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testProofreadProvider(): void {
		$proofreadProvider = new ProofreadProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->chunkService,
			$this->service,
			self::TEXT_MODEL,
		);

		$prompt = 'This is a test prompt';

		$response = '{
            "id": "chatcmpl-123",
            "object": "chat.completion",
            "created": 1677652288,
            "model": "gpt-3.5-turbo-0613",
            "system_fingerprint": "fp_44709d6fcb",
            "choices": [
              {
                "index": 0,
                "message": {
                  "role": "assistant",
                  "content": "This is a test response."
                },
                "finish_reason": "stop"
              }
            ],
            "usage": {
              "prompt_tokens": 9,
              "completion_tokens": 12,
              "total_tokens": 21
            }
        }';

		$url = self::OPENAI_API_BASE . 'chat/completions';

		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$systemPrompt = 'Proofread the following text. List all spelling and grammar mistakes and list how to correct them. Output only the list.';
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [
				['role' => 'system', 'content' => $systemPrompt],
				['role' => 'user', 'content' => $prompt],
			],
			'stream' => false,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $proofreadProvider->process(self::TEST_USER1, ['input' => $prompt], fn () => true);
		$this->assertEquals('This is a test response.', $result['output']);

		// Check that token usage is logged properly
		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TEXT);
		$this->assertEquals(21, $usage);
		// Clear quota usage
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTranslationProvider(): void {
		$translationProvider = new TranslateProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->translateService,
			$this->service,
			self::TEXT_MODEL,
		);

		$inputText = 'This is a test prompt';
		$fromLang = 'Swedish';
		$toLang = 'English';
		$aiContent = ['translation' => 'This is a test response.'];

		$response = '{
			"id": "chatcmpl-123",
			"object": "chat.completion",
			"created": 1677652288,
			"model": "gpt-4.1-mini",
			"system_fingerprint": "fp_44709d6fcb",
			"choices": [
				{
					"index": 0,
					"message": {
						"role": "assistant",
						"content": ' . json_encode(json_encode($aiContent)) . '
					},
					"finish_reason": "stop"
				}
			],
			"usage": {
				"prompt_tokens": 9,
				"completion_tokens": 12,
				"total_tokens": 21
			}
		}';

		$url = self::OPENAI_API_BASE . 'chat/completions';
		$prompt = 'Translate the following text from ' . $fromLang . ' to ' . $toLang . ': ' . PHP_EOL . PHP_EOL . $inputText;

		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [
				['role' => 'system', 'content' => TranslateService::SYSTEM_PROMPT],
				['role' => 'user', 'content' => $prompt],
			],
			'stream' => false,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
			...TranslateService::JSON_RESPONSE_FORMAT,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$this->iClient->expects($this->once())->method('post')->with(
			$this->equalTo($url),
			$this->callback(function ($revdOptions) use ($options) {
				$body = json_decode($revdOptions['body'], true);
				$expectedBody = json_decode($options['body'], true);
				$this->assertEquals($expectedBody, $body);
				return true;
			}),
		)->willReturn($iResponse);

		$result = $translationProvider->process(self::TEST_USER1, ['input' => $inputText, 'origin_language' => $fromLang, 'target_language' => $toLang], fn () => true, new SynchronousProviderOptions(preferStreaming: false));
		$this->assertEquals(['output' => $aiContent['translation']], $result);

		// Check that token usage is logged properly
		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TEXT);
		$this->assertEquals(21, $usage);
		// Clear quota usage
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTranslationProviderWithAdminSystemPrompt(): void {
		$adminSystemPrompt = 'This is an admin system prompt for translation.';
		$service = $this->service->with(['system_prompt_translate' => $adminSystemPrompt]);

		$translationProvider = new TranslateProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->translateService,
			$service,
			self::TEXT_MODEL,
		);

		$inputText = 'This is a test prompt';
		$fromLang = 'English';
		$toLang = 'Polish';
		$aiContent = ['translation' => 'This is a test response.'];

		$response = '{
			"id": "chatcmpl-123",
			"object": "chat.completion",
			"created": 1677652288,
			"model": "gpt-4.1-mini",
			"system_fingerprint": "fp_44709d6fcb",
			"choices": [
				{
					"index": 0,
					"message": {
						"role": "assistant",
						"content": ' . json_encode(json_encode($aiContent)) . '
					},
					"finish_reason": "stop"
				}
			],
			"usage": {
				"prompt_tokens": 9,
				"completion_tokens": 12,
				"total_tokens": 21
			}
		}';

		$url = self::OPENAI_API_BASE . 'chat/completions';
		$prompt = 'Translate the following text from ' . $fromLang . ' to ' . $toLang . ': ' . PHP_EOL . PHP_EOL . $inputText;

		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [
				['role' => 'system', 'content' => TranslateService::SYSTEM_PROMPT . PHP_EOL . $adminSystemPrompt],
				['role' => 'user', 'content' => $prompt],
			],
			'stream' => false,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
			...TranslateService::JSON_RESPONSE_FORMAT,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$this->iClient->expects($this->once())->method('post')->with(
			$this->equalTo($url),
			$this->callback(function ($revdOptions) use ($options) {
				$body = json_decode($revdOptions['body'], true);
				$expectedBody = json_decode($options['body'], true);
				$this->assertEquals($expectedBody, $body);
				return true;
			}),
		)->willReturn($iResponse);

		$result = $translationProvider->process(self::TEST_USER1, ['input' => $inputText, 'origin_language' => $fromLang, 'target_language' => $toLang], fn () => true, new SynchronousProviderOptions(preferStreaming: false));
		$this->assertEquals(['output' => $aiContent['translation']], $result);

		// Check that token usage is logged properly
		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TEXT);
		$this->assertEquals(21, $usage);
		// Clear quota usage
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testAudioToAudioTranslateProvider(): void {
		$l10n = $this->createMock(\OCP\IL10N::class);
		$l10n->method('t')->willReturnCallback(fn ($text) => $text);

		$l10nFactory = $this->createMock(\OCP\L10N\IFactory::class);
		$l10nFactory->method('getUserLanguage')->willReturn('en');
		$l10nFactory->method('get')->willReturn($l10n);

		$userManager = \OCP\Server::get(\OCP\IUserManager::class);

		$audioToAudioTranslateProvider = new AudioToAudioTranslateProvider(
			$this->openAiApiService,
			$this->translateService,
			\OCP\Server::get(WatermarkingService::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$l10nFactory,
			$l10n,
			$userManager,
			$this->service,
			self::STT_MODEL,
			self::TEXT_MODEL,
			self::TTS_MODEL,
		);

		$inputSpeech = file_get_contents(__DIR__ . '/../../res/speech.mp3');
		if (!$inputSpeech) {
			throw new \RuntimeException('Could not read test resource `speech.mp3`');
		}

		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('getMimeType')->willReturn('audio/mpeg');
		$file->method('getSize')->willReturn(strlen($inputSpeech));
		$file->method('getName')->willReturn('speech.mp3');
		$file->method('getContent')->willReturn($inputSpeech);
		$file->method('fopen')->willReturnCallback(static function () use ($inputSpeech) {
			$stream = fopen('php://memory', 'r+');
			fwrite($stream, $inputSpeech);
			rewind($stream);
			return $stream;
		});

		$transcribedText = 'Hello world';
		$translatedText = 'Bonjour le monde';
		$fromLang = 'en';
		$toLang = 'fr';

		$sttResponse = json_encode(['text' => $transcribedText]);
		$translationAiContent = ['translation' => $translatedText];
		$translationResponse = '{
			"id": "chatcmpl-123",
			"object": "chat.completion",
			"created": 1677652288,
			"model": "gpt-4.1-mini",
			"choices": [{
				"index": 0,
				"message": {
					"role": "assistant",
					"content": ' . json_encode(json_encode($translationAiContent)) . '
				},
				"finish_reason": "stop"
			}],
			"usage": {
				"prompt_tokens": 9,
				"completion_tokens": 12,
				"total_tokens": 21
			}
		}';
		$ttsResponse = $inputSpeech;

		$sttUrl = self::OPENAI_API_BASE . 'audio/transcriptions';
		$translationUrl = self::OPENAI_API_BASE . 'chat/completions';
		$ttsUrl = self::OPENAI_API_BASE . 'audio/speech';

		$sttMockResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$sttMockResponse->method('getBody')->willReturn($sttResponse);
		$sttMockResponse->method('getStatusCode')->willReturn(200);
		$sttMockResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$translationMockResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$translationMockResponse->method('getBody')->willReturn($translationResponse);
		$translationMockResponse->method('getStatusCode')->willReturn(200);
		$translationMockResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$ttsMockResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$ttsMockResponse->method('getBody')->willReturn($ttsResponse);
		$ttsMockResponse->method('getStatusCode')->willReturn(200);
		$ttsMockResponse->method('getHeader')->with('Content-Type')->willReturn('audio/mpeg');

		$this->iClient->expects($this->exactly(3))
			->method('post')
			->willReturnCallback(function ($url, $options) use ($sttUrl, $translationUrl, $ttsUrl, $sttMockResponse, $translationMockResponse, $ttsMockResponse) {
				if ($url === $sttUrl) {
					return $sttMockResponse;
				} elseif ($url === $translationUrl) {
					return $translationMockResponse;
				} elseif ($url === $ttsUrl) {
					return $ttsMockResponse;
				}
				throw new \RuntimeException('Unexpected URL: ' . $url);
			});

		$result = $audioToAudioTranslateProvider->process(
			self::TEST_USER1,
			[
				'input' => $file,
				'origin_language' => $fromLang,
				'target_language' => $toLang,
			],
			fn () => true,
			new SynchronousProviderOptions(includeWatermarks: false, preferStreaming: false),
		);

		$this->assertArrayHasKey('text_input', $result);
		$this->assertArrayHasKey('text_output', $result);
		$this->assertArrayHasKey('audio_output', $result);
		$this->assertEquals($transcribedText, $result['text_input']);
		$this->assertEquals($translatedText, $result['text_output']);
		$this->assertInstanceOf(FileShaped::class, $result['audio_output']);
		$this->assertEquals($ttsResponse, $result['audio_output']->getData());
		$this->assertSame('mp3', $result['audio_output']->getExtension());

		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTextToSpeechProvider(): void {
		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			\OCP\Server::get(WatermarkingService::class),
			new ChunkService(),
			$this->service,
			self::TTS_MODEL,
		);

		$l10n->method('t')->willReturn('This was generated using Artificial Intelligence.');

		$inputText = 'This is a test prompt';

		$response = file_get_contents(__DIR__ . '/../../res/speech.mp3');

		if (!$response) {
			throw new \RuntimeException('Could not read test resourcce `speech.mp3`');
		}

		$url = self::OPENAI_API_BASE . 'audio/speech';

		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$options['body'] = json_encode([
			'input' => $inputText . "\n\n" . 'This was generated using Artificial Intelligence.',
			'voice' => Application::DEFAULT_SPEECH_VOICE,
			'model' => Application::DEFAULT_SPEECH_MODEL_ID,
			'response_format' => 'mp3',
			'speed' => 1,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);
		$this->assertArrayHasKey('speech', $result);
		$this->assertInstanceOf(FileShaped::class, $result['speech']);
		$this->assertSame('mp3', $result['speech']->getExtension());

		// Check that token usage is logged properly (should be 21 characters)
		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_SPEECH);
		$this->assertEquals(72, $usage);
		// Clear quota usage
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTextToSpeechProviderChunksLongInput(): void {
		$watermarkingService = $this->createMock(WatermarkingService::class);
		$watermarkingService->method('markAudio')->willReturnArgument(0);
		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$watermarkingService,
			new ChunkService(),
			$this->service,
			self::TTS_MODEL,
		);

		$watermarkSentence = 'This was generated using Artificial Intelligence.';
		$l10n->method('t')->willReturn($watermarkSentence);

		// 190 x 25 bytes = 4750 bytes of sentence-structured input
		$inputText = str_repeat('This is a test sentence. ', 190);

		$requests = [];
		$callIndex = 0;
		$this->iClient->method('post')->willReturnCallback(function ($url, $options) use (&$requests, &$callIndex) {
			$requests[] = $options;
			$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
			$iResponse->method('getBody')->willReturn("\xFF\xFB" . 'audio-bytes-' . $callIndex);
			$iResponse->method('getStatusCode')->willReturn(200);
			$callIndex++;
			return $iResponse;
		});

		$result = $TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);

		$this->assertCount(2, $requests, 'The long input must be synthesized in several requests');

		$chunkInputs = array_map(
			static fn (array $options) => json_decode($options['body'], true)['input'],
			$requests,
		);
		foreach ($chunkInputs as $chunkInput) {
			$this->assertLessThanOrEqual(4096, strlen($chunkInput), 'Every chunk fits within the input limit');
		}

		// the split is lossless and the watermark sentence is appended once, at the very end
		$fullInput = $inputText . "\n\n" . $watermarkSentence;
		$this->assertSame($fullInput, implode('', $chunkInputs));

		// chunks are cut at sentence boundaries so the concatenated audio pauses stay natural
		$this->assertStringEndsWith('.', $chunkInputs[0]);

		// the audio parts are concatenated in request order
		$this->assertSame("\xFF\xFB" . 'audio-bytes-0' . "\xFF\xFB" . 'audio-bytes-1', $result['speech']->getData());

		// quota usage covers the whole input exactly once
		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_SPEECH);
		$this->assertEquals(strlen($fullInput), $usage);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTextToSpeechProviderHonorsTheConfiguredInputLimit(): void {
		$service = $this->servicesService->addService(['tts_input_limit' => 150]);
		$this->servicesService->setUserCredentials(self::TEST_USER1, $service->getId(), [
			'api_key' => 'This is a PHPUnit test API key',
		]);
		try {
			$watermarkingService = $this->createMock(WatermarkingService::class);
			$watermarkingService->method('markAudio')->willReturnArgument(0);
			$TTSProvider = new TextToSpeechProvider(
				$this->openAiApiService,
				$l10n = $this->createMock(\OCP\IL10N::class),
				$this->createMock(\Psr\Log\LoggerInterface::class),
				$watermarkingService,
				new ChunkService(),
				$service,
				self::TTS_MODEL,
			);
			$l10n->method('t')->willReturn('This was generated using Artificial Intelligence.');

			// ~440 bytes of sentence-structured input under a 150-byte limit
			$inputText = str_repeat('A test sentence. ', 26);

			$requests = [];
			$callIndex = 0;
			$this->iClient->method('post')->willReturnCallback(function ($url, $options) use (&$requests, &$callIndex) {
				$requests[] = $options;
				$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
				$iResponse->method('getBody')->willReturn("\xFF\xFB" . 'audio-' . $callIndex);
				$iResponse->method('getStatusCode')->willReturn(200);
				$callIndex++;
				return $iResponse;
			});

			$result = $TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);

			$this->assertGreaterThan(1, count($requests), 'A configured limit splits the input');
			$chunkInputs = array_map(
				static fn (array $options) => json_decode($options['body'], true)['input'],
				$requests,
			);
			foreach ($chunkInputs as $chunkInput) {
				$this->assertLessThanOrEqual(150, strlen($chunkInput), 'Every chunk fits within the configured limit');
			}
			$this->assertSame($inputText . "\n\n" . 'This was generated using Artificial Intelligence.', implode('', $chunkInputs));
		} finally {
			$this->servicesService->deleteService($service->getId());
			$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
		}
	}

	public function testTextToSpeechProviderWithoutInputLimitSendsOneRequest(): void {
		$service = $this->servicesService->addService(['tts_input_limit' => 0]);
		$this->servicesService->setUserCredentials(self::TEST_USER1, $service->getId(), [
			'api_key' => 'This is a PHPUnit test API key',
		]);
		try {
			$watermarkingService = $this->createMock(WatermarkingService::class);
			$watermarkingService->method('markAudio')->willReturnArgument(0);
			$TTSProvider = new TextToSpeechProvider(
				$this->openAiApiService,
				$l10n = $this->createMock(\OCP\IL10N::class),
				$this->createMock(\Psr\Log\LoggerInterface::class),
				$watermarkingService,
				new ChunkService(),
				$service,
				self::TTS_MODEL,
			);
			$l10n->method('t')->willReturn('This was generated using Artificial Intelligence.');

			// longer than OpenAI's 4096, but this service declares no limit
			$inputText = str_repeat('A test sentence. ', 300);

			$requests = [];
			$this->iClient->method('post')->willReturnCallback(function ($url, $options) use (&$requests) {
				$requests[] = $options;
				$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
				$iResponse->method('getBody')->willReturn('audio-bytes');
				$iResponse->method('getStatusCode')->willReturn(200);
				return $iResponse;
			});

			$result = $TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);

			$this->assertCount(1, $requests, 'A service without a limit gets the whole input in one request');
			$this->assertSame(
				$inputText . "\n\n" . 'This was generated using Artificial Intelligence.',
				json_decode($requests[0]['body'], true)['input'],
			);
			$this->assertSame('audio-bytes', $result['speech']->getData());
		} finally {
			$this->servicesService->deleteService($service->getId());
			$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
		}
	}

	public function testTextToSpeechProviderStripsTagsAtChunkJoins(): void {
		$watermarkingService = $this->createMock(WatermarkingService::class);
		$watermarkingService->method('markAudio')->willReturnArgument(0);
		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$watermarkingService,
			new ChunkService(),
			$this->service,
			self::TTS_MODEL,
		);

		$watermarkSentence = 'This was generated using Artificial Intelligence.';
		$l10n->method('t')->willReturn($watermarkSentence);

		// 190 x 25 bytes = 4750 bytes of sentence-structured input
		$inputText = str_repeat('This is a test sentence. ', 190);

		// a leading ID3v2 tag with a 20-byte payload, as encoders typically write
		$makeId3v2 = static fn (): string => "ID3\x04\x00\x00\x00\x00\x00\x14" . str_repeat('T', 20);
		// a trailing 128-byte ID3v1 tag
		$makeId3v1 = static fn (): string => 'TAG' . str_repeat(' ', 125);

		$callIndex = 0;
		$this->iClient->method('post')->willReturnCallback(function ($url, $options) use (&$callIndex, $makeId3v2, $makeId3v1) {
			$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
			$iResponse->method('getBody')->willReturn($makeId3v2() . "\xFF\xFB" . 'audio-bytes-' . $callIndex . $makeId3v1());
			$iResponse->method('getStatusCode')->willReturn(200);
			$callIndex++;
			return $iResponse;
		});

		$result = $TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);

		// the first part keeps its leading tag, every later tag is stripped so
		// no metadata ends up in the middle of the concatenated stream
		$expected = $makeId3v2() . "\xFF\xFB" . 'audio-bytes-0' . "\xFF\xFB" . 'audio-bytes-1' . $makeId3v1();
		$this->assertSame($expected, $result['speech']->getData());

		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTextToSpeechProviderPreventsPartialQuotaConsumption(): void {
		// a service whose speech quota cannot fit the whole input
		$limitedService = $this->servicesService->addService([
			'url' => self::OPENAI_API_BASE,
			'api_key' => '123456',
			'name' => 'limited-quota-service',
			'tts_models' => [self::TTS_MODEL],
			'quotas' => [Application::QUOTA_TYPE_SPEECH => 4000],
		]);

		$watermarkingService = $this->createMock(WatermarkingService::class);
		$watermarkingService->method('markAudio')->willReturnArgument(0);
		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$watermarkingService,
			new ChunkService(),
			$limitedService,
			self::TTS_MODEL,
		);

		$l10n->method('t')->willReturnArgument(0);

		// 190 x 25 bytes = 4750 bytes of sentence-structured input, over the quota
		$inputText = str_repeat('This is a test sentence. ', 190);

		$this->iClient->expects($this->never())->method('post');
		// the user still has quota left, so no exhaustion notification may go out
		$this->notificationManager->expects($this->never())->method('createNotification');

		try {
			try {
				$TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);
				$this->fail('A synthesis that cannot fit in the quota must not start');
			} catch (\OCP\TaskProcessing\Exception\UserFacingProcessingException $e) {
				$this->assertStringContainsString('quota', (string)$e->getUserFacingMessage());
			}

			// no chunk was synthesized, so nothing was consumed
			$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_SPEECH);
			$this->assertEquals(0, $usage);
		} finally {
			$this->servicesService->deleteService($limitedService->getId());
		}
	}

	public function testTextToSpeechProviderPreflightsQuotaWithoutInputLimit(): void {
		// a service without an input limit still cannot overrun the speech quota
		$limitedService = $this->servicesService->addService([
			'url' => self::OPENAI_API_BASE,
			'api_key' => '123456',
			'name' => 'unlimited-quota-service',
			'tts_models' => [self::TTS_MODEL],
			'tts_input_limit' => 0,
			'quotas' => [Application::QUOTA_TYPE_SPEECH => 4000],
		]);

		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$this->createMock(WatermarkingService::class),
			new ChunkService(),
			$limitedService,
			self::TTS_MODEL,
		);

		$l10n->method('t')->willReturnArgument(0);

		// 4750 bytes sent in a single request, over the 4000-character quota
		$inputText = str_repeat('This is a test sentence. ', 190);

		$this->iClient->expects($this->never())->method('post');
		$this->notificationManager->expects($this->never())->method('createNotification');

		try {
			try {
				$TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);
				$this->fail('A synthesis that cannot fit in the quota must not start');
			} catch (\OCP\TaskProcessing\Exception\UserFacingProcessingException $e) {
				$this->assertStringContainsString('quota', (string)$e->getUserFacingMessage());
			}

			$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_SPEECH);
			$this->assertEquals(0, $usage);
		} finally {
			$this->servicesService->deleteService($limitedService->getId());
		}
	}

	public function testTextToSpeechProviderNotifiesWhenQuotaExhausted(): void {
		// a service whose speech quota the user has already fully consumed
		$limitedService = $this->servicesService->addService([
			'url' => self::OPENAI_API_BASE,
			'api_key' => '123456',
			'name' => 'exhausted-quota-service',
			'tts_models' => [self::TTS_MODEL],
			'quotas' => [Application::QUOTA_TYPE_SPEECH => 4000],
		]);
		$this->quotaUsageMapper->createQuotaUsage(self::TEST_USER1, Application::QUOTA_TYPE_SPEECH, 4000, -1, (string)$limitedService->getId());

		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$this->createMock(WatermarkingService::class),
			new ChunkService(),
			$limitedService,
			self::TTS_MODEL,
		);

		$l10n->method('t')->willReturnArgument(0);

		$this->iClient->expects($this->never())->method('post');
		// the exhaustion must surface as a notification even for the shortest
		// input: silencing it would leave the user without any feedback
		$this->notificationManager->expects($this->once())->method('createNotification');

		try {
			try {
				$TTSProvider->process(self::TEST_USER1, ['input' => 'Hi.'], fn () => true);
				$this->fail('An exhausted quota must reject the synthesis');
			} catch (\OCP\TaskProcessing\Exception\UserFacingProcessingException $e) {
				// nothing is left, so the message must say the quota is exceeded
				// rather than blame the input length
				$this->assertSame('Speech generation quota exceeded', (string)$e->getUserFacingMessage());
			}
		} finally {
			$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
			$this->servicesService->deleteService($limitedService->getId());
		}
	}

	public function testTextToSpeechProviderDoesNotSendWhitespaceOnlyChunks(): void {
		$watermarkingService = $this->createMock(WatermarkingService::class);
		$watermarkingService->method('markAudio')->willReturnArgument(0);
		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$watermarkingService,
			new ChunkService(),
			$this->service,
			self::TTS_MODEL,
		);

		$watermarkSentence = 'This was generated using Artificial Intelligence.';
		$l10n->method('t')->willReturn($watermarkSentence);

		// a leading newline with no other boundary in the first window makes the
		// splitter emit a whitespace-only first chunk
		$inputText = "\n" . str_repeat('a', 4500);

		$requests = [];
		$callIndex = 0;
		$this->iClient->method('post')->willReturnCallback(function ($url, $options) use (&$requests, &$callIndex) {
			$requests[] = $options;
			$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
			$iResponse->method('getBody')->willReturn("\xFF\xFB" . 'audio-bytes-' . $callIndex);
			$iResponse->method('getStatusCode')->willReturn(200);
			$callIndex++;
			return $iResponse;
		});

		$result = $TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);

		$this->assertCount(2, $requests, 'The whitespace-only chunk must not be synthesized');

		$chunkInputs = array_map(
			static fn (array $options) => json_decode($options['body'], true)['input'],
			$requests,
		);
		foreach ($chunkInputs as $chunkInput) {
			$this->assertNotSame('', trim($chunkInput), 'A whitespace-only input must never reach the speech endpoint');
			$this->assertLessThanOrEqual(4096, strlen($chunkInput), 'Every chunk fits within the input limit');
		}

		// everything but the dropped whitespace is synthesized, in order
		$this->assertSame(str_repeat('a', 4500) . "\n\n" . $watermarkSentence, implode('', $chunkInputs));

		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTextToSpeechProviderRejectsEmptySpeechPart(): void {
		$watermarkingService = $this->createMock(WatermarkingService::class);
		$watermarkingService->method('markAudio')->willReturnArgument(0);
		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$watermarkingService,
			new ChunkService(),
			$this->service,
			self::TTS_MODEL,
		);

		$l10n->method('t')->willReturn('This was generated using Artificial Intelligence.');

		// a 2xx response with an empty body is not speech
		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn('');
		$iResponse->method('getStatusCode')->willReturn(200);
		$this->iClient->method('post')->willReturn($iResponse);

		try {
			$TTSProvider->process(self::TEST_USER1, ['input' => 'This is a test prompt'], fn () => true);
			$this->fail('An empty speech part must not be accepted');
		} catch (\OCP\TaskProcessing\Exception\ProcessingException $e) {
			$this->assertStringContainsString('no speech returned', $e->getMessage());
		}

		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTextToSpeechProviderRejectsTagOnlySpeechPart(): void {
		$watermarkingService = $this->createMock(WatermarkingService::class);
		$watermarkingService->method('markAudio')->willReturnArgument(0);
		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$watermarkingService,
			new ChunkService(),
			$this->service,
			self::TTS_MODEL,
		);

		$watermarkSentence = 'This was generated using Artificial Intelligence.';
		$l10n->method('t')->willReturn($watermarkSentence);

		// 190 x 25 bytes = 4750 bytes of sentence-structured input
		$inputText = str_repeat('This is a test sentence. ', 190);

		// the second part is only a leading ID3v2 tag: nothing is left once the
		// tag is stripped at the join
		$makeId3v2 = static fn (): string => "ID3\x04\x00\x00\x00\x00\x00\x14" . str_repeat('T', 20);
		$callIndex = 0;
		$this->iClient->method('post')->willReturnCallback(function ($url, $options) use (&$callIndex, $makeId3v2) {
			$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
			$body = $callIndex === 0 ? "\xFF\xFB" . 'audio-bytes-0' : $makeId3v2();
			$iResponse->method('getBody')->willReturn($body);
			$iResponse->method('getStatusCode')->willReturn(200);
			$callIndex++;
			return $iResponse;
		});

		try {
			$TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);
			$this->fail('A speech part that is empty once its tags are stripped must not be accepted');
		} catch (\OCP\TaskProcessing\Exception\ProcessingException $e) {
			$this->assertStringContainsString('no speech returned', $e->getMessage());
		}

		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTextToSpeechProviderRejectsTagOnlyFirstSpeechPart(): void {
		$watermarkingService = $this->createMock(WatermarkingService::class);
		$watermarkingService->method('markAudio')->willReturnArgument(0);
		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$watermarkingService,
			new ChunkService(),
			$this->service,
			self::TTS_MODEL,
		);

		$l10n->method('t')->willReturn('This was generated using Artificial Intelligence.');

		// 190 x 25 bytes = 4750 bytes of sentence-structured input
		$inputText = str_repeat('This is a test sentence. ', 190);

		// the first part keeps its ID3v2 tag, so the tag signature alone passes
		// format detection: a tag-only first response must still be rejected
		$makeId3v2 = static fn (): string => "ID3\x04\x00\x00\x00\x00\x00\x14" . str_repeat('T', 20);
		$callIndex = 0;
		$this->iClient->method('post')->willReturnCallback(function ($url, $options) use (&$callIndex, $makeId3v2) {
			$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
			$body = $callIndex === 0 ? $makeId3v2() : "\xFF\xFB" . 'audio-bytes-1';
			$iResponse->method('getBody')->willReturn($body);
			$iResponse->method('getStatusCode')->willReturn(200);
			$callIndex++;
			return $iResponse;
		});

		try {
			$TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);
			$this->fail('A speech part that is only a tag must not be accepted, whatever its position');
		} catch (\OCP\TaskProcessing\Exception\ProcessingException $e) {
			$this->assertStringContainsString('no speech returned', $e->getMessage());
		}

		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTextToSpeechProviderDropsTheFirstPartXingHeader(): void {
		$watermarkingService = $this->createMock(WatermarkingService::class);
		$watermarkingService->method('markAudio')->willReturnArgument(0);
		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$watermarkingService,
			new ChunkService(),
			$this->service,
			self::TTS_MODEL,
		);

		$l10n->method('t')->willReturn('This was generated using Artificial Intelligence.');

		$inputText = str_repeat('This is a test sentence. ', 190);

		$makeId3v2 = static fn (): string => "ID3\x04\x00\x00\x00\x00\x00\x14" . str_repeat('T', 20);
		// MPEG-1 Layer III at 128 kbps/44100 Hz: a 417-byte frame whose Xing
		// marker indexes only this part's frames. Its offset from the frame
		// start follows the channel mode in the fourth header byte: 36 for
		// stereo, 21 for mono.
		$xingFrames = [
			'stereo' => "\xFF\xFB\x90\x00" . str_repeat("\x00", 32) . 'Xing' . str_repeat("\x00", 417 - 40),
			'mono' => "\xFF\xFB\x90\xC0" . str_repeat("\x00", 17) . 'Xing' . str_repeat("\x00", 417 - 25),
		];
		$firstPart = '';
		$secondPart = $makeId3v2() . "\xFF\xFB" . 'audio-bytes-1';

		$callIndex = 0;
		$this->iClient->method('post')->willReturnCallback(function ($url, $options) use (&$callIndex, &$firstPart, $secondPart) {
			$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
			$iResponse->method('getBody')->willReturn($callIndex === 0 ? $firstPart : $secondPart);
			$iResponse->method('getStatusCode')->willReturn(200);
			$callIndex++;
			return $iResponse;
		});

		foreach ($xingFrames as $channelMode => $xingFrame) {
			$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
			$firstPart = $makeId3v2() . $xingFrame . "\xFF\xFB" . 'audio-bytes-0';
			$callIndex = 0;

			$result = $TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);

			// the first part's tag stays as the file metadata but its stale
			// frame index does not survive the join
			$this->assertSame(
				$makeId3v2() . "\xFF\xFB" . 'audio-bytes-0' . "\xFF\xFB" . 'audio-bytes-1',
				$result['speech']->getData(),
				"The $channelMode part's Xing frame must be dropped",
			);
		}

		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTextToSpeechProviderRejectsXingOnlySpeechPart(): void {
		$watermarkingService = $this->createMock(WatermarkingService::class);
		$watermarkingService->method('markAudio')->willReturnArgument(0);
		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$watermarkingService,
			new ChunkService(),
			$this->service,
			self::TTS_MODEL,
		);

		$l10n->method('t')->willReturn('This was generated using Artificial Intelligence.');

		// 190 x 25 bytes = 4750 bytes of sentence-structured input
		$inputText = str_repeat('This is a test sentence. ', 190);

		// the second part is only a Xing frame: it passes detection as MP3 yet
		// nothing is left once the frame is stripped at the join, so the chunk
		// would be charged while its speech silently goes missing
		$xingOnlyPart = "\xFF\xFB\x90\x00" . str_repeat("\x00", 32) . 'Xing' . str_repeat("\x00", 417 - 40);
		$requests = [];
		$callIndex = 0;
		$this->iClient->method('post')->willReturnCallback(function ($url, $options) use (&$requests, &$callIndex, $xingOnlyPart) {
			$requests[] = $options;
			$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
			$body = $callIndex === 0 ? "\xFF\xFB" . 'audio-bytes-0' : $xingOnlyPart;
			$iResponse->method('getBody')->willReturn($body);
			$iResponse->method('getStatusCode')->willReturn(200);
			$callIndex++;
			return $iResponse;
		});

		try {
			$TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);
			$this->fail('A speech part that is only a Xing frame must not be accepted');
		} catch (\OCP\TaskProcessing\Exception\ProcessingException $e) {
			$this->assertStringContainsString('no speech returned', $e->getMessage());
		}

		// the second request did go out — the rejection happened on its
		// response — so only the first request's input counts against the
		// speech quota
		$this->assertCount(2, $requests);
		$chargedInput = json_decode($requests[0]['body'], true)['input'];
		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_SPEECH);
		$this->assertEquals(strlen($chargedInput), $usage);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTextToSpeechProviderRejectsTaggedNonMp3Part(): void {
		$watermarkingService = $this->createMock(WatermarkingService::class);
		$watermarkingService->method('markAudio')->willReturnArgument(0);
		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$watermarkingService,
			new ChunkService(),
			$this->service,
			self::TTS_MODEL,
		);

		$l10n->method('t')->willReturn('This was generated using Artificial Intelligence.');

		// 190 x 25 bytes = 4750 bytes of sentence-structured input
		$inputText = str_repeat('This is a test sentence. ', 190);

		// an ID3 prefix reads as MP3 to the format detector whatever follows:
		// the check must look past the tag, where this ADTS AAC stream stands
		$makeId3v2 = static fn (): string => "ID3\x04\x00\x00\x00\x00\x00\x14" . str_repeat('T', 20);
		$callIndex = 0;
		$this->iClient->method('post')->willReturnCallback(function ($url, $options) use (&$callIndex, $makeId3v2) {
			$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
			$body = $callIndex === 0 ? "\xFF\xFB" . 'audio-bytes-0' : $makeId3v2() . "\xFF\xF1" . 'aac-bytes';
			$iResponse->method('getBody')->willReturn($body);
			$iResponse->method('getStatusCode')->willReturn(200);
			$callIndex++;
			return $iResponse;
		});

		try {
			$TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);
			$this->fail('A tagged non-MP3 part must not be concatenated');
		} catch (\OCP\TaskProcessing\Exception\ProcessingException $e) {
			$this->assertStringContainsString('requires MP3 audio parts', $e->getMessage());
		}

		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTextToSpeechProviderDropsCrcProtectedXingHeader(): void {
		$watermarkingService = $this->createMock(WatermarkingService::class);
		$watermarkingService->method('markAudio')->willReturnArgument(0);
		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$watermarkingService,
			new ChunkService(),
			$this->service,
			self::TTS_MODEL,
		);

		$l10n->method('t')->willReturn('This was generated using Artificial Intelligence.');

		$inputText = str_repeat('This is a test sentence. ', 190);

		$makeId3v2 = static fn (): string => "ID3\x04\x00\x00\x00\x00\x00\x14" . str_repeat('T', 20);
		// a clear protection bit (0xFA) inserts a 2-byte CRC after the header;
		// encoders disagree on whether it shifts the marker — LAME keeps the
		// unprotected offset — so both layouts must be recognized
		$xingFrames = [
			'crc stereo (shifted)' => "\xFF\xFA\x90\x00" . str_repeat("\x00", 34) . 'Xing' . str_repeat("\x00", 417 - 42),
			'crc stereo (lame)' => "\xFF\xFA\x90\x00" . str_repeat("\x00", 32) . 'Xing' . str_repeat("\x00", 417 - 40),
			'crc mono (lame)' => "\xFF\xFA\x90\xC0" . str_repeat("\x00", 17) . 'Xing' . str_repeat("\x00", 417 - 25),
		];
		$firstPart = '';
		$secondPart = $makeId3v2() . "\xFF\xFB" . 'audio-bytes-1';

		$callIndex = 0;
		$this->iClient->method('post')->willReturnCallback(function ($url, $options) use (&$callIndex, &$firstPart, $secondPart) {
			$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
			$iResponse->method('getBody')->willReturn($callIndex === 0 ? $firstPart : $secondPart);
			$iResponse->method('getStatusCode')->willReturn(200);
			$callIndex++;
			return $iResponse;
		});

		foreach ($xingFrames as $layout => $xingFrame) {
			$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
			$firstPart = $makeId3v2() . $xingFrame . "\xFF\xFB" . 'audio-bytes-0';
			$callIndex = 0;

			$result = $TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);

			$this->assertSame(
				$makeId3v2() . "\xFF\xFB" . 'audio-bytes-0' . "\xFF\xFB" . 'audio-bytes-1',
				$result['speech']->getData(),
				"The $layout part's Xing frame must be dropped",
			);
		}

		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTextToSpeechProviderRejectsACharacterWiderThanTheInputLimit(): void {
		// A byte limit below one character's width can never be met: the
		// provider rejects the input rather than sending an oversized request
		$service = $this->service->with(['tts_input_limit' => 1]);
		$watermarkingService = $this->createMock(WatermarkingService::class);
		$watermarkingService->method('markAudio')->willReturnArgument(0);
		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$watermarkingService,
			new ChunkService(),
			$service,
			self::TTS_MODEL,
		);

		$l10n->method('t')->willReturn('This was generated using Artificial Intelligence.');

		$this->iClient->expects($this->never())->method('post');

		try {
			$TTSProvider->process(self::TEST_USER1, ['input' => 'én én én én én'], fn () => true);
			$this->fail('A character wider than the speech input limit must be rejected');
		} catch (\OCP\TaskProcessing\Exception\ProcessingException $e) {
			$this->assertStringContainsString('wider', $e->getMessage());
		}
	}

	public function testTextToSpeechProviderRejectsNonMp3Parts(): void {
		$watermarkingService = $this->createMock(WatermarkingService::class);
		$watermarkingService->method('markAudio')->willReturnArgument(0);
		$TTSProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$l10n = $this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$watermarkingService,
			new ChunkService(),
			$this->service,
			self::TTS_MODEL,
		);

		$l10n->method('t')->willReturn('This was generated using Artificial Intelligence.');

		// 190 x 25 bytes = 4750 bytes of sentence-structured input
		$inputText = str_repeat('This is a test sentence. ', 190);

		// WAV audio: valid speech output, but parts cannot be concatenated
		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn('RIFF' . "\x24\x08\x00\x00" . 'WAVEfmt ' . str_repeat("\x00", 64));
		$iResponse->method('getStatusCode')->willReturn(200);
		$this->iClient->method('post')->willReturn($iResponse);

		try {
			$TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);
			$this->fail('Non-MP3 speech parts must not be concatenated');
		} catch (\OCP\TaskProcessing\Exception\ProcessingException $e) {
			$this->assertStringContainsString('MP3', $e->getMessage());
		}

		// the rejected part was checked before its characters reached the quota
		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_SPEECH);
		$this->assertEquals(0, $usage);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTextToSpeechProviderDoesNotChunkForNonOpenAiServices(): void {
		// the OpenAI input limit is a default of the OpenAI API only: a service
		// that never configured one gets its input in a single request
		$service = $this->servicesService->addService([
			'url' => 'https://speech-generator.ai/v1',
			'api_key' => '123456',
			'name' => 'custom-tts-service',
			'tts_models' => [self::TTS_MODEL],
		]);
		try {
			$watermarkingService = $this->createMock(WatermarkingService::class);
			$watermarkingService->method('markAudio')->willReturnArgument(0);
			$TTSProvider = new TextToSpeechProvider(
				$this->openAiApiService,
				$l10n = $this->createMock(\OCP\IL10N::class),
				$this->createMock(\Psr\Log\LoggerInterface::class),
				$watermarkingService,
				new ChunkService(),
				$service,
				self::TTS_MODEL,
			);
			$l10n->method('t')->willReturn('This was generated using Artificial Intelligence.');

			// 4750 bytes of sentence-structured input, over OpenAI's 4096
			$inputText = str_repeat('This is a test sentence. ', 190);

			$requests = [];
			$this->iClient->method('post')->willReturnCallback(function ($url, $options) use (&$requests) {
				$requests[] = $options;
				$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
				$iResponse->method('getBody')->willReturn('audio-bytes');
				$iResponse->method('getStatusCode')->willReturn(200);
				return $iResponse;
			});

			$result = $TTSProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);

			$this->assertCount(1, $requests, 'A non-OpenAI service without a configured limit is not chunked');
			$this->assertSame('audio-bytes', $result['speech']->getData());
		} finally {
			$this->servicesService->deleteService($service->getId());
			$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
		}
	}

	public function testSpeechSpeedIsSentToOpenAi(): void {
		$inputText = 'This is a test prompt';
		$responseAudio = 'raw audio bytes';
		$url = self::OPENAI_API_BASE . 'audio/speech';

		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$options['body'] = json_encode([
			'input' => $inputText,
			'voice' => Application::DEFAULT_SPEECH_VOICE,
			'model' => Application::DEFAULT_SPEECH_MODEL_ID,
			'response_format' => 'mp3',
			'speed' => 1.5,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($responseAudio);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('audio/mpeg');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $this->openAiApiService->requestSpeechCreation(
			self::TEST_USER1,
			$this->service,
			$inputText,
			self::TTS_MODEL,
			Application::DEFAULT_SPEECH_VOICE,
			1.5,
		);

		$this->assertSame(['body' => $responseAudio, 'content-type' => 'audio/mpeg'], $result);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testSpeechSpeedIsNotSentToMistral(): void {
		$service = ServiceConfig::fromArray('mistral-service', [
			'url' => 'https://api.mistral.ai/v1',
			'api_key' => 'Mistral test API key',
		]);
		$inputText = 'This is a test prompt';
		$responseAudio = 'raw audio bytes';
		$url = 'https://api.mistral.ai/v1/audio/speech';

		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => 'Bearer Mistral test API key', 'Content-Type' => 'application/json'], 'nextcloud' => ['allow_local_address' => true]];
		$options['body'] = json_encode([
			'input' => $inputText,
			'voice' => 'voice_481',
			'model' => 'voxtral-mini-tts-3',
			'response_format' => 'mp3',
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($responseAudio);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('audio/mpeg');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $this->openAiApiService->requestSpeechCreation(
			self::TEST_USER1,
			$service,
			$inputText,
			'voxtral-mini-tts-3',
			'voice_481',
			2.0,
		);

		$this->assertSame(['body' => $responseAudio, 'content-type' => 'audio/mpeg'], $result);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testSpeechSpeedIsSentToCustomService(): void {
		$service = ServiceConfig::fromArray('custom-speech-service', [
			'url' => 'https://speech-generator.ai/v1',
			'api_key' => 'Custom speech test API key',
		]);
		$inputText = 'This is a test prompt';
		$responseAudio = 'raw audio bytes';
		$url = 'https://speech-generator.ai/v1/audio/speech';

		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => 'Bearer Custom speech test API key', 'Content-Type' => 'application/json'], 'nextcloud' => ['allow_local_address' => true]];
		$options['body'] = json_encode([
			'input' => $inputText,
			'voice' => 'custom-voice',
			'model' => 'custom-tts-model',
			'response_format' => 'mp3',
			'speed' => 2.0,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($responseAudio);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('audio/mpeg');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $this->openAiApiService->requestSpeechCreation(
			self::TEST_USER1,
			$service,
			$inputText,
			'custom-tts-model',
			'custom-voice',
			2.0,
		);

		$this->assertSame(['body' => $responseAudio, 'content-type' => 'audio/mpeg'], $result);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testSpeechBase64JsonResponseIsDecoded(): void {
		$service = ServiceConfig::fromArray('mistral-service', [
			'url' => 'https://api.mistral.ai/v1',
			'api_key' => 'Mistral test API key',
		]);
		$inputText = 'This is a test prompt';
		$responseAudio = "\x00\xffbinary audio\x10";
		$url = 'https://api.mistral.ai/v1/audio/speech';

		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => 'Bearer Mistral test API key', 'Content-Type' => 'application/json'], 'nextcloud' => ['allow_local_address' => true]];
		$options['body'] = json_encode([
			'input' => $inputText,
			'voice' => 'voice_481',
			'model' => 'voxtral-mini-tts-3',
			'response_format' => 'mp3',
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn(json_encode(['audio_data' => base64_encode($responseAudio)]));
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $this->openAiApiService->requestSpeechCreation(
			self::TEST_USER1,
			$service,
			$inputText,
			'voxtral-mini-tts-3',
			'voice_481',
		);

		$this->assertSame(['body' => $responseAudio, 'content-type' => 'audio/mpeg'], $result);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testTextToImageProvider(): void {
		$TextToImageProvider = new TextToImageProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			\OCP\Server::get(IClientService::class),
			\OCP\Server::get(WatermarkingService::class),
			$this->service,
			self::IMAGE_MODEL,
		);

		$inputText = 'This is a test prompt';

		$responseImage = file_get_contents(__DIR__ . '/../../res/trees.jpg');

		if (!$responseImage) {
			throw new \RuntimeException('Could not read test resourcce `trees.jpg`');
		}

		$response = json_encode([
			'data' => [
				[
					'b64_json' => base64_encode($responseImage),
				]
			]
		]);

		$url = self::OPENAI_API_BASE . 'images/generations';

		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$options['body'] = json_encode([
			'prompt' => $inputText,
			'size' => '1024x1024',
			'n' => 1,
			'model' => Application::DEFAULT_IMAGE_MODEL_ID,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $TextToImageProvider->process(self::TEST_USER1, ['input' => $inputText, 'numberOfImages' => 1], fn () => true);
		$this->assertArrayHasKey('images', $result);
		$this->assertArrayHasKey(0, $result['images']);
		$this->assertInstanceOf(FileShaped::class, $result['images'][0]);
		$this->assertEquals(EShapeType::Image, $result['images'][0]->getShapeType());
		$this->assertSame('jpeg', $result['images'][0]->getExtension());

		// Check that token usage is logged properly (should be 21 characters)
		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_IMAGE);
		$this->assertEquals(1, $usage);
		// Clear quota usage
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testImageToImageProvider(): void {
		$imageToImageProvider = new ImageToImageProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			\OCP\Server::get(IClientService::class),
			\OCP\Server::get(WatermarkingService::class),
			$this->service,
			self::IMAGE_MODEL,
		);

		$inputImage = file_get_contents(__DIR__ . '/../../res/trees.jpg');
		if (!$inputImage) {
			throw new \RuntimeException('Could not read test resource `trees.jpg`');
		}

		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('getContent')->willReturn($inputImage);
		$file->method('getSize')->willReturn(strlen($inputImage));
		$file->method('getMimeType')->willReturn('image/jpeg');

		$prompt = 'Make the sky blue';
		$response = json_encode([
			'data' => [
				[
					'b64_json' => base64_encode($inputImage),
				]
			]
		]);

		$url = self::OPENAI_API_BASE . 'images/edits';
		$options = [
			'timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT,
			'headers' => [
				'User-Agent' => Application::USER_AGENT,
				'Authorization' => self::AUTHORIZATION_HEADER,
			],
			'multipart' => [
				['name' => 'prompt', 'contents' => $prompt],
				['name' => 'size', 'contents' => '1024x1024'],
				['name' => 'n', 'contents' => 1],
				['name' => 'model', 'contents' => Application::DEFAULT_IMAGE_MODEL_ID],
				[
					'name' => 'image[]',
					'contents' => $inputImage,
					'filename' => 'image_0.jpg',
					'headers' => ['Content-Type' => 'image/jpeg'],
				],
			],
		];

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $imageToImageProvider->process(
			self::TEST_USER1,
			['input' => [$file], 'prompt' => $prompt],
			fn () => true,
		);
		$this->assertArrayHasKey('output', $result);
		$this->assertInstanceOf(FileShaped::class, $result['output']);
		$this->assertEquals(EShapeType::Image, $result['output']->getShapeType());
		$this->assertSame('jpeg', $result['output']->getExtension());
		$this->assertEquals($inputImage, $result['output']->getData());

		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_IMAGE);
		$this->assertEquals(1, $usage);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testReformatParagraphsProvider(): void {
		if (!class_exists(TextToTextReformatParagraphs::class)) {
			$this->markTestSkipped('TextToTextReformatParagraphs task type is not available in this Nextcloud version.');
		}

		$provider = new ReformatParagraphsProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->chunkService,
			$this->service,
			self::TEXT_MODEL,
		);

		$inputText = 'Alpha part. Beta part.';

		$response = '{
            "id": "chatcmpl-123",
            "object": "chat.completion",
            "created": 1677652288,
            "model": "gpt-4.1-mini",
            "system_fingerprint": "fp_44709d6fcb",
            "choices": [
              {
                "index": 0,
                "message": {
                  "role": "assistant",
                  "content": "Alpha part.\nBeta part."
                },
                "finish_reason": "stop"
              }
            ],
            "usage": {
              "prompt_tokens": 9,
              "completion_tokens": 12,
              "total_tokens": 21
            }
        }';

		$url = self::OPENAI_API_BASE . 'chat/completions';
		$systemPrompt = <<<TEXT
You will receive a continuous block of text without line breaks. Your task is to identify points in the text where the subject or topic changes (e.g., a shift to a new person, place, concept, or thematic focus) and insert a line break at that specific transition.
Do NOT break lines based on sentence length or grammar unless the subject actually changes.
Once you have identified these segments, do NOT output the full text. Instead, for each new line created by a subject change, output ONLY the first 3-5 words of that line. These serve as anchors for programmatic retrieval.
Format your output as a plain list of these anchor words, one per line. Do not include numbers, bullet points, or any additional commentary.

Example input: "The market for electric vehicles is expanding rapidly. In contrast, traditional motorcycle sales are declining globally. Aside from transportation, the price of copper remains volatile."

Example output:
The market for electric vehicles
In contrast, traditional motorcycle
Aside from transportation, the price
TEXT;

		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [
				['role' => 'system', 'content' => $systemPrompt],
				['role' => 'user', 'content' => $inputText],
			],
			'stream' => false,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $provider->process(self::TEST_USER1, ['input' => $inputText], fn () => true);
		$this->assertEquals("Alpha part.\n\nBeta part.", $result['output']);

		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TEXT);
		$this->assertEquals(21, $usage);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	/**
	 * Mistral may return message.content as alternating text/reference chunks
	 * instead of a plain string. See https://github.com/nextcloud/integration_openai/issues/408
	 */
	public function testCreateChatCompletionExtractsMistralTypedTextContent(): void {
		$response = json_encode([
			'id' => 'f984ba9c1b34430d8935ccc3263b218c',
			'created' => 1784753166,
			'model' => 'mistral-small-2603',
			'usage' => [
				'prompt_tokens' => 9,
				'total_tokens' => 21,
				'completion_tokens' => 12,
				'prompt_tokens_details' => [
					'cached_tokens' => 0,
				],
			],
			'object' => 'chat.completion',
			'choices' => [
				[
					'index' => 0,
					'finish_reason' => 'stop',
					'message' => [
						'role' => 'assistant',
						'tool_calls' => null,
						'content' => [
							[
								'type' => 'text',
								'text' => 'Amsterdam was founded around 1000 CE',
							],
							[
								'type' => 'reference',
								'reference_ids' => [1, 3],
							],
							[
								'type' => 'text',
								'text' => '. It has about 1.2 million residents',
							],
							[
								'type' => 'reference',
								'reference_ids' => [2],
							],
							[
								'type' => 'text',
								'text' => '. It is worth visiting.',
							],
						],
					],
				],
			],
		]);

		$url = self::OPENAI_API_BASE . 'chat/completions';
		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [['role' => 'user', 'content' => 'Tell me more about Amsterdam']],
			'stream' => false,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $this->openAiApiService->createChatCompletion(
			self::TEST_USER1,
			$this->service,
			Application::DEFAULT_MODEL_ID,
			'Tell me more about Amsterdam',
		);

		$this->assertSame(
			['Amsterdam was founded around 1000 CE. It has about 1.2 million residents. It is worth visiting.'],
			$result['messages'],
		);

		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TEXT);
		$this->assertEquals(21, $usage);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testRequestChatCompletionSendsNOnlyWhenNotOne(): void {
		$response = json_encode([
			'choices' => [
				['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'First']],
				['index' => 1, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Second']],
			],
			'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 12, 'total_tokens' => 21],
		]);

		$url = self::OPENAI_API_BASE . 'chat/completions';
		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [['role' => 'user', 'content' => 'Give me two answers']],
			'n' => 2,
			'stream' => false,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $this->openAiApiService->createChatCompletion(
			self::TEST_USER1,
			$this->service,
			Application::DEFAULT_MODEL_ID,
			'Give me two answers',
			n: 2,
		);

		$this->assertSame(['First', 'Second'], $result['messages']);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	public function testMultimodalChatWithToolsProvider(): void {
		$provider = new MultimodalChatWithToolsProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			\OCP\Server::get(WatermarkingService::class),
			$this->service,
			self::TEXT_MODEL,
		);

		$prompt = 'What is in this image?';
		$systemPrompt = 'You are a helpful assistant.';
		$toolsJson = '[{"type":"function","function":{"name":"get_weather","description":"Get the weather","parameters":{"type":"object","properties":{"location":{"type":"string"}},"required":["location"]}}}]';
		$history = [
			json_encode(['role' => 'user', 'content' => 'Hello']),
			json_encode(['role' => 'assistant', 'content' => 'Hi there!']),
		];
		$imageContent = 'fake-jpeg-bytes';
		$stream = fopen('php://temp', 'r+');
		if ($stream === false) {
			throw new \RuntimeException('Could not open temp stream');
		}
		fwrite($stream, $imageContent);
		rewind($stream);

		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('getSize')->willReturn(strlen($imageContent));
		$file->method('getMimeType')->willReturn('image/jpeg');
		$file->method('fopen')->with('rb')->willReturn($stream);
		$file->method('getName')->willReturn('photo.jpg');
		$file->method('getId')->willReturn(42);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('getFirstNodeById')->with(42)->willReturn($file);
		$this->rootFolder->method('getUserFolder')->with(self::TEST_USER1)->willReturn($userFolder);

		$response = '{
			"id": "chatcmpl-123",
			"object": "chat.completion",
			"created": 1677652288,
			"model": "gpt-4.1-mini",
			"system_fingerprint": "fp_44709d6fcb",
			"choices": [
			  {
				"index": 0,
				"message": {
				  "role": "assistant",
				  "content": "This is a test response."
				},
				"finish_reason": "stop"
			  }
			],
			"usage": {
			  "prompt_tokens": 9,
			  "completion_tokens": 12,
			  "total_tokens": 21
			}
		}';

		$url = self::OPENAI_API_BASE . 'chat/completions';
		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [
				['role' => 'system', 'content' => $systemPrompt],
				['role' => 'user', 'content' => 'Hello'],
				['role' => 'assistant', 'content' => 'Hi there!'],
				[
					'role' => 'user',
					'content' => [
						[
							'type' => 'text',
							'text' => 'Attached file "photo.jpg" (file ID: 42)',
						],
						[
							'type' => 'image_url',
							'image_url' => [
								'url' => 'data:image/jpeg;base64,' . base64_encode($imageContent),
							],
						],
						[
							'type' => 'text',
							'text' => $prompt,
						],
					],
				],
			],
			'stream' => false,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'tools' => json_decode($toolsJson),
			'user' => self::TEST_USER1,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $provider->process(self::TEST_USER1, [
			'input' => $prompt,
			'system_prompt' => $systemPrompt,
			'tool_message' => '',
			'tools' => $toolsJson,
			'history' => $history,
			'input_attachments' => [$file],
		], fn () => true, new SynchronousProviderOptions(preferStreaming: false));

		$this->assertEquals('This is a test response.', $result['output']);
		$this->assertEquals([], $result['output_attachments']);
		$this->assertEquals('', $result['reasoning']);
		$this->assertEquals('', $result['tool_calls']);

		$usage = $this->quotaUsageMapper->getQuotaUnitsOfUser(self::TEST_USER1, Application::QUOTA_TYPE_TEXT);
		$this->assertEquals(21, $usage);
		$this->quotaUsageMapper->deleteUserQuotaUsages(self::TEST_USER1);
	}

	/**
	 * History built by other providers can mix bare text strings and typed
	 * file parts in array content (e.g. the context agent fallback); the
	 * request builder must normalize them instead of rejecting the message.
	 */
	public function testMultimodalChatWithToolsProviderHistoryContentNormalization(): void {
		$provider = new MultimodalChatWithToolsProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			\OCP\Server::get(WatermarkingService::class),
			$this->service,
			self::TEXT_MODEL,
		);

		$prompt = 'What is in this image?';
		$systemPrompt = 'You are a helpful assistant.';
		$toolsJson = '[]';
		$history = [
			json_encode(['role' => 'assistant', 'content' => [
				'Hi there!',
				['type' => 'file', 'file_id' => 42],
			]]),
		];
		$imageContent = 'fake-jpeg-bytes';
		$stream = fopen('php://temp', 'r+');
		if ($stream === false) {
			throw new \RuntimeException('Could not open temp stream');
		}
		fwrite($stream, $imageContent);
		rewind($stream);

		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('getSize')->willReturn(strlen($imageContent));
		$file->method('getMimeType')->willReturn('image/jpeg');
		$file->method('fopen')->with('rb')->willReturn($stream);
		$file->method('getName')->willReturn('photo.jpg');
		$file->method('getId')->willReturn(42);
		$userFolder = $this->createUserFolderMock();
		$userFolder->method('getFirstNodeById')->with(42)->willReturn($file);
		$this->rootFolder->method('getUserFolder')->with(self::TEST_USER1)->willReturn($userFolder);

		$response = '{
			"id": "chatcmpl-123",
			"object": "chat.completion",
			"created": 1677652288,
			"model": "gpt-4.1-mini",
			"system_fingerprint": "fp_44709d6fcb",
			"choices": [
			  {
				"index": 0,
				"message": {
				  "role": "assistant",
				  "content": "This is a test response."
				},
				"finish_reason": "stop"
			  }
			],
			"usage": {
			  "prompt_tokens": 9,
			  "completion_tokens": 12,
			  "total_tokens": 21
			}
		}';

		$url = self::OPENAI_API_BASE . 'chat/completions';
		$options = ['timeout' => Application::OPENAI_DEFAULT_REQUEST_TIMEOUT, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => self::AUTHORIZATION_HEADER, 'Content-Type' => 'application/json']];
		$options['body'] = json_encode([
			'model' => Application::DEFAULT_COMPLETION_MODEL_ID,
			'messages' => [
				['role' => 'system', 'content' => $systemPrompt],
				[
					'role' => 'assistant',
					'content' => [
						[
							'type' => 'text',
							'text' => 'Hi there!',
						],
						[
							'type' => 'text',
							'text' => 'Attached file "photo.jpg" (file ID: 42)',
						],
						[
							'type' => 'image_url',
							'image_url' => [
								'url' => 'data:image/jpeg;base64,' . base64_encode($imageContent),
							],
						],
					],
				],
				['role' => 'user', 'content' => $prompt],
			],
			'stream' => false,
			'max_completion_tokens' => Application::DEFAULT_MAX_NUM_OF_TOKENS,
			'user' => self::TEST_USER1,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$result = $provider->process(self::TEST_USER1, [
			'input' => $prompt,
			'system_prompt' => $systemPrompt,
			'tool_message' => '',
			'tools' => $toolsJson,
			'history' => $history,
			'input_attachments' => [],
		], fn () => true, new SynchronousProviderOptions(preferStreaming: false));

		$this->assertEquals('This is a test response.', $result['output']);
		$this->assertEquals([], $result['output_attachments']);
		$this->assertEquals('', $result['reasoning']);
		$this->assertEquals('', $result['tool_calls']);
	}

}
