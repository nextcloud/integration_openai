<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Service;

use Generator;
use OCA\OpenAi\AppInfo\Application;
use OCP\Files\File;
use OCP\IAppConfig;
use OCP\IBinaryFinder;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Turns an audio or video file into audio content a speech-to-text API accepts.
 *
 * Files are converted with ffmpeg to compact mono MP3, which keeps everything
 * speech recognition needs, and split into chunks of a length the service
 * accepts. When ffmpeg is not installed, or cannot convert a file, the file is
 * sent as it is.
 */
class AudioTranscodingService {
	/** Constant bitrate of the converted audio, in bits per second */
	public const MP3_BITRATE = 48_000;
	/** Enough to detect the audio format from the magic bytes */
	private const AUDIO_HEADER_BYTES = 16;
	private const CHUNK_LIST_NAME = 'chunks.csv';
	private const FFMPEG_TIMEOUT_SECONDS = 15 * 60;
	private const FFMPEG_MISSING_WARNING_INTERVAL_SECONDS = 24 * 60 * 60;
	private const MAX_LOGGED_STDERR_BYTES = 4096;
	/**
	 * Chunks are cut at MP3 frame boundaries, so audio slightly longer than a
	 * multiple of the chunk length ends in a chunk of a few milliseconds, which
	 * services reject as too short. Kept above the minimum input length of
	 * known providers (0.1s for OpenAI)
	 */
	private const MIN_LAST_CHUNK_SECONDS = 0.2;

	public function __construct(
		private IBinaryFinder $binaryFinder,
		private IConfig $config,
		private ITempManager $tempManager,
		private TaskUserL10n $taskUserL10n,
		private LoggerInterface $logger,
		private IAppConfig $appConfig,
	) {
	}

	/**
	 * Yields the audio to upload, one chunk of at most $chunkSeconds at a time,
	 * as a stream that stays open until the next chunk is requested. Offsets are
	 * the start of each chunk within the source file, in seconds.
	 *
	 * @return Generator<int, array{stream: resource, size: int, extension: string, offset: float}>
	 * @throws UserFacingProcessingException if the file is not audio or video
	 * @throws RuntimeException if the file cannot be opened
	 * @throws \OCP\Files\NotPermittedException|\OCP\Lock\LockedException|\OCP\Files\GenericFileException if the file cannot be read
	 */
	public function prepareForTranscription(File $file, int $chunkSeconds, ?string $userId = null): Generator {
		$mimeType = $file->getMimeType();
		if (!str_starts_with($mimeType, 'video/') && !str_starts_with($mimeType, 'audio/')) {
			throw new UserFacingProcessingException(
				'Invalid input file type ' . $mimeType,
				0,
				null,
				$this->taskUserL10n->get($userId)->t('The input file type is invalid. Only audio or video files are allowed.'),
			);
		}

		$ffmpeg = $this->findFfmpeg();
		if ($ffmpeg === null) {
			$this->warnAboutMissingFfmpeg();
			yield from $this->unconverted($file);
			return;
		}

		$chunks = $this->transcodeToMp3Chunks($file, $ffmpeg, $chunkSeconds);
		try {
			// runs ffmpeg, so that a failed conversion can still fall back to the original file
			$chunks->current();
		} catch (RuntimeException $e) {
			$this->logger->info('Sending ' . $file->getPath() . ' unconverted because it could not be converted');
			yield from $this->unconverted($file);
			return;
		}
		yield from $chunks;
	}

