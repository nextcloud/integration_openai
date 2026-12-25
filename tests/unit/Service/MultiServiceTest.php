<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 *
 * This unit test checks that the providers of a service talk to that service:
 * with its URL, its credentials and its request timeout. It does not test the
 * actual openAI/LocalAI api calls, but rather mocks them.
 */

namespace OCA\OpenAi\Tests\Unit\Service;

use OCA\OpenAi\AppInfo\Application;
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
use OCA\OpenAi\Service\TaskUserL10n;
use OCA\OpenAi\Service\WatermarkingService;
use OCA\OpenAi\TaskProcessing\AudioToTextProvider;
use OCA\OpenAi\TaskProcessing\ImageToImageProvider;
use OCA\OpenAi\TaskProcessing\ProviderFactory;
use OCA\OpenAi\TaskProcessing\TextToImageProvider;
use OCA\OpenAi\TaskProcessing\TextToSpeechProvider;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;
use Test\Util\User\Dummy;

#[Group('DB')]
class MultiServiceTest extends TestCase {
	public const APP_NAME = 'integration_openai';
	public const TEST_USER1 = 'testuser';
	public const SPEECH_BASE = 'https://speech-generator.ai/v1';
	public const APIKEY_SPEECH = 'This is a speech PHPUnit test API key';
	public const REQUEST_TIMEOUT_SPEECH = 10;
	public const SPEECH_MODEL = 'my-tts-model';
	public const IMAGE_BASE = 'https://image-generator.ai/v1';
	public const APIKEY_IMAGE = 'This is a image PHPUnit test API key';
	public const REQUEST_TIMEOUT_IMAGE = 12;
	public const IMAGE_MODEL = 'my-image-model';
	public const TRANSCRIPTION_BASE = 'https://transcription-generator.ai/v1';
	public const APIKEY_TRANSCRIPTION = 'This is a transcription PHPUnit test API key';
	public const REQUEST_TIMEOUT_TRANSCRIPTION = 14;
	public const TRANSCRIPTION_MODEL = 'my-whisper-model';
	public const TEXT_MODEL = 'my/text-model';

