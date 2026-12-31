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
		// the footer-present bit is defined for ID3v2.4 only; on a v2.3 tag it
		// is undefined and an encoder setting it must not eat real audio
		$tagSize = 10 + $size + ((ord($audio[3]) === 0x04 && (ord($audio[5]) & 0x10) !== 0) ? 10 : 0);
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

	/**
	 * Remove a leading Xing/Info frame: it indexes one part's frame count
	 * and seek table, so a joined stream must not keep any of them
	 */
	private static function stripLeadingXingFrame(string $audio): string {
		if (strlen($audio) < 8 || ord($audio[0]) !== 0xFF || (ord($audio[1]) & 0xE0) !== 0xE0) {
			return $audio;
		}
		$second = ord($audio[1]);
		$third = ord($audio[2]);
		$version = ($second >> 3) & 0x03;
		$layer = ($second >> 1) & 0x03;
		// version 0b01 is reserved, layer 0b01 is Layer III
		if ($version === 1 || $layer !== 1) {
			return $audio;
		}
		$bitrateIndex = ($third >> 4) & 0x0F;
		$sampleIndex = ($third >> 2) & 0x03;
		if ($bitrateIndex === 0 || $bitrateIndex === 15 || $sampleIndex === 3) {
			return $audio;
		}
		$bitrate = ($version === 3
			? [32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320]
			: [8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160])[$bitrateIndex - 1] * 1000;
		$sampleRate = [44100, 48000, 32000][$sampleIndex];
		if ($version === 2) {
			$sampleRate /= 2;
		} elseif ($version === 0) {
			$sampleRate /= 4;
		}
		$fourth = ord($audio[3]);
		// the channel mode sits in the fourth header byte, and the marker's
		// offset counts from the frame start, header included
		$mono = (($fourth >> 6) & 0x03) === 0x03;
		$sideInfo = $version === 3 ? ($mono ? 17 : 32) : ($mono ? 9 : 17);
		// a clear protection bit means a 2-byte CRC-16 sits between the header
		// and the side information (e.g. lame --protect); LAME subtracts those
		// bytes back when writing the tag (VbrTag.c), so CRC files place the
		// marker at either the shifted or the unprotected offset
		$offsets = ($second & 0x01) === 0 ? [4 + 2 + $sideInfo, 4 + $sideInfo] : [4 + $sideInfo];
		$found = false;
		foreach ($offsets as $xingOffset) {
			$marker = substr($audio, $xingOffset, 4);
			if ($marker === 'Xing' || $marker === 'Info') {
				$found = true;
				break;
			}
		}
		if (!$found) {
			return $audio;
		}
		$frameLength = intdiv(($version === 3 ? 144 : 72) * $bitrate, $sampleRate) + (($third >> 1) & 0x01);
		if ($frameLength > strlen($audio)) {
			return $audio;
		}
		return substr($audio, $frameLength);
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
			// a single character wider than the limit cannot fit in any
			// request: sent anyway, it would be rejected by the service
			if ($limit !== null) {
				foreach ($chunks as $chunk) {
					if (strlen($chunk) > $limit) {
						throw new ProcessingException('OpenAI/LocalAI\'s text to speech generation failed: a character of the input is wider than the configured speech input limit');
					}
				}
			}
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
			// Reject up front when the chunks to send exceed the remaining
			// quota, so a run that cannot finish does not charge for the
			// part that would have completed before hitting the limit.
			$charsToSend = array_sum(array_map('mb_strlen', $chunks));
			// probe exhaustion without the planned units first: a user with
			// nothing left gets the exhaustion message rather than a length
			// complaint that even the shortest input would trigger
			if ($this->openAiAPIService->isQuotaExceeded($userId, Application::QUOTA_TYPE_SPEECH, $this->service)) {
				throw new UserFacingProcessingException('Speech generation quota exceeded', userFacingMessage: $this->l->t('Speech generation quota exceeded'));
			}
			if ($this->openAiAPIService->isQuotaExceeded($userId, Application::QUOTA_TYPE_SPEECH, $this->service, $charsToSend)) {
				throw new UserFacingProcessingException('Speech generation quota exceeded', userFacingMessage: $this->l->t('The input is too long for your remaining speech generation quota'));
			}
			$audioParts = [];
			// The validator runs before the request's characters are recorded
			// against the speech quota, so a rejected part is not charged.
			$audioValidator = function (?string $part) use ($chunks): void {
				if ($part === null) {
					$this->logger->warning('OpenAI/LocalAI\'s text to speech generation failed: no speech returned');
					throw new ProcessingException('OpenAI/LocalAI\'s text to speech generation failed: no speech returned');
				}
				// An empty part is not speech: either the server returned nothing
				// or the part was only metadata — a tag signature alone passes
				// format detection, so the check discounts the tags whichever
				// chunk produced them. Concatenating such a part would silently
				// drop the chunk's audio.
				if (self::stripTrailingId3v1Tag(self::stripLeadingXingFrame(self::stripLeadingId3v2Tag($part))) === '') {
					$this->logger->warning('OpenAI/LocalAI\'s text to speech generation failed: no speech returned');
					throw new ProcessingException('OpenAI/LocalAI\'s text to speech generation failed: no speech returned');
				}
				// Concatenation and tag stripping are only safe for MP3 parts.
				// A service answering another format gets a clear error rather
				// than a concatenated stream that no decoder can read. The
				// check looks past the leading tag, which the detector reads
				// as MP3 whatever audio actually follows.
				if (count($chunks) > 1 && FileFormatDetector::getAudioExtension(self::stripLeadingId3v2Tag($part)) !== 'mp3') {
					$this->logger->warning('OpenAI/LocalAI\'s text to speech generation failed: chunked synthesis requires MP3 audio parts');
					throw new ProcessingException('OpenAI/LocalAI\'s text to speech generation failed: chunked synthesis requires MP3 audio parts');
				}
			};
			foreach ($chunks as $chunkIndex => $chunk) {
				$running = $reportProgress((float)$chunkIndex / (float)count($chunks));
				if (!$running) {
					throw new ProcessingException('OpenAI/LocalAI task cancelled');
				}
				$apiResponse = $this->openAiAPIService->requestSpeechCreation($userId, $this->service, $chunk, $model, $voice, $speed, $audioValidator);
				$part = $apiResponse['body'];
				if (count($chunks) > 1) {
					// Metadata tags of later parts would end up in the middle of
					// the concatenated stream where strict decoders reject them;
					// the first part keeps its leading tag as the file's
					// metadata. Every part's leading Xing/Info frame indexes
					// only that part's frames — kept at a join it both reports
					// a wrong duration and plays as a frame of silence.
					$untagged = self::stripLeadingId3v2Tag($part);
					$tagLength = strlen($part) - strlen($untagged);
					$audioFrames = self::stripLeadingXingFrame($untagged);
					$part = $chunkIndex === 0 ? substr($part, 0, $tagLength) . $audioFrames : $audioFrames;
					if ($chunkIndex < count($chunks) - 1) {
						$part = self::stripTrailingId3v1Tag($part);
					}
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
