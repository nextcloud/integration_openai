<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\TaskProcessing;

use OCA\OpenAi\AppInfo\Application;
use OCA\OpenAi\Service\ChunkService;
use OCA\OpenAi\Service\FileFormatDetector;
use OCA\OpenAi\Service\OpenAiAPIService;
use OCA\OpenAi\Service\ServiceConfig;
use OCA\OpenAi\Service\WatermarkingService;
use OCP\IL10N;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\Exception\ProcessingException;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use OCP\TaskProcessing\FileShaped;
use OCP\TaskProcessing\ISynchronousWatermarkingProvider;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\ShapeEnumValue;
use Psr\Log\LoggerInterface;

class TextToSpeechProvider implements ISynchronousWatermarkingProvider {
	use ProviderIdentity;

	public function __construct(
		private OpenAiAPIService $openAiAPIService,
		private IL10N $l,
		private LoggerInterface $logger,
		private WatermarkingService $watermarkingService,
		private ChunkService $chunkService,
		private ServiceConfig $service,
		private string $model,
	) {
	}

	public function getId(): string {
		return $this->buildProviderId();
	}

	public function getName(): string {
		return $this->buildProviderName();
	}

	public function getTaskTypeId(): string {
		return \OCP\TaskProcessing\TaskTypes\TextToSpeech::ID;
	}

	public function getExpectedRuntime(): int {
		return $this->openAiAPIService->getExpTextProcessingTime($this->service);
	}

	/**
	 * Remove a leading ID3v2 tag, including a possible footer
	 */
	private static function stripLeadingId3v2Tag(string $audio): string {
		if (strlen($audio) < 10 || substr($audio, 0, 3) !== 'ID3') {
			return $audio;
		}
		$sizeBytes = array_values(unpack('C4', substr($audio, 6, 4)));
		$size = ($sizeBytes[0] & 0x7F) << 21 | ($sizeBytes[1] & 0x7F) << 14 | ($sizeBytes[2] & 0x7F) << 7 | ($sizeBytes[3] & 0x7F);
		$tagSize = 10 + $size + ((ord($audio[5]) & 0x10) !== 0 ? 10 : 0);
		if ($tagSize > strlen($audio)) {
			return $audio;
		}
		return substr($audio, $tagSize);
	}

	/**
	 * Remove a trailing 128-byte ID3v1 tag
	 */
	private static function stripTrailingId3v1Tag(string $audio): string {
		if (strlen($audio) >= 128 && substr($audio, -128, 3) === 'TAG') {
			return substr($audio, 0, -128);
		}
		return $audio;
	}

	public function getInputShapeEnumValues(): array {
		return [];
	}

	public function getInputShapeDefaults(): array {
		return [];
	}

	public function getOptionalInputShape(): array {
		return [
			'voice' => new ShapeDescriptor(
				$this->l->t('Voice'),
				$this->l->t('The voice to use'),
				EShapeType::Enum
			),
			'speed' => new ShapeDescriptor(
				$this->l->t('Speed'),
				$this->service->isUsingOpenAi()
					? $this->l->t('Speech speed modifier (Valid values: 0.25-4)')
					: $this->l->t('Speech speed modifier'),
				EShapeType::Number
			)
		];
	}

	public function getOptionalInputShapeEnumValues(): array {
		return [
			'voice' => array_map(
				static fn (string $voice) => new ShapeEnumValue($voice, $voice),
				$this->service->getTtsVoices(),
			),
		];
	}

	public function getOptionalInputShapeDefaults(): array {
		return [
			'voice' => $this->service->getDefaultTtsVoice(),
			'speed' => 1,
		];
	}

	public function getOutputShapeEnumValues(): array {
		return [];
	}

