<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Service;

use OCP\Files\File;
use OCP\IBinaryFinder;
use OCP\IConfig;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Turns an audio or video file into audio content a speech-to-text API accepts.
 *
 * Audio files within the upload limit are sent as they are. Video files and
 * audio files above the limit are converted with ffmpeg to compact mono MP3,
 * which keeps everything speech recognition needs. Without ffmpeg, video files
 * within the limit are sent as they are.
 */
class AudioTranscodingService {
	/** Upload limit of the OpenAI transcription API */
	public const MAX_UPLOAD_SIZE_BYTES = 25 * 1000 * 1000;
	private const FFMPEG_TIMEOUT_SECONDS = 15 * 60;
	private const MAX_LOGGED_STDERR_BYTES = 4096;

	public function __construct(
		private IBinaryFinder $binaryFinder,
		private IConfig $config,
		private ITempManager $tempManager,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{content: string, extension: string}
	 * @throws UserFacingProcessingException if the file is not audio or video, or cannot be converted
	 * @throws \OCP\Files\NotPermittedException|\OCP\Lock\LockedException|\OCP\Files\GenericFileException if the file cannot be read
	 */
	public function prepareForTranscription(File $file): array {
		$mimeType = $file->getMimeType();
		$isVideo = str_starts_with($mimeType, 'video/');
		if (!$isVideo && !str_starts_with($mimeType, 'audio/')) {
			throw new UserFacingProcessingException(
				'Invalid input file type ' . $mimeType,
				0,
				null,
				$this->l10n->t('The input file type is invalid. Only audio or video files are allowed.'),
			);
		}

		$withinLimit = $file->getSize() <= self::MAX_UPLOAD_SIZE_BYTES;
		if (!$isVideo && $withinLimit) {
			return $this->asIs($file);
		}

		$ffmpeg = $this->findFfmpeg();
		if ($ffmpeg === null) {
			if ($withinLimit) {
				return $this->asIs($file);
			}
			$this->logger->warning('ffmpeg was not found on the server, files over 25 MB cannot be transcribed');
			throw new UserFacingProcessingException(
				'ffmpeg not found',
				0,
				null,
				$this->l10n->t('Files over 25 MB can only be transcribed if ffmpeg is installed on the server. Contact your system administrator.'),
			);
		}

		return ['content' => $this->transcodeToMp3($file, $ffmpeg), 'extension' => 'mp3'];
	}

	/**
	 * @return array{content: string, extension: string}
	 */
	private function asIs(File $file): array {
		$content = $file->getContent();
		$extension = FileFormatDetector::getAudioExtension($content)
			?: strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION))
			?: 'mp3';
		return ['content' => $content, 'extension' => $extension];
	}

	/**
	 * ffmpeg arguments that write the first audio stream of $input as 16 kHz mono MP3 to $output
	 *
	 * @return list<string>
	 */
	public static function getTranscodeArgs(string $input, string $output): array {
		return [
			'-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
			'-i', $input,
			'-vn', '-map', '0:a:0',
			'-ac', '1', '-ar', '16000',
			'-c:a', 'libmp3lame', '-b:a', '48k',
			$output,
		];
	}

	private function transcodeToMp3(File $file, string $ffmpeg): string {
		$inputPath = $this->tempManager->getTemporaryFile();
		$outputPath = $this->tempManager->getTemporaryFile('.mp3');
		if ($inputPath === false || $outputPath === false) {
			throw new RuntimeException('Could not create temporary files for audio transcoding');
		}
		try {
			$this->copyToLocalFile($file, $inputPath);
			$this->runFfmpeg($ffmpeg, self::getTranscodeArgs($inputPath, $outputPath), $file->getPath());

			$outputSize = filesize($outputPath);
			if ($outputSize === false || $outputSize === 0) {
				throw $this->conversionFailed('ffmpeg produced no output for ' . $file->getPath());
			}
			if ($outputSize > self::MAX_UPLOAD_SIZE_BYTES) {
				throw new UserFacingProcessingException(
					'Transcoded audio is still too large: ' . $outputSize . ' bytes',
					0,
					null,
					$this->l10n->t('The audio is too long to be transcribed. A maximum of about 70 minutes is supported.'),
				);
			}
			$content = file_get_contents($outputPath);
			if ($content === false) {
				throw new RuntimeException('Could not read the transcoded audio');
			}
			return $content;
		} finally {
			@unlink($inputPath);
			@unlink($outputPath);
		}
	}

	private function findFfmpeg(): ?string {
		$ffmpeg = $this->config->getSystemValueString('preview_ffmpeg_path', '');
		if ($ffmpeg === '') {
			$ffmpeg = $this->binaryFinder->findBinaryPath('ffmpeg') ?: '';
		}
		return $ffmpeg === '' ? null : $ffmpeg;
	}

	private function copyToLocalFile(File $file, string $path): void {
		$source = $file->fopen('r');
		if ($source === false) {
			throw new RuntimeException('Could not open ' . $file->getPath());
		}
		$target = fopen($path, 'w');
		if ($target === false) {
			fclose($source);
			throw new RuntimeException('Could not open temporary file ' . $path);
		}
		try {
			if (stream_copy_to_stream($source, $target) === false) {
				throw new RuntimeException('Could not copy ' . $file->getPath() . ' to a temporary file');
			}
		} finally {
			fclose($source);
			fclose($target);
		}
	}

	/**
	 * @param list<string> $args
	 */
	private function runFfmpeg(string $ffmpeg, array $args, string $sourcePath): void {
		$process = proc_open(
			[$ffmpeg, ...$args],
			[0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
			$pipes,
		);
		if ($process === false) {
			throw $this->conversionFailed('Could not start ffmpeg at ' . $ffmpeg);
		}

		stream_set_blocking($pipes[2], false);
		$stderr = '';
		$deadline = time() + self::FFMPEG_TIMEOUT_SECONDS;
		while (true) {
			$status = proc_get_status($process);
			$stderr = substr($stderr . stream_get_contents($pipes[2]), -self::MAX_LOGGED_STDERR_BYTES);
			if (!$status['running']) {
				break;
			}
			if (time() >= $deadline) {
				proc_terminate($process, 9);
				fclose($pipes[2]);
				proc_close($process);
				throw $this->conversionFailed('ffmpeg timed out after ' . self::FFMPEG_TIMEOUT_SECONDS . ' seconds on ' . $sourcePath);
			}
			$read = [$pipes[2]];
			$write = null;
			$except = null;
			stream_select($read, $write, $except, 1);
		}
		fclose($pipes[2]);
		proc_close($process);

		if ($status['exitcode'] !== 0) {
			throw $this->conversionFailed('ffmpeg failed on ' . $sourcePath . ' with exit code ' . $status['exitcode'] . ': ' . trim($stderr));
		}
	}

	private function conversionFailed(string $reason): UserFacingProcessingException {
		$this->logger->warning('Audio transcoding failed: ' . $reason);
		return new UserFacingProcessingException(
			$reason,
			0,
			null,
			$this->l10n->t('Could not extract the audio from the input file.'),
		);
	}
}
