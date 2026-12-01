<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Service;

use Generator;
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
 * Files are converted with ffmpeg to compact mono MP3, which keeps everything
 * speech recognition needs, and split into chunks of a length the service
 * accepts. When ffmpeg is not installed, or cannot
 * convert a file within the upload limit, the file is sent as it is.
 */
class AudioTranscodingService {
	/** Upload limit of the OpenAI transcription API */
	public const MAX_UPLOAD_SIZE_BYTES = 25 * 1000 * 1000;
	/** Constant bitrate of the converted audio, in bits per second */
	public const MP3_BITRATE = 48_000;
	/** Largest file sent unconverted when ffmpeg is missing, as it is held in memory for the upload */
	public const MAX_UNCONVERTED_SIZE_BYTES = 200 * 1000 * 1000;
	private const CHUNK_LIST_NAME = 'chunks.csv';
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
	 * Yields the audio to upload, one chunk of at most $chunkSeconds at a time.
	 * Offsets are the start of each chunk within the source file, in seconds.
	 *
	 * @return Generator<int, array{content: string, extension: string, offset: float}>
	 * @throws UserFacingProcessingException if the file is not audio or video, or cannot be converted
	 * @throws \OCP\Files\NotPermittedException|\OCP\Lock\LockedException|\OCP\Files\GenericFileException if the file cannot be read
	 */
	public function prepareForTranscription(File $file, int $chunkSeconds): Generator {
		$mimeType = $file->getMimeType();
		if (!str_starts_with($mimeType, 'video/') && !str_starts_with($mimeType, 'audio/')) {
			throw new UserFacingProcessingException(
				'Invalid input file type ' . $mimeType,
				0,
				null,
				$this->l10n->t('The input file type is invalid. Only audio or video files are allowed.'),
			);
		}

		$withinLimit = $file->getSize() <= self::MAX_UPLOAD_SIZE_BYTES;
		$ffmpeg = $this->findFfmpeg();
		if ($ffmpeg === null) {
			if ($file->getSize() > self::MAX_UNCONVERTED_SIZE_BYTES) {
				$this->logger->warning('ffmpeg was not found on the server, ' . $file->getPath() . ' is too large to be transcribed unconverted');
				throw new UserFacingProcessingException(
					'ffmpeg not found',
					0,
					null,
					$this->l10n->t('Files over 200 MB can only be transcribed if ffmpeg is installed on the server. Contact your system administrator.'),
				);
			}
			if (!$withinLimit) {
				$this->logger->warning('ffmpeg was not found on the server, sending ' . $file->getPath() . ' unconverted although it exceeds the upload limit of most services');
			}
			yield $this->unconverted($file);
			return;
		}

		$chunks = $this->transcodeToMp3Chunks($file, $ffmpeg, $chunkSeconds);
		try {
			// runs ffmpeg, so that a failed conversion can still fall back to the original file
			$chunks->current();
		} catch (UserFacingProcessingException|RuntimeException $e) {
			if (!$withinLimit) {
				throw $e;
			}
			$this->logger->info('Sending ' . $file->getPath() . ' unconverted because it could not be converted');
			yield $this->unconverted($file);
			return;
		}
		yield from $chunks;
	}

	/**
	 * The file as it is, with its audio format detected from the magic bytes, or else from the file name
	 *
	 * @return array{content: string, extension: string, offset: float}
	 */
	private function unconverted(File $file): array {
		$content = $file->getContent();
		$extension = FileFormatDetector::getAudioExtension($content)
			?: strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION))
			?: 'mp3';
		return ['content' => $content, 'extension' => $extension, 'offset' => 0.0];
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
	 * @return Generator<int, array{content: string, extension: string, offset: float}>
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
			foreach ($chunks as [$name, $offset]) {
				$content = file_get_contents($outputDir . '/' . $name);
				if ($content === false || $content === '') {
					throw $this->conversionFailed('ffmpeg produced an empty chunk for ' . $file->getPath());
				}
				yield ['content' => $content, 'extension' => 'mp3', 'offset' => $offset];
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
	 * @return list<array{string, float}> chunk file names and their start times in seconds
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
				if (isset($row[0], $row[1]) && $row[0] !== '') {
					$chunks[] = [basename($row[0]), (float)$row[1]];
				}
			}
		} finally {
			fclose($handle);
		}
		return $chunks;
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