	public function getOptionalOutputShape(): array {
		return [];
	}

	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}

	public function process(?string $userId, array $input, callable $reportProgress, bool $includeWatermark = true): array {

		if (!isset($input['input']) || !is_string($input['input'])) {
			throw new ProcessingException('Invalid prompt');
		}
		$prompt = $input['input'];

		if ($includeWatermark) {
			$prompt .= "\n\n" . $this->l->t('This was generated using Artificial Intelligence.');
		}
		$model = $this->model;

		$voice = isset($input['voice']) && is_string($input['voice'])
			? $input['voice']
			: $this->service->getDefaultTtsVoice();

		$speed = 1;
		if (isset($input['speed']) && is_numeric($input['speed'])) {
			$speed = $input['speed'];
			if ($this->service->isUsingOpenAi()) {
				if ($speed > 4) {
					$speed = 4;
				} elseif ($speed < 0.25) {
					$speed = 0.25;
				}
			}
		}

		try {
			// Inputs longer than the service's speech input limit are synthesized
			// chunk by chunk and the audio parts concatenated. Splitting at
			// sentence boundaries keeps the small pauses between parts natural.
			// A service without a limit gets the whole input in one request.
			$limit = $this->service->getTtsInputLimit();
			$chunks = $limit === null ? [$prompt] : $this->chunkService->splitText($prompt, $limit);
			if (count($chunks) > 1) {
				// Splitting at newlines can produce whitespace-only chunks, for
				// example with an input starting with a blank line. They carry no
				// speech and some servers reject blank input, so they are dropped
				// unless everything is whitespace.
				$textChunks = array_values(array_filter($chunks, static fn (string $chunk) => trim($chunk) !== ''));
				if ($textChunks !== []) {
					$chunks = $textChunks;
				}
			}
			// Reject up front when the chunks to send cannot fit in the
			// remaining quota, so a failed synthesis never consumes the chunks
			// that did complete.
			$charsToSend = array_sum(array_map('mb_strlen', $chunks));
			if ($this->openAiAPIService->isQuotaExceeded($userId, Application::QUOTA_TYPE_SPEECH, $this->service, $charsToSend)) {
				throw new UserFacingProcessingException('Speech generation quota exceeded', userFacingMessage: $this->l->t('The input is too long for your remaining speech generation quota'));
			}
			$audioParts = [];
			foreach ($chunks as $chunkIndex => $chunk) {
				$running = $reportProgress((float)$chunkIndex / (float)count($chunks));
				if (!$running) {
					throw new ProcessingException('OpenAI/LocalAI task cancelled');
				}
				$apiResponse = $this->openAiAPIService->requestSpeechCreation($userId, $this->service, $chunk, $model, $voice, $speed);

				if (!isset($apiResponse['body'])) {
					$this->logger->warning('OpenAI/LocalAI\'s text to speech generation failed: no speech returned');
					throw new ProcessingException('OpenAI/LocalAI\'s text to speech generation failed: no speech returned');
				}
				$part = $apiResponse['body'];
				// Concatenation and tag stripping are only safe for MP3 parts.
				// A service answering another format gets a clear error rather
				// than a concatenated stream that no decoder can read.
				if (count($chunks) > 1 && FileFormatDetector::getAudioExtension($part) !== 'mp3') {
					$this->logger->warning('OpenAI/LocalAI\'s text to speech generation failed: chunked synthesis requires MP3 audio parts');
					throw new ProcessingException('OpenAI/LocalAI\'s text to speech generation failed: chunked synthesis requires MP3 audio parts');
				}
				// Metadata tags of later parts would end up in the middle of the
				// concatenated stream where strict decoders reject them.
				if ($chunkIndex > 0) {
					$part = self::stripLeadingId3v2Tag($part);
				}
				if ($chunkIndex < count($chunks) - 1) {
					$part = self::stripTrailingId3v1Tag($part);
				}
				// An empty part is not speech: either the server returned nothing
				// or the part was only metadata. Concatenating it would silently
				// drop the chunk's audio while its usage is recorded.
				if ($part === '') {
					$this->logger->warning('OpenAI/LocalAI\'s text to speech generation failed: no speech returned');
					throw new ProcessingException('OpenAI/LocalAI\'s text to speech generation failed: no speech returned');
				}
				$audioParts[] = $part;
			}
			$audioData = implode('', $audioParts);
			$audio = $includeWatermark ? $this->watermarkingService->markAudio($audioData) : $audioData;

			return ['speech' => new FileShaped(EShapeType::Audio, $audio, FileFormatDetector::getAudioExtension($audio) ?: 'mp3')];
		} catch (UserFacingProcessingException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$this->logger->warning('OpenAI/LocalAI\'s text to speech generation failed with: ' . $e->getMessage(), ['exception' => $e]);
			throw new ProcessingException('OpenAI/LocalAI\'s text to speech generation failed with: ' . $e->getMessage());
		}
	}
}
