<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Tests\Unit\Service;

use OCA\OpenAi\Service\AudioTranscodingService;
use OCA\OpenAi\Service\FileFormatDetector;
use OCA\OpenAi\Service\TaskUserL10n;
use OCP\Files\File;
use OCP\IAppConfig;
use OCP\IBinaryFinder;
use OCP\IConfig;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AudioTranscodingServiceTest extends TestCase {
	private const ADTS_AAC = "\xFF\xF1\x50\x80\x00\x1F\xFC";

	private IBinaryFinder&MockObject $binaryFinder;
	private ITempManager&MockObject $tempManager;
	private LoggerInterface&MockObject $logger;
	private IAppConfig&MockObject $appConfig;
	/** @var array<string, int> */
	private array $appConfigValues = [];
	private AudioTranscodingService $service;
	/** @var list<string> */
	private array $tempFiles = [];
	/** @var list<string> */
	private array $tempFolders = [];
	/** @var list<resource> */
	private array $yieldedStreams = [];
	/** @var list<int> */
	private array $yieldedSizes = [];

	protected function setUp(): void {
		parent::setUp();
		$this->binaryFinder = $this->createMock(IBinaryFinder::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getValueInt')->willReturnCallback(
			fn (string $app, string $key, int $default) => $this->appConfigValues[$key] ?? $default,
		);
		$this->appConfig->method('setValueInt')->willReturnCallback(function (string $app, string $key, int $value): bool {
			$this->appConfigValues[$key] = $value;
			return true;
		});
		$this->tempManager = $this->createMock(ITempManager::class);
		$this->tempManager->method('getTemporaryFile')->willReturnCallback(function (string $postFix = '') {
			$base = tempnam(sys_get_temp_dir(), 'oc_openai_test');
			$this->tempFiles[] = $base;
			$this->tempFiles[] = $base . $postFix;
			return $base . $postFix;
		});
		$this->tempManager->method('getTemporaryFolder')->willReturnCallback(function () {
			$dir = tempnam(sys_get_temp_dir(), 'oc_openai_test');
			unlink($dir);
			mkdir($dir);
			$this->tempFiles[] = $dir;
			$this->tempFolders[] = $dir;
			return $dir;
		});
		$this->service = $this->createService('');
	}

	protected function tearDown(): void {
		foreach ($this->tempFiles as $path) {
			if (is_dir($path)) {
				array_map('unlink', glob($path . '/*') ?: []);
				rmdir($path);
			} elseif (is_file($path)) {
				unlink($path);
			}
		}
		parent::tearDown();
	}

	private function createService(string $ffmpegPath, ?ITempManager $tempManager = null): AudioTranscodingService {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->with('preview_ffmpeg_path', '')->willReturn($ffmpegPath);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$taskUserL10n = new TaskUserL10n($this->createMock(IUserManager::class), $this->createMock(IFactory::class), $l10n);
		return new AudioTranscodingService(
			$this->binaryFinder, $config, $tempManager ?? $this->tempManager, $taskUserL10n, $this->logger, $this->appConfig,
		);
	}

	/**
	 * A service whose ffmpeg is a shell script. The script can use $dir, the
	 * folder ffmpeg is asked to write the chunks and the chunk list to.
	 */
	private function createServiceWithFakeFfmpeg(string $script): AudioTranscodingService {
		$path = tempnam(sys_get_temp_dir(), 'oc_openai_test');
		$this->tempFiles[] = $path;
		file_put_contents($path, "#!/bin/sh\nfor last; do :; done\ndir=$(dirname \"\$last\")\n" . $script . "\n");
		chmod($path, 0755);
		$this->binaryFinder->expects($this->never())->method('findBinaryPath');
		return $this->createService($path);
	}

	private function createFile(string $mimeType, string $content, string $name, ?int $size = null): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getMimeType')->willReturn($mimeType);
		$file->method('getSize')->willReturn($size ?? strlen($content));
		$file->method('getName')->willReturn($name);
		$file->method('getPath')->willReturn('/user/files/' . $name);
		$file->method('fopen')->willReturnCallback(static function () use ($content) {
			$stream = fopen('php://memory', 'r+');
			fwrite($stream, $content);
			rewind($stream);
			return $stream;
		});
		return $file;
	}

	/**
	 * Reads each chunk while it is current, as its stream is closed when the next one is requested
	 *
	 * @return list<array{content: string, extension: string, offset: float}>
	 */
	private function prepare(File $file, ?AudioTranscodingService $service = null, int $chunkSeconds = 300): array {
		$chunks = [];
		foreach (($service ?? $this->service)->prepareForTranscription($file, $chunkSeconds) as $chunk) {
			$this->yieldedStreams[] = $chunk['stream'];
			$this->yieldedSizes[] = $chunk['size'];
			$chunks[] = ['content' => stream_get_contents($chunk['stream']), 'extension' => $chunk['extension'], 'offset' => $chunk['offset']];
		}
		return $chunks;
	}

	private function assertYieldedStreamsAreClosed(): void {
		foreach ($this->yieldedStreams as $stream) {
			$this->assertFalse(is_resource($stream));
		}
	}

	public function testNonMediaFileIsRejected(): void {
		$file = $this->createFile('application/pdf', '%PDF', 'doc.pdf');
		$file->expects($this->never())->method('getContent');

		$this->expectException(UserFacingProcessingException::class);
		$this->prepare($file);
	}

	public static function unconvertedWithoutFfmpegProvider(): array {
		return [
			'mp3 detected from content' => ['audio/mpeg', "ID3\x04" . str_repeat("\0", 16), 'recording.bin', null, 'mp3'],
			'wav detected from content' => ['audio/wav', "RIFF\0\0\0\0WAVEfmt ", 'recording.mp3', null, 'wav'],
			'format from file name' => ['audio/webm', 'unknown bytes', 'recording.WEBM', null, 'webm'],
			'small video' => ['video/webm', 'webm bytes', 'recording.webm', null, 'webm'],
			'large video' => ['video/mp4', 'mp4 bytes', 'clip.mp4', 26 * 1000 * 1000, 'mp4'],
			'large audio' => ['audio/wav', 'wav bytes', 'long.wav', 26 * 1000 * 1000, 'wav'],
			'huge video' => ['video/mp4', 'mp4 bytes', 'huge.mp4', 2 * 1000 * 1000 * 1000, 'mp4'],
			'unusual format' => ['audio/aac', self::ADTS_AAC, 'memo.aac', null, 'aac'],
			'unknown format' => ['audio/x-unknown', 'unknown bytes', 'recording', null, 'mp3'],
		];
	}

	#[DataProvider('unconvertedWithoutFfmpegProvider')]
	public function testFileIsSentUnconvertedWithoutFfmpeg(string $mimeType, string $content, string $name, ?int $size, string $expectedExtension): void {
		$this->binaryFinder->method('findBinaryPath')->with('ffmpeg')->willReturn(false);
		$file = $this->createFile($mimeType, $content, $name, $size);
		$file->expects($this->never())->method('getContent');

		$chunks = $this->prepare($file);

		$this->assertSame([['content' => $content, 'extension' => $expectedExtension, 'offset' => 0.0]], $chunks);
		$this->assertSame([$size ?? strlen($content)], $this->yieldedSizes);
		$this->assertYieldedStreamsAreClosed();
	}

	public function testMissingFfmpegIsLoggedOnceADay(): void {
		$this->binaryFinder->method('findBinaryPath')->with('ffmpeg')->willReturn(false);
		$this->logger->expects($this->exactly(2))->method('warning')->with($this->stringContains('ffmpeg was not found'));

		$this->prepare($this->createFile('audio/mpeg', 'first', 'first.mp3'));
		$this->prepare($this->createFile('audio/mpeg', 'second', 'second.mp3'));
		// a day later
		$this->appConfigValues['ffmpeg_missing_warned_at'] -= 24 * 60 * 60;
		$this->prepare($this->createFile('audio/mpeg', 'third', 'third.mp3'));
	}

	public function testConfiguredFfmpegPathTakesPrecedence(): void {
		$this->binaryFinder->expects($this->never())->method('findBinaryPath');
		$service = $this->createService(
			'/nonexistent/ffmpeg',
			$this->createConfiguredMock(ITempManager::class, ['getTemporaryFile' => false, 'getTemporaryFolder' => false]),
		);
		$this->logger->expects($this->once())->method('info')->with($this->stringContains('unconverted'));

		$chunks = $this->prepare($this->createFile('video/mp4', 'data', 'input.mp4'), $service);

		$this->assertSame([['content' => 'data', 'extension' => 'mp4', 'offset' => 0.0]], $chunks);
	}

	public function testChunkSecondsFittingInto(): void {
		// 25 MB of 48 kbit/s MP3 is 4166 seconds, minus 5%
		$this->assertSame(3958, AudioTranscodingService::chunkSecondsFittingInto(25 * 1000 * 1000));
		$this->assertLessThan(
			25 * 1000 * 1000,
			AudioTranscodingService::chunkSecondsFittingInto(25 * 1000 * 1000) * AudioTranscodingService::MP3_BITRATE / 8,
		);
	}

	public function testTranscodeArgs(): void {
		$this->assertSame(
			[
				'-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
				'-i', '/tmp/in',
				'-vn', '-map', '0:a:0',
				'-ac', '1', '-ar', '16000',
				'-c:a', 'libmp3lame', '-b:a', '48k',
				'-f', 'segment', '-segment_time', '540', '-reset_timestamps', '1',
				'-segment_list', '/tmp/out/chunks.csv', '-segment_list_type', 'csv',
				'/tmp/out/chunk%03d.mp3',
			],
			AudioTranscodingService::getTranscodeArgs('/tmp/in', '/tmp/out', 540),
		);
	}

	public static function smallAudioProvider(): array {
		return [
			'common format' => ['audio/mpeg', "ID3\x04" . str_repeat("\0", 16), 'recording.mp3'],
			'unusual format' => ['audio/aac', self::ADTS_AAC, 'memo.aac'],
		];
	}

	#[DataProvider('smallAudioProvider')]
	public function testSmallAudioIsConvertedWithFfmpeg(string $mimeType, string $content, string $name): void {
		$service = $this->createServiceWithFakeFfmpeg(
			'printf "chunk000.mp3,0.000000,1.000000\n" > "$dir/chunks.csv"; printf converted > "$dir/chunk000.mp3"',
		);

		$chunks = $this->prepare($this->createFile($mimeType, $content, $name), $service);

		$this->assertSame([['content' => 'converted', 'extension' => 'mp3', 'offset' => 0.0]], $chunks);
	}

	public function testChunksAreYieldedWithTheirOffsets(): void {
		$service = $this->createServiceWithFakeFfmpeg(
			'printf "chunk000.mp3,0.000000,540.024000\nchunk001.mp3,540.024000,600.000000\n" > "$dir/chunks.csv"; '
			. 'printf first > "$dir/chunk000.mp3"; printf second > "$dir/chunk001.mp3"',
		);

		$chunks = $this->prepare($this->createFile('video/mp4', 'mp4 bytes', 'clip.mp4'), $service);

		$this->assertSame([
			['content' => 'first', 'extension' => 'mp3', 'offset' => 0.0],
			['content' => 'second', 'extension' => 'mp3', 'offset' => 540.024],
		], $chunks);
		$this->assertSame([5, 6], $this->yieldedSizes);
		$this->assertYieldedStreamsAreClosed();
		foreach ($this->tempFolders as $folder) {
			$this->assertDirectoryDoesNotExist($folder);
		}
	}

	public function testTooShortLastChunkIsDropped(): void {
		$service = $this->createServiceWithFakeFfmpeg(
			'printf "chunk000.mp3,0.000000,10.008000\nchunk001.mp3,10.008000,20.016000\nchunk002.mp3,20.016000,20.079750\n" > "$dir/chunks.csv"; '
			. 'printf first > "$dir/chunk000.mp3"; printf second > "$dir/chunk001.mp3"; printf tail > "$dir/chunk002.mp3"',
		);

		$chunks = $this->prepare($this->createFile('video/mp4', 'mp4 bytes', 'clip.mp4'), $service, 10);

		$this->assertSame([
			['content' => 'first', 'extension' => 'mp3', 'offset' => 0.0],
			['content' => 'second', 'extension' => 'mp3', 'offset' => 10.008],
		], $chunks);
		foreach ($this->tempFolders as $folder) {
			$this->assertDirectoryDoesNotExist($folder);
		}
	}

	public function testLastChunkAboveMinimumIsKept(): void {
		$service = $this->createServiceWithFakeFfmpeg(
			'printf "chunk000.mp3,0.000000,10.008000\nchunk001.mp3,10.008000,20.016000\nchunk002.mp3,20.016000,20.516000\n" > "$dir/chunks.csv"; '
			. 'printf first > "$dir/chunk000.mp3"; printf second > "$dir/chunk001.mp3"; printf tail > "$dir/chunk002.mp3"',
		);

		$chunks = $this->prepare($this->createFile('video/mp4', 'mp4 bytes', 'clip.mp4'), $service, 10);

		$this->assertSame([
			['content' => 'first', 'extension' => 'mp3', 'offset' => 0.0],
			['content' => 'second', 'extension' => 'mp3', 'offset' => 10.008],
			['content' => 'tail', 'extension' => 'mp3', 'offset' => 20.016],
		], $chunks);
	}

	public function testShortAudioInASingleChunkIsKept(): void {
		$service = $this->createServiceWithFakeFfmpeg(
			'printf "chunk000.mp3,0.000000,0.500000\n" > "$dir/chunks.csv"; printf short > "$dir/chunk000.mp3"',
		);

		$chunks = $this->prepare($this->createFile('audio/mpeg', 'mp3 bytes', 'short.mp3'), $service);

		$this->assertSame([['content' => 'short', 'extension' => 'mp3', 'offset' => 0.0]], $chunks);
	}

	public static function failedConversionProvider(): array {
		return [
			'ffmpeg fails' => ['echo boom >&2; exit 1', 'exit code 1: boom'],
			'no output' => ['exit 0', 'ffmpeg produced no output'],
			'empty chunk' => ['printf "chunk000.mp3,0.0,1.0\n" > "$dir/chunks.csv"; : > "$dir/chunk000.mp3"', 'ffmpeg produced an empty chunk'],
			'later chunk empty' => [
				'printf "chunk000.mp3,0.0,1.0\nchunk001.mp3,1.0,2.0\n" > "$dir/chunks.csv"; printf first > "$dir/chunk000.mp3"; : > "$dir/chunk001.mp3"',
				'ffmpeg produced an empty chunk',
			],
		];
	}

	#[DataProvider('failedConversionProvider')]
	public function testFailedConversionFallsBackToTheOriginal(string $script, string $expectedReason): void {
		$service = $this->createServiceWithFakeFfmpeg($script);
		$this->logger->expects($this->exactly(2))->method('warning')->with($this->stringContains($expectedReason));

		foreach ([null, 26 * 1000 * 1000] as $size) {
			$chunks = $this->prepare($this->createFile('video/mp4', 'mp4 bytes', 'clip.mp4', $size), $service);

			$this->assertSame([['content' => 'mp4 bytes', 'extension' => 'mp4', 'offset' => 0.0]], $chunks);
		}
		foreach ($this->tempFolders as $folder) {
			$this->assertDirectoryDoesNotExist($folder);
		}
	}

	public function testFfmpegClosingItsErrorOutputEarlyDoesNotKeepTheCpuBusy(): void {
		$service = $this->createServiceWithFakeFfmpeg(
			'exec 2>&-; sleep 1; printf "chunk000.mp3,0.0,1.0\n" > "$dir/chunks.csv"; printf converted > "$dir/chunk000.mp3"',
		);
		$cpuSeconds = static function (): float {
			$usage = getrusage();
			return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6 + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
		};

		$before = $cpuSeconds();
		$chunks = $this->prepare($this->createFile('video/mp4', 'mp4 bytes', 'clip.mp4'), $service);

		$this->assertSame([['content' => 'converted', 'extension' => 'mp3', 'offset' => 0.0]], $chunks);
		$this->assertLessThan(0.5, $cpuSeconds() - $before);
	}

	public function testTemporaryFileIsRemovedWhenTheFolderCannotBeCreated(): void {
		$inputPath = tempnam(sys_get_temp_dir(), 'oc_openai_test');
		$this->tempFiles[] = $inputPath;
		$tempManager = $this->createConfiguredMock(ITempManager::class, ['getTemporaryFile' => $inputPath, 'getTemporaryFolder' => false]);
		$service = $this->createService('/nonexistent/ffmpeg', $tempManager);

		$chunks = $this->prepare($this->createFile('video/mp4', 'mp4 bytes', 'clip.mp4'), $service);

		$this->assertSame([['content' => 'mp4 bytes', 'extension' => 'mp4', 'offset' => 0.0]], $chunks);
		$this->assertFileDoesNotExist($inputPath);
	}

	public function testUnreadableFileFails(): void {
		$service = $this->createServiceWithFakeFfmpeg('exit 0');
		$file = $this->createMock(File::class);
		$file->method('getMimeType')->willReturn('video/mp4');
		$file->method('getSize')->willReturn(26 * 1000 * 1000);
		$file->method('getPath')->willReturn('/user/files/clip.mp4');
		$file->method('fopen')->willReturn(false);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Could not open /user/files/clip.mp4');
		$this->prepare($file, $service);
	}

	private function findFfmpegOrSkip(): string {
		$ffmpeg = trim((string)shell_exec('command -v ffmpeg'));
		if ($ffmpeg === '') {
			$this->markTestSkipped('ffmpeg is not installed');
		}
		$this->binaryFinder->method('findBinaryPath')->with('ffmpeg')->willReturn($ffmpeg);
		return $ffmpeg;
	}

	/**
	 * @param list<string> $inputArgs ffmpeg input and codec arguments for the generated video
	 */
	private function generateVideo(string $ffmpeg, array $inputArgs): string {
		$base = tempnam(sys_get_temp_dir(), 'oc_openai_test');
		$path = $base . '.mp4';
		array_push($this->tempFiles, $base, $path);
		exec(
			implode(' ', array_map('escapeshellarg', [
				$ffmpeg, '-nostdin', '-loglevel', 'error', '-y',
				'-f', 'lavfi', '-i', 'testsrc=duration=1:size=64x64:rate=5',
				...$inputArgs,
				'-c:v', 'mpeg4', $path,
			])),
			$output,
			$exitCode,
		);
		if ($exitCode !== 0) {
			$this->markTestSkipped('Could not generate a test video with ffmpeg');
		}
		return (string)file_get_contents($path);
	}

	public function testVideoIsTranscodedToMp3(): void {
		$ffmpeg = $this->findFfmpegOrSkip();
		$video = $this->generateVideo($ffmpeg, ['-f', 'lavfi', '-i', 'sine=duration=1', '-c:a', 'aac', '-shortest']);

		$chunks = $this->prepare($this->createFile('video/mp4', $video, 'clip.mp4'));

		$this->assertCount(1, $chunks);
		$this->assertSame('mp3', $chunks[0]['extension']);
		$this->assertSame(0.0, $chunks[0]['offset']);
		$this->assertSame('mp3', FileFormatDetector::getAudioExtension($chunks[0]['content']));
		$this->assertLessThan(strlen($video), strlen($chunks[0]['content']));
	}

	public function testLongAudioIsSplitIntoChunks(): void {
		$ffmpeg = $this->findFfmpegOrSkip();
		$base = tempnam(sys_get_temp_dir(), 'oc_openai_test');
		$path = $base . '.wav';
		array_push($this->tempFiles, $base, $path);
		$chunkSeconds = 60;
		$duration = 2 * $chunkSeconds + 30;
		exec(implode(' ', array_map('escapeshellarg', [
			$ffmpeg, '-nostdin', '-loglevel', 'error', '-y',
			'-f', 'lavfi', '-i', 'sine=duration=' . $duration . ':sample_rate=8000',
			'-c:a', 'pcm_u8', $path,
		])), $output, $exitCode);
		if ($exitCode !== 0) {
			$this->markTestSkipped('Could not generate test audio with ffmpeg');
		}

		$chunks = $this->prepare($this->createFile('video/mp4', (string)file_get_contents($path), 'long.wav'), null, $chunkSeconds);

		$this->assertCount(3, $chunks);
		foreach ($chunks as $i => $chunk) {
			$this->assertSame('mp3', FileFormatDetector::getAudioExtension($chunk['content']));
			$this->assertLessThan(25 * 1000 * 1000, strlen($chunk['content']));
			$this->assertEqualsWithDelta($i * $chunkSeconds, $chunk['offset'], 1);
		}
		foreach ($this->tempFolders as $folder) {
			$this->assertDirectoryDoesNotExist($folder);
		}
	}

	public function testAudioOfAnExactMultipleOfTheChunkLengthHasNoTinyLastChunk(): void {
		$ffmpeg = $this->findFfmpegOrSkip();
		$base = tempnam(sys_get_temp_dir(), 'oc_openai_test');
		$path = $base . '.wav';
		array_push($this->tempFiles, $base, $path);
		exec(implode(' ', array_map('escapeshellarg', [
			$ffmpeg, '-nostdin', '-loglevel', 'error', '-y',
			'-f', 'lavfi', '-i', 'sine=duration=20:sample_rate=8000',
			'-c:a', 'pcm_u8', $path,
		])), $output, $exitCode);
		if ($exitCode !== 0) {
			$this->markTestSkipped('Could not generate test audio with ffmpeg');
		}

		$chunks = $this->prepare($this->createFile('audio/wav', (string)file_get_contents($path), 'exact.wav'), null, 10);

		$this->assertCount(2, $chunks);
	}

	public function testSmallVideoWithoutAudioIsSentUnconverted(): void {
		$ffmpeg = $this->findFfmpegOrSkip();
		$video = $this->generateVideo($ffmpeg, []);

		$chunks = $this->prepare($this->createFile('video/mp4', $video, 'silent.mp4'));

		$this->assertSame([['content' => $video, 'extension' => 'mp4', 'offset' => 0.0]], $chunks);
	}
}