	/**
	 * The file as it is, with its audio format detected from the magic bytes, or else from the file name
	 *
	 * @return Generator<int, array{stream: resource, size: int, extension: string, offset: float}>
	 */
	private function unconverted(File $file): Generator {
		$extension = FileFormatDetector::getAudioExtension($this->readHeader($file))
			?: strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION))
			?: 'mp3';
		$stream = $this->open($file);
		try {
			yield ['stream' => $stream, 'size' => (int)$file->getSize(), 'extension' => $extension, 'offset' => 0.0];
		} finally {
			// the HTTP client may already have closed it
			/** @psalm-suppress RedundantCondition */
			if (is_resource($stream)) {
				fclose($stream);
			}
		}
	}

	private function readHeader(File $file): string {
		$stream = $this->open($file);
		try {
			return (string)fread($stream, self::AUDIO_HEADER_BYTES);
		} finally {
			fclose($stream);
		}
	}

	/**
	 * @return resource
	 */
	private function open(File $file) {
		$stream = $file->fopen('r');
		if ($stream === false) {
			throw new RuntimeException('Could not open ' . $file->getPath());
		}
		return $stream;
	}

	/**
	 * Longest chunk whose converted audio fits into $bytes, in seconds, with
	 * 5% to spare for headers and chunks that run slightly long
	 */
	public static function chunkSecondsFittingInto(int $bytes): int {
		return intdiv($bytes * 8 * 95, self::MP3_BITRATE * 100);
	}

	/**
	 * ffmpeg arguments that write the first audio stream of $input as 16 kHz mono
	 * MP3 chunks of $chunkSeconds named chunk000.mp3, chunk001.mp3, ... into
	 * $outputDir, and list each chunk with its start time in $outputDir/chunks.csv
	 *
	 * @return list<string>
	 */
	public static function getTranscodeArgs(string $input, string $outputDir, int $chunkSeconds): array {
		return [
			'-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
			'-i', $input,
			'-vn', '-map', '0:a:0',
			'-ac', '1', '-ar', '16000',
			'-c:a', 'libmp3lame', '-b:a', (string)intdiv(self::MP3_BITRATE, 1000) . 'k',
			'-f', 'segment', '-segment_time', (string)$chunkSeconds, '-reset_timestamps', '1',
			'-segment_list', $outputDir . '/' . self::CHUNK_LIST_NAME, '-segment_list_type', 'csv',
			$outputDir . '/chunk%03d.mp3',
		];
	}

	/**
	 * @return Generator<int, array{stream: resource, size: int, extension: string, offset: float}>
	 */
	private function transcodeToMp3Chunks(File $file, string $ffmpeg, int $chunkSeconds): Generator {
		$inputPath = $this->tempManager->getTemporaryFile();
		$outputDir = $this->tempManager->getTemporaryFolder();
		try {
			if ($inputPath === false || $outputDir === false) {
				throw new RuntimeException('Could not create temporary files for audio transcoding');
			}
			$outputDir = rtrim($outputDir, '/');
			$this->copyToLocalFile($file, $inputPath);
			$this->runFfmpeg($ffmpeg, self::getTranscodeArgs($inputPath, $outputDir, $chunkSeconds), $file->getPath());
			unlink($inputPath);

			$chunks = $this->readChunkList($outputDir . '/' . self::CHUNK_LIST_NAME);
			if ($chunks === []) {
				throw $this->conversionFailed('ffmpeg produced no output for ' . $file->getPath());
			}
			[, $lastStart, $lastEnd] = $chunks[count($chunks) - 1];
			if (count($chunks) > 1 && $lastEnd - $lastStart < self::MIN_LAST_CHUNK_SECONDS) {
				array_pop($chunks);
			}
			// all chunks are checked before the first is uploaded, so that a broken
			// conversion can still fall back to the original file
			$checkedChunks = [];
			foreach ($chunks as [$name, $offset]) {
				$path = $outputDir . '/' . $name;
				$size = is_file($path) ? filesize($path) : false;
				if ($size === false || $size === 0) {
					throw $this->conversionFailed('ffmpeg produced an empty chunk for ' . $file->getPath());
				}
				$checkedChunks[] = [$path, $size, $offset];
			}
			foreach ($checkedChunks as [$path, $size, $offset]) {
				$stream = fopen($path, 'r');
				if ($stream === false) {
					throw new RuntimeException('Could not open the transcoded chunk ' . $path);
				}
				try {
					yield ['stream' => $stream, 'size' => $size, 'extension' => 'mp3', 'offset' => $offset];
				} finally {
					// the HTTP client may already have closed it
					/** @psalm-suppress RedundantCondition */
					if (is_resource($stream)) {
						fclose($stream);
					}
				}
			}
		} finally {
			if ($inputPath !== false && is_file($inputPath)) {
				unlink($inputPath);
			}
			if ($outputDir !== false && is_dir($outputDir)) {
				foreach (glob($outputDir . '/*') ?: [] as $path) {
					unlink($path);
				}
				rmdir($outputDir);
			}
		}
	}

	/**
	 * @return list<array{string, float, float}> chunk file names with their start and end times in seconds
	 */
	private function readChunkList(string $path): array {
		if (!is_file($path)) {
			return [];
		}
		$handle = fopen($path, 'r');
		if ($handle === false) {
			return [];
		}
		$chunks = [];
		try {
			while (($row = fgetcsv($handle, escape: '')) !== false) {
				if (isset($row[0], $row[1], $row[2]) && $row[0] !== '') {
					$chunks[] = [basename($row[0]), (float)$row[1], (float)$row[2]];
				}
			}
		} finally {
			fclose($handle);
		}
		return $chunks;
	}

	/**
	 * Logs that ffmpeg is missing at most once a day, as every transcription would repeat it.
	 * The time is kept in the app config, which unlike a cache exists on every installation.
	 */
	private function warnAboutMissingFfmpeg(): void {
		$lastWarning = $this->appConfig->getValueInt(Application::APP_ID, 'ffmpeg_missing_warned_at', 0, lazy: true);
		if (time() - $lastWarning < self::FFMPEG_MISSING_WARNING_INTERVAL_SECONDS) {
			return;
		}
		$this->appConfig->setValueInt(Application::APP_ID, 'ffmpeg_missing_warned_at', time(), lazy: true);
		$this->logger->warning(
			'ffmpeg was not found on the server, so audio is transcribed unconverted: long recordings are not split'
			. ' into chunks and video files are only accepted by some services. Install ffmpeg, or set its path'
			. ' in the preview_ffmpeg_path system setting.'
		);
	}

	private function findFfmpeg(): ?string {
		$ffmpeg = $this->config->getSystemValueString('preview_ffmpeg_path', '');
		if ($ffmpeg === '') {
			$ffmpeg = $this->binaryFinder->findBinaryPath('ffmpeg') ?: '';
		}
		return $ffmpeg === '' ? null : $ffmpeg;
	}

	private function copyToLocalFile(File $file, string $path): void {
		$source = $this->open($file);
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
			if (feof($pipes[2])) {
				// stream_select would return at once on a closed pipe
				usleep(100_000);
				continue;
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

	private function conversionFailed(string $reason): RuntimeException {
		$this->logger->warning('Audio transcoding failed: ' . $reason);
		return new RuntimeException($reason);
	}
}