	private OpenAiAPIService $openAiApiService;
	private ServicesService $servicesService;
	/**
	 * @var MockObject|IClient
	 */
	private $iClient;
	private IClientService&MockObject $clientService;
	/**
	 * The services created by a test, removed again in tearDown().
	 *
	 * Not named $services: Test\TestCase uses that for its overridden server
	 * services.
	 *
	 * @var ServiceConfig[]
	 */
	private array $createdServices = [];

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$backend = new Dummy();
		$backend->createUser(self::TEST_USER1, self::TEST_USER1);
		\OCP\Server::get(\OCP\IUserManager::class)->registerBackend($backend);
	}

	protected function setUp(): void {
		parent::setUp();

		$this->loginAsUser(self::TEST_USER1);

		$this->servicesService = \OCP\Server::get(ServicesService::class);

		// We'll hijack the client service and subsequently iClient to return a mock response from the OpenAI API
		$this->clientService = $this->createMock(IClientService::class);
		$this->iClient = $this->createMock(IClient::class);
		$this->clientService->method('newClient')->willReturn($this->iClient);

		// without ffmpeg, so that the audio is uploaded as it is whatever the test machine has installed
		$binaryFinder = $this->createMock(\OCP\IBinaryFinder::class);
		$binaryFinder->method('findBinaryPath')->willReturn(false);
		$config = $this->createMock(\OCP\IConfig::class);
		$config->method('getSystemValueString')->willReturn('');
		$this->openAiApiService = $this->createApiService(new AudioTranscodingService(
			$binaryFinder, $config, \OCP\Server::get(\OCP\ITempManager::class),
			new TaskUserL10n($this->createMock(\OCP\IUserManager::class), $this->createMock(\OCP\L10N\IFactory::class), $this->createMock(\OCP\IL10N::class)),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$this->createMock(\OCP\IAppConfig::class),
		));
	}

	private function createApiService(
		AudioTranscodingService $audioTranscodingService,
		?\Psr\Log\LoggerInterface $logger = null,
		bool $isCLI = true,
	): OpenAiAPIService {
		$l10n = $this->createMock(\OCP\IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []) => vsprintf($text, $parameters));
		return new OpenAiAPIService(
			$logger ?? \OCP\Server::get(\Psr\Log\LoggerInterface::class),
			$l10n,
			\OCP\Server::get(IAppConfig::class),
			\OCP\Server::get(ICacheFactory::class),
			\OCP\Server::get(QuotaUsageMapper::class),
			\OCP\Server::get(OpenAiSettingsService::class),
			new StreamingService(
				$this->createMock(\OCP\IL10N::class),
				new ContentChunkParserService(),
			),
			new ContentChunkParserService(),
			new OpenAiFileService(
				$this->createMock(\OCP\Files\IRootFolder::class),
				$this->createMock(\OCP\TaskProcessing\IManager::class),
				$this->createMock(\Psr\Log\LoggerInterface::class),
				new TaskUserL10n($this->createMock(\OCP\IUserManager::class), $this->createMock(\OCP\L10N\IFactory::class), $this->createMock(\OCP\IL10N::class)),
			),
			$this->createMock(\OCP\Notification\IManager::class),
			\OCP\Server::get(QuotaRuleService::class),
			$this->servicesService,
			$audioTranscodingService,
			$this->clientService,
			$isCLI,
			new TaskUserL10n($this->createMock(\OCP\IUserManager::class), $this->createMock(\OCP\L10N\IFactory::class), $l10n),
		);
	}

	protected function tearDown(): void {
		foreach ($this->createdServices as $service) {
			$this->servicesService->deleteService($service->getId());
		}
		$this->createdServices = [];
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

	/**
	 * @param array<string, mixed> $values
	 */
	/**
	 * @return resource
	 */
	private static function stream(string $content) {
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, $content);
		rewind($stream);
		return $stream;
	}

	private function addService(array $values): ServiceConfig {
		$service = $this->servicesService->addService($values);
		$this->createdServices[] = $service;
		return $service;
	}

	public function testTextToSpeechProvider(): void {
		$service = $this->addService([
			'url' => self::SPEECH_BASE,
			'api_key' => self::APIKEY_SPEECH,
			'request_timeout' => self::REQUEST_TIMEOUT_SPEECH,
			'tts_models' => [self::SPEECH_MODEL],
		]);

		$ttsProvider = new TextToSpeechProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			\OCP\Server::get(WatermarkingService::class),
			$service,
			self::SPEECH_MODEL,
			new TaskUserL10n($this->createMock(\OCP\IUserManager::class), $this->createMock(\OCP\L10N\IFactory::class), $this->createMock(\OCP\IL10N::class)),
		);

		// the provider is named after its model and the service it belongs to
		$this->assertSame(self::SPEECH_MODEL . ' (speech-generator.ai)', $ttsProvider->getName());
		$this->assertStringContainsString($service->getId(), $ttsProvider->getId());

		$inputText = 'This is a test prompt';

		$response = file_get_contents(__DIR__ . '/../../res/speech.mp3');

		if (!$response) {
			throw new \RuntimeException('Could not read test resourcce `speech.mp3`');
		}

		$url = self::SPEECH_BASE . '/audio/speech';

		$options = ['timeout' => self::REQUEST_TIMEOUT_SPEECH, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => 'Bearer ' . self::APIKEY_SPEECH, 'Content-Type' => 'application/json'], 'nextcloud' => ['allow_local_address' => true]];
		$options['body'] = json_encode([
			'input' => $inputText,
			'voice' => Application::DEFAULT_SPEECH_VOICE,
			'model' => self::SPEECH_MODEL,
			'response_format' => 'mp3',
			'speed' => 1,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$ttsProvider->process(self::TEST_USER1, ['input' => $inputText], fn () => null, includeWatermark: false);
	}

	public function testTextToImageProvider(): void {
		$service = $this->addService([
			'url' => self::IMAGE_BASE,
			'api_key' => self::APIKEY_IMAGE,
			'request_timeout' => self::REQUEST_TIMEOUT_IMAGE,
			'image_models' => [self::IMAGE_MODEL],
		]);

		$textToImageProvider = new TextToImageProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			\OCP\Server::get(IClientService::class),
			\OCP\Server::get(WatermarkingService::class),
			$service,
			self::IMAGE_MODEL,
			new TaskUserL10n($this->createMock(\OCP\IUserManager::class), $this->createMock(\OCP\L10N\IFactory::class), $this->createMock(\OCP\IL10N::class)),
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

		$url = self::IMAGE_BASE . '/images/generations';

		$options = ['timeout' => self::REQUEST_TIMEOUT_IMAGE, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => 'Bearer ' . self::APIKEY_IMAGE, 'Content-Type' => 'application/json'], 'nextcloud' => ['allow_local_address' => true]];
		$options['body'] = json_encode([
			'prompt' => $inputText,
			'size' => '1024x1024',
			'n' => 1,
			'model' => self::IMAGE_MODEL,
		]);

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$textToImageProvider->process(self::TEST_USER1, ['input' => $inputText, 'numberOfImages' => 1], fn () => null);
	}

	public function testImageToImageProvider(): void {
		$service = $this->addService([
			'url' => self::IMAGE_BASE,
			'api_key' => self::APIKEY_IMAGE,
			'request_timeout' => self::REQUEST_TIMEOUT_IMAGE,
			'image_models' => [self::IMAGE_MODEL],
		]);

		$imageToImageProvider = new ImageToImageProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			\OCP\Server::get(IClientService::class),
			\OCP\Server::get(WatermarkingService::class),
			$service,
			self::IMAGE_MODEL,
			new TaskUserL10n($this->createMock(\OCP\IUserManager::class), $this->createMock(\OCP\L10N\IFactory::class), $this->createMock(\OCP\IL10N::class)),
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

		$wellKnownUrl = substr(self::IMAGE_BASE, 0, -2) . '.well-known/localai.json';
		$wellKnownResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$wellKnownResponse->method('getBody')->willReturn('{"version":"1.0"}');
		$wellKnownResponse->method('getStatusCode')->willReturn(200);

		$this->iClient->expects($this->once())->method('get')->with(
			$wellKnownUrl,
			['http_errors' => false, 'nextcloud' => ['allow_local_address' => true]],
		)->willReturn($wellKnownResponse);

		$url = self::IMAGE_BASE . '/images/generations';
		$options = [
			'timeout' => self::REQUEST_TIMEOUT_IMAGE,
			'headers' => [
				'User-Agent' => Application::USER_AGENT,
				'Authorization' => 'Bearer ' . self::APIKEY_IMAGE,
				'Content-Type' => 'application/json',
			],
			'nextcloud' => ['allow_local_address' => true],
			'body' => json_encode([
				'prompt' => $prompt,
				'size' => '1024x1024',
				'n' => 1,
				'ref_images' => [base64_encode($inputImage)],
				'model' => self::IMAGE_MODEL,
			]),
		];

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$imageToImageProvider->process(
			self::TEST_USER1,
			['input' => [$file], 'prompt' => $prompt],
			fn () => null,
		);
	}

	public function testImageToImageProviderOpenRouter(): void {
		$openRouterBase = 'https://openrouter.ai/api/v1/';
		$service = $this->addService([
			'url' => $openRouterBase,
			'api_key' => self::APIKEY_IMAGE,
			'request_timeout' => self::REQUEST_TIMEOUT_IMAGE,
			'image_models' => [self::IMAGE_MODEL],
		]);

		$imageToImageProvider = new ImageToImageProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			\OCP\Server::get(IClientService::class),
			\OCP\Server::get(WatermarkingService::class),
			$service,
			self::IMAGE_MODEL,
			new TaskUserL10n($this->createMock(\OCP\IUserManager::class), $this->createMock(\OCP\L10N\IFactory::class), $this->createMock(\OCP\IL10N::class)),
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

		$url = $openRouterBase . 'images';
		$options = [
			'timeout' => self::REQUEST_TIMEOUT_IMAGE,
			'headers' => [
				'User-Agent' => Application::USER_AGENT,
				'Authorization' => 'Bearer ' . self::APIKEY_IMAGE,
				'Content-Type' => 'application/json',
			],
			'nextcloud' => ['allow_local_address' => true],
			'body' => json_encode([
				'prompt' => $prompt,
				'size' => '1024x1024',
				'n' => 1,
				'input_references' => [
					[
						'type' => 'image_url',
						'image_url' => [
							'url' => 'data:image/jpeg;base64,' . base64_encode($inputImage),
						],
					],
				],
				'model' => self::IMAGE_MODEL,
			]),
		];

		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);

		$this->iClient->expects($this->once())->method('post')->with($url, $options)->willReturn($iResponse);

		$imageToImageProvider->process(
			self::TEST_USER1,
			['input' => [$file], 'prompt' => $prompt],
			fn () => null,
		);
	}

	public static function audioToTextProvider(): array {
		$speech = file_get_contents(__DIR__ . '/../../res/speech.mp3');
		if (!$speech) {
			throw new \RuntimeException('Could not read test resource `speech.mp3`');
		}
		return [
			'mp3 detected from content' => [$speech, 'speech.mp3', 'file.mp3'],
			'wav detected from content' => ["RIFF\0\0\0\0WAVEfmt ", 'recording.mp3', 'file.wav'],
			'unknown content uses the file name' => ['unrecognised audio', 'recording.webm', 'file.webm'],
		];
	}

	#[DataProvider('audioToTextProvider')]
	public function testAudioToTextProvider(string $inputSpeech, string $fileName, string $expectedUploadName): void {
		$service = $this->addService([
			'url' => self::TRANSCRIPTION_BASE,
			'api_key' => self::APIKEY_TRANSCRIPTION,
			'request_timeout' => self::REQUEST_TIMEOUT_TRANSCRIPTION,
			'stt_models' => [self::TRANSCRIPTION_MODEL],
		]);

		$audioToTextProvider = new AudioToTextProvider(
			$this->openAiApiService,
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$this->createMock(\OCP\IL10N::class),
			$service,
			self::TRANSCRIPTION_MODEL,
			new TaskUserL10n($this->createMock(\OCP\IUserManager::class), $this->createMock(\OCP\L10N\IFactory::class), $this->createMock(\OCP\IL10N::class)),
		);

		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('getMimeType')->willReturn('audio/mpeg');
		$file->method('getSize')->willReturn(strlen($inputSpeech));
		$file->method('getName')->willReturn($fileName);
		$file->method('fopen')->willReturnCallback(static fn () => self::stream($inputSpeech));

		$response = json_encode([
			'text' => 'Transcribed text'
		]);

		$url = self::TRANSCRIPTION_BASE . '/audio/transcriptions';

		$options = ['timeout' => self::REQUEST_TIMEOUT_TRANSCRIPTION, 'headers' => ['User-Agent' => Application::USER_AGENT, 'Authorization' => 'Bearer ' . self::APIKEY_TRANSCRIPTION], 'nextcloud' => ['allow_local_address' => true]];
		$options['multipart'] = [
			['name' => 'model', 'contents' => self::TRANSCRIPTION_MODEL],
			['name' => 'file', 'contents' => $inputSpeech, 'filename' => $expectedUploadName],
			['name' => 'response_format', 'contents' => 'verbose_json'],
		];
		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');
		$iResponse->method('getBody')->willReturn($response);
		$iResponse->method('getStatusCode')->willReturn(200);

		$this->iClient->expects($this->once())->method('post')->with($url, $this->callback(function (array $actual) use ($options, $inputSpeech): bool {
			$upload = $actual['multipart'][1]['contents'];
			$this->assertInstanceOf(\Psr\Http\Message\StreamInterface::class, $upload);
			$this->assertSame(strlen($inputSpeech), $upload->getSize());
			$this->assertSame($inputSpeech, (string)$upload);
			$actual['multipart'][1]['contents'] = $inputSpeech;
			$this->assertEquals($options, $actual);
			return true;
		}))->willReturn($iResponse);

		$audioToTextProvider->process(self::TEST_USER1, ['input' => $file], fn () => null);
	}

	public static function chunkedTranscriptionProvider(): array {
		return [
			'text' => [
				'verbose_json',
				['application/json', '{"text": " First part."}'],
				['application/json', '{"text": " Second part."}'],
				'First part. Second part.',
			],
			'srt' => [
				'srt',
				['text/plain', "1\n00:00:01,000 --> 00:00:02,500\nFirst part.\n"],
				['text/plain', "1\n00:00:00,500 --> 00:00:03,000\nSecond part.\n"],
				"1\n00:00:01,000 --> 00:00:02,500\nFirst part.\n\n2\n00:20:00,524 --> 00:20:03,024\nSecond part.\n\n",
			],
		];
	}

	/**
	 * @param array{string, string} $firstResponse content type and body
	 * @param array{string, string} $secondResponse content type and body
	 */
	#[DataProvider('chunkedTranscriptionProvider')]
	public function testChunkedTranscriptionIsMerged(string $format, array $firstResponse, array $secondResponse, string $expected): void {
		$service = $this->addService([
			'url' => self::TRANSCRIPTION_BASE,
			'api_key' => self::APIKEY_TRANSCRIPTION,
			'stt_models' => [self::TRANSCRIPTION_MODEL],
		]);
		$transcoding = $this->createMock(AudioTranscodingService::class);
		$transcoding->method('prepareForTranscription')
			->with($this->anything(), $service->getTranscriptionChunkSeconds())
			->willReturnCallback(static function () {
				yield ['stream' => self::stream('chunk 1'), 'size' => 7, 'extension' => 'mp3', 'offset' => 0.0];
				yield ['stream' => self::stream('chunk 2'), 'size' => 7, 'extension' => 'mp3', 'offset' => 1200.024];
			});
		$responses = array_map(function (array $response) {
			$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
			$iResponse->method('getHeader')->with('Content-Type')->willReturn($response[0]);
			$iResponse->method('getBody')->willReturn($response[1]);
			$iResponse->method('getStatusCode')->willReturn(200);
			return $iResponse;
		}, [$firstResponse, $secondResponse]);
		$this->iClient->expects($this->exactly(2))->method('post')->willReturnOnConsecutiveCalls(...$responses);

		$result = $this->createApiService($transcoding)->transcribeFile(
			self::TEST_USER1, $service, $this->createMock(\OCP\Files\File::class), false, self::TRANSCRIPTION_MODEL, 'en', $format,
		);

		$this->assertSame($expected, $result);
	}

	public function testQuotaIsCheckedBeforeEveryChunk(): void {
		$service = $this->addService([
			'url' => self::TRANSCRIPTION_BASE,
			'api_key' => self::APIKEY_TRANSCRIPTION,
			'stt_models' => [self::TRANSCRIPTION_MODEL],
			'quotas' => [0, 0, 50, 0],
		]);
		\OCP\Server::get(QuotaRuleService::class)->clearCache();
		$transcoding = $this->createMock(AudioTranscodingService::class);
		$transcoding->method('prepareForTranscription')->willReturnCallback(static function () {
			yield ['stream' => self::stream('chunk 1'), 'size' => 7, 'extension' => 'mp3', 'offset' => 0.0];
			yield ['stream' => self::stream('chunk 2'), 'size' => 7, 'extension' => 'mp3', 'offset' => 540.0];
		});
		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');
		$iResponse->method('getBody')->willReturn('{"text": " First part.", "segments": [{"end": 100.0}]}');
		$iResponse->method('getStatusCode')->willReturn(200);
		$this->iClient->expects($this->once())->method('post')->willReturn($iResponse);

		try {
			$this->createApiService($transcoding)->transcribeFile(
				self::TEST_USER1, $service, $this->createMock(\OCP\Files\File::class), false, self::TRANSCRIPTION_MODEL,
			);
			$this->fail('Expected the transcription quota to be exceeded after the first chunk');
		} catch (\Exception $e) {
			$this->assertSame(\OCP\AppFramework\Http::STATUS_TOO_MANY_REQUESTS, $e->getCode());
		}
	}

	public function testUploadThatCannotBeRewoundIsMadeRewindable(): void {
		$service = $this->addService([
			'url' => self::TRANSCRIPTION_BASE,
			'api_key' => self::APIKEY_TRANSCRIPTION,
			'stt_models' => [self::TRANSCRIPTION_MODEL],
		]);
		$transcoding = $this->createMock(AudioTranscodingService::class);
		$transcoding->method('prepareForTranscription')->willReturnCallback(static function () {
			yield ['stream' => popen('printf audio', 'r'), 'size' => 5, 'extension' => 'mp3', 'offset' => 0.0];
		});
		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');
		$iResponse->method('getBody')->willReturn('{"text": "Transcribed text"}');
		$iResponse->method('getStatusCode')->willReturn(200);
		$this->iClient->expects($this->once())->method('post')->with($this->anything(), $this->callback(function (array $options): bool {
			$upload = $options['multipart'][1]['contents'];
			$this->assertSame('audio', $upload->getContents());
			$this->assertTrue(OpenAiAPIService::rewindUploadStreams(['file' => $options['multipart'][1]]));
			$this->assertSame('audio', $upload->getContents());
			return true;
		}))->willReturn($iResponse);

		$this->createApiService($transcoding)->transcribeFile(
			self::TEST_USER1, $service, $this->createMock(\OCP\Files\File::class), false, self::TRANSCRIPTION_MODEL,
		);
	}

	public function testAudioOverTheUploadLimitIsNotSent(): void {
		$service = $this->addService([
			'url' => 'https://openai.inference.de-txl.ionos.com/v1',
			'name' => 'IONOS',
			'api_key' => self::APIKEY_TRANSCRIPTION,
			'stt_models' => [self::TRANSCRIPTION_MODEL],
		]);
		$transcoding = $this->createMock(AudioTranscodingService::class);
		$transcoding->method('prepareForTranscription')->willReturnCallback(static function () {
			yield ['stream' => self::stream('audio'), 'size' => 15 * 1024 * 1024 + 1, 'extension' => 'mp3', 'offset' => 0.0];
		});
		$this->iClient->expects($this->never())->method('post');

		try {
			$this->createApiService($transcoding)->transcribeFile(
				self::TEST_USER1, $service, $this->createMock(\OCP\Files\File::class), false, self::TRANSCRIPTION_MODEL,
			);
			$this->fail('Expected the audio to be refused before the upload');
		} catch (\OCP\TaskProcessing\Exception\UserFacingProcessingException $e) {
			$this->assertSame('The input file is too large for IONOS. A maximum of 15 MB is allowed.', $e->getUserFacingMessage());
		}
	}

	public function testUploadRejectedAsTooLargeHasAUserFacingMessage(): void {
		$service = $this->addService([
			'url' => self::TRANSCRIPTION_BASE,
			'name' => 'Transcriber',
			'api_key' => self::APIKEY_TRANSCRIPTION,
			'stt_models' => [self::TRANSCRIPTION_MODEL],
		]);
		$transcoding = $this->createMock(AudioTranscodingService::class);
		$transcoding->method('prepareForTranscription')->willReturnCallback(static function () {
			yield ['stream' => self::stream('audio'), 'size' => 5, 'extension' => 'mp3', 'offset' => 0.0];
		});
		$this->iClient->method('post')->willThrowException(self::clientException(413, 'Maximum content size limit (26214400) exceeded'));

		try {
			$this->createApiService($transcoding)->transcribeFile(
				self::TEST_USER1, $service, $this->createMock(\OCP\Files\File::class), false, self::TRANSCRIPTION_MODEL,
			);
			$this->fail('Expected the upload to be rejected');
		} catch (\OCP\TaskProcessing\Exception\UserFacingProcessingException $e) {
			$this->assertSame('Transcriber API error: The input is too large for the AI backend.', $e->getUserFacingMessage());
			$this->assertStringContainsString('Maximum content size limit (26214400) exceeded', $e->getMessage());
		}
	}

	public function testFailedChunkLogsHowManyChunksWereTranscribed(): void {
		$service = $this->addService([
			'url' => self::TRANSCRIPTION_BASE,
			'api_key' => self::APIKEY_TRANSCRIPTION,
			'stt_models' => [self::TRANSCRIPTION_MODEL],
		]);
		$transcoding = $this->createMock(AudioTranscodingService::class);
		$transcoding->method('prepareForTranscription')->willReturnCallback(static function () {
			yield ['stream' => self::stream('chunk 1'), 'size' => 7, 'extension' => 'mp3', 'offset' => 0.0];
			yield ['stream' => self::stream('chunk 2'), 'size' => 7, 'extension' => 'mp3', 'offset' => 300.0];
		});
		$iResponse = $this->createMock(\OCP\Http\Client\IResponse::class);
		$iResponse->method('getHeader')->with('Content-Type')->willReturn('application/json');
		$iResponse->method('getBody')->willReturn('{"text": " First part."}');
		$iResponse->method('getStatusCode')->willReturn(200);
		$this->iClient->method('post')->willReturnOnConsecutiveCalls(
			$iResponse,
			$this->throwException(self::clientException(400, 'Invalid audio')),
		);
		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('getPath')->willReturn('/testuser/files/talk.mp3');
		$warnings = [];
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
			$warnings[] = $message;
		});

		try {
			$this->createApiService($transcoding, $logger)->transcribeFile(
				self::TEST_USER1, $service, $file, false, self::TRANSCRIPTION_MODEL, 'en',
			);
			$this->fail('Expected the second chunk to fail');
		} catch (\Exception $e) {
			$this->assertStringContainsString('Invalid audio', $e->getMessage());
		}
		$this->assertContains(
			'Transcription of /testuser/files/talk.mp3 failed after 1 chunk(s) were already transcribed and billed by the service: API request error: Invalid audio',
			$warnings,
		);
	}

	public function testClientErrorWithApiMessageIsUserFacing(): void {
		$service = $this->addService([
			'url' => self::SPEECH_BASE,
			'api_key' => self::APIKEY_SPEECH,
			'tts_models' => [self::SPEECH_MODEL],
		]);
		$this->iClient->method('post')->willThrowException(
			new \GuzzleHttp\Exception\ClientException(
				'Client error',
				new \GuzzleHttp\Psr7\Request('POST', self::SPEECH_BASE . '/audio/speech'),
				new \GuzzleHttp\Psr7\Response(400, ['Content-Type' => 'application/json'], json_encode(['error' => ['message' => 'Input is too long, please shorten it.']])),
			)
		);

		try {
			$this->openAiApiService->requestSpeechCreation(self::TEST_USER1, $service, 'say it', self::SPEECH_MODEL, Application::DEFAULT_SPEECH_VOICE);
			$this->fail('Expected the 400 rejection to surface');
		} catch (\OCP\TaskProcessing\Exception\UserFacingProcessingException $e) {
			// the backend's own message tells the user what to fix
			$this->assertStringContainsString('Input is too long', $e->getUserFacingMessage());
		}
	}

	public function testRateLimitRejectionUsesFixedUserFacingMessage(): void {
		// a 429 body can carry billing advice or organization IDs that users
		// cannot act on, so it gets the fixed message; the full text stays in
		// the technical message and the logs
		$service = $this->addService([
			'url' => self::SPEECH_BASE,
			'api_key' => self::APIKEY_SPEECH,
			'tts_models' => [self::SPEECH_MODEL],
		]);
		// isCLI=false so the 429 backoff path does not run real sleeps
		$this->openAiApiService = $this->createApiService(
			$this->createMock(AudioTranscodingService::class),
			isCLI: false,
		);
		$this->iClient->method('post')->willThrowException(
			new \GuzzleHttp\Exception\ClientException(
				'Client error',
				new \GuzzleHttp\Psr7\Request('POST', self::SPEECH_BASE . '/audio/speech'),
				new \GuzzleHttp\Psr7\Response(429, ['Content-Type' => 'application/json'], json_encode(['error' => ['message' => 'Organization acme-123 is out of credit, upgrade the plan']])),
			)
		);

		try {
			$this->openAiApiService->requestSpeechCreation(self::TEST_USER1, $service, 'say it', self::SPEECH_MODEL, Application::DEFAULT_SPEECH_VOICE);
			$this->fail('Expected the 429 rejection to surface');
		} catch (\OCP\TaskProcessing\Exception\UserFacingProcessingException $e) {
			$this->assertStringNotContainsString('acme-123', (string)$e->getUserFacingMessage());
			$this->assertStringContainsString('rejected', (string)$e->getUserFacingMessage());
			$this->assertStringContainsString('acme-123', $e->getMessage());
		}
	}

	public function testClientErrorReadsOtherErrorBodyShapes(): void {
		// OpenAI-compatible backends report the reason as `{"error": "..."}`,
		// `{"message": "..."}` or FastAPI-style `{"detail": [{"msg": "..."}]}`
		$service = $this->addService([
			'url' => self::SPEECH_BASE,
			'api_key' => self::APIKEY_SPEECH,
			'tts_models' => [self::SPEECH_MODEL],
		]);
		$exception = static fn (int $status, array $body) => new \GuzzleHttp\Exception\ClientException(
			'Client error',
			new \GuzzleHttp\Psr7\Request('POST', self::SPEECH_BASE . '/audio/speech'),
			new \GuzzleHttp\Psr7\Response($status, ['Content-Type' => 'application/json'], json_encode($body)),
		);
		$this->iClient->method('post')->willReturnOnConsecutiveCalls(
			$this->throwException($exception(400, ['error' => 'the file is corrupted'])),
			$this->throwException($exception(422, ['detail' => [['msg' => 'prompt is required'], ['msg' => 'unknown model']]])),
			$this->throwException($exception(400, ['message' => 'voice is not supported'])),
			$this->throwException($exception(403, ['message' => 'the account has no access'])),
		);

		$call = function () use ($service): void {
			$this->openAiApiService->requestSpeechCreation(self::TEST_USER1, $service, 'say it', self::SPEECH_MODEL, Application::DEFAULT_SPEECH_VOICE);
		};

		try {
			$call();
			$this->fail('Expected the 400 rejection to surface');
		} catch (\OCP\TaskProcessing\Exception\UserFacingProcessingException $e) {
			$this->assertStringContainsString('the file is corrupted', (string)$e->getUserFacingMessage());
		}
		try {
			$call();
			$this->fail('Expected the 422 rejection to surface');
		} catch (\OCP\TaskProcessing\Exception\UserFacingProcessingException $e) {
			$this->assertStringContainsString('prompt is required', (string)$e->getUserFacingMessage());
			$this->assertStringContainsString('unknown model', (string)$e->getUserFacingMessage());
		}
		try {
			$call();
			$this->fail('Expected the 400 rejection to surface');
		} catch (\OCP\TaskProcessing\Exception\UserFacingProcessingException $e) {
			$this->assertStringContainsString('voice is not supported', (string)$e->getUserFacingMessage());
		}
		try {
			$call();
			$this->fail('Expected the 403 rejection to surface');
		} catch (\OCP\TaskProcessing\Exception\UserFacingProcessingException $e) {
			// 403 is about the admin's account, so the fixed message is used
			$this->assertStringNotContainsString('no access', (string)$e->getUserFacingMessage());
			$this->assertStringContainsString('rejected', (string)$e->getUserFacingMessage());
		}
	}

	public function testProviderCatchAllReportsNeutralMessage(): void {
		// failures before any request is sent (locked file, database error)
		// must not be reported as the AI backend being unavailable
		$service = $this->addService([
			'url' => self::SPEECH_BASE,
			'api_key' => self::APIKEY_SPEECH,
			'stt_models' => [self::TRANSCRIPTION_MODEL],
		]);
		$l10n = $this->createMock(\OCP\IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []) => vsprintf($text, $parameters));
		$apiService = $this->createMock(OpenAiAPIService::class);
		$apiService->method('transcribeFile')->willThrowException(new \Exception('database is gone'));
		$provider = new \OCA\OpenAi\TaskProcessing\AudioToTextProvider(
			$apiService,
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$l10n,
			$service,
			self::TRANSCRIPTION_MODEL,
			new TaskUserL10n($this->createMock(\OCP\IUserManager::class), $this->createMock(\OCP\L10N\IFactory::class), $l10n),
		);

		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('isReadable')->willReturn(true);

		try {
			$provider->process(self::TEST_USER1, ['input' => $file], static fn () => null);
			$this->fail('Expected the failure to surface');
		} catch (\OCP\TaskProcessing\Exception\UserFacingProcessingException $e) {
			$this->assertSame('The task could not be processed.', $e->getUserFacingMessage());
		}
	}

	public function testFailedAudioTranscriptionSurfacesTheTaskMessage(): void {
		$taskManager = $this->createMock(\OCP\TaskProcessing\IManager::class);
		$taskManager->method('getAvailableTaskTypes')->willReturn([\OCP\TaskProcessing\TaskTypes\AudioToText::ID => true]);
		$taskManager->method('getTasks')->willReturn([]);
		$failedTask = new \OCP\TaskProcessing\Task(\OCP\TaskProcessing\TaskTypes\AudioToText::ID, [], 'integration_openai', self::TEST_USER1);
		$failedTask->setStatus(\OCP\TaskProcessing\Task::STATUS_FAILED);
		$failedTask->setUserFacingErrorMessage('You have exceeded the transcription quota.');
		$taskManager->method('runTask')->willReturn($failedTask);

		$fileService = new OpenAiFileService(
			$this->createMock(\OCP\Files\IRootFolder::class),
			$taskManager,
			$this->createMock(\Psr\Log\LoggerInterface::class),
			new TaskUserL10n($this->createMock(\OCP\IUserManager::class), $this->createMock(\OCP\L10N\IFactory::class), $this->createMock(\OCP\IL10N::class)),
		);
		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('getMimeType')->willReturn('audio/mpeg');
		$file->method('getSize')->willReturn(5);
		$file->method('getId')->willReturn(42);
		$service = $this->addService(['url' => self::SPEECH_BASE, 'multimodal_audio_enabled' => false]);

		try {
			$fileService->buildFileContentFromFile($file, $service, self::TEST_USER1);
			$this->fail('Expected the failed transcription to surface');
		} catch (\OCP\TaskProcessing\Exception\UserFacingProcessingException $e) {
			// a quota-rejected fallback task tells the user about the limit,
			// not a generic transcription failure
			$this->assertSame('You have exceeded the transcription quota.', $e->getUserFacingMessage());
		}
	}

	private static function clientException(int $status, string $message): \GuzzleHttp\Exception\ClientException {
		return new \GuzzleHttp\Exception\ClientException(
			'Client error',
			new \GuzzleHttp\Psr7\Request('POST', self::TRANSCRIPTION_BASE . '/audio/transcriptions'),
			new \GuzzleHttp\Psr7\Response($status, ['Content-Type' => 'application/json'], json_encode(['error' => ['message' => $message]])),
		);
	}

	public function testRewindUploadStreams(): void {
		$seekable = \GuzzleHttp\Psr7\Utils::streamFor('audio');
		$seekable->getContents();

		$this->assertTrue(OpenAiAPIService::rewindUploadStreams([
			'model' => 'whisper-1',
			'file' => ['name' => 'file', 'contents' => $seekable, 'filename' => 'file.mp3'],
		]));
		$this->assertSame(0, $seekable->tell());

		$this->assertFalse(OpenAiAPIService::rewindUploadStreams([
			'file' => ['name' => 'file', 'contents' => new \GuzzleHttp\Psr7\NoSeekStream(\GuzzleHttp\Psr7\Utils::streamFor('audio'))],
		]));
	}

	public function testProvidersOfDifferentServicesHaveDifferentIds(): void {
		$first = $this->addService(['url' => self::IMAGE_BASE, 'image_models' => [self::IMAGE_MODEL]]);
		$second = $this->addService(['url' => self::SPEECH_BASE, 'image_models' => [self::IMAGE_MODEL]]);

		$makeProvider = fn (ServiceConfig $service) => new TextToImageProvider(
			$this->openAiApiService,
			$this->createMock(\OCP\IL10N::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			\OCP\Server::get(IClientService::class),
			\OCP\Server::get(WatermarkingService::class),
			$service,
			self::IMAGE_MODEL,
			new TaskUserL10n($this->createMock(\OCP\IUserManager::class), $this->createMock(\OCP\L10N\IFactory::class), $this->createMock(\OCP\IL10N::class)),
		);

		$this->assertNotSame($makeProvider($first)->getId(), $makeProvider($second)->getId());
	}

	public function testProviderIdsEndInTheirTaskTypeId(): void {
		$service = $this->addService([
			'url' => self::IMAGE_BASE,
			'text_models' => [self::TEXT_MODEL],
			'image_models' => [self::IMAGE_MODEL],
			'stt_models' => [self::TRANSCRIPTION_MODEL],
			'tts_models' => [self::SPEECH_MODEL],
			'translation_enabled' => true,
			'multimodal_image_enabled' => true,
			'multimodal_audio_enabled' => true,
		]);

		$models = implode('|', array_map(
			static fn (string $model) => preg_quote(TextToImageProvider::slugifyModel($model), '/'),
			[self::TEXT_MODEL, self::IMAGE_MODEL, self::TRANSCRIPTION_MODEL, self::SPEECH_MODEL],
		));
		$prefix = Application::APP_ID . '-' . $service->getId() . '-';

		$checked = 0;
		foreach (\OCP\Server::get(ProviderFactory::class)->getProviders() as $provider) {
			if (!str_starts_with($provider->getId(), $prefix)) {
				// a service another test left behind
				continue;
			}
			// the ID says which service, which model and which task type, and
			// nothing else but the variant of a provider that serves a task
			// type its service already covers
			$taskSlug = TextToImageProvider::slugifyTaskType($provider->getTaskTypeId());
			$this->assertMatchesRegularExpression(
				'/^' . preg_quote($prefix, '/') . '(' . $models . ')-' . preg_quote($taskSlug, '/') . '(-[a-z-]+)?$/',
				$provider->getId(),
			);
			$checked++;
		}
		$this->assertGreaterThan(15, $checked, 'the factory should have built a provider per task type');
	}

	public function testMistralServiceIsRecognisedOnAllEndpoints(): void {
		foreach (['api.mistral.ai', 'api.eu.mistral.ai', 'api.us.mistral.ai'] as $host) {
			$service = $this->addService(['url' => 'https://' . $host . '/v1']);
			$this->assertTrue($service->isUsingMistral());
		}

		$mixedCase = $this->addService(['url' => 'HTTPS://API.MISTRAL.AI/v1']);
		$this->assertTrue($mixedCase->isUsingMistral());

		$lookalike = $this->addService(['url' => 'https://api.mistral.ai.example.test/v1']);
		$this->assertFalse($lookalike->isUsingMistral());

		$other = $this->addService(['url' => self::IMAGE_BASE]);
		$this->assertFalse($other->isUsingMistral());
	}

	public function testEdenAiServiceIsRecognisedOnBothEndpoints(): void {
		$global = $this->addService(['url' => 'https://api.edenai.run/v3']);
		$this->assertTrue($global->isUsingEdenAi());
		$this->assertFalse($global->isUsingOpenAi());

		// the European endpoint only exposes models cleared for EU processing
		$european = $this->addService(['url' => 'https://api.eu.edenai.run/v3']);
		$this->assertTrue($european->isUsingEdenAi());

		$mixedCase = $this->addService(['url' => 'HTTPS://API.EDENAI.RUN/v3']);
		$this->assertTrue($mixedCase->isUsingEdenAi());

		$other = $this->addService(['url' => self::IMAGE_BASE]);
		$this->assertFalse($other->isUsingEdenAi());
	}
}
