<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Tests\Unit\Service;

use OCA\OpenAi\Service\AudioTranscodingService;
use OCA\OpenAi\Service\FileFormatDetector;
use OCP\Files\File;
use OCP\IBinaryFinder;
use OCP\IConfig;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AudioTranscodingServiceTest extends TestCase {
	private const ADTS_AAC = "\xFF\xF1\x50\x80\x00\x1F\xFC";

	private IBinaryFinder&MockObject $binaryFinder;
	private ITempManager&MockObject $tempManager;
	private AudioTranscodingService $service;
	/** @var list<string> */
	private array $tempFiles = [];
	/** @var list<string> */
	private array $tempFolders = [];

	protected function setUp(): void {
		parent::setUp();
		$this->binaryFinder = $this->createMock(IBinaryFinder::class);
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
		return new AudioTranscodingService(
			$this->binaryFinder, $config, $tempManager ?? $this->tempManager, $l10n, $this->createMock(LoggerInterface::class),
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
		$file->method('getContent')->willReturn($content);
		$file->method('fopen')->willReturnCallback(static function () use ($content) {
			$stream = fopen('php://memory', 'r+');
			fwrite($stream, $content);
			rewind($stream);
			return $stream;
		});
		return $file;
	}

	/**
	 * @return list<array{content: string, extension: string, offset: float}>
	 */
	private function prepare(File $file, ?AudioTranscodingService $service = null, int $chunkSeconds = 300): array {
		return iterator_to_array(($service ?? $this->service)->prepareForTranscription($file, $chunkSeconds), false);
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
			'large video' => ['video/mp4', 'mp4 bytes', 'clip.mp4', AudioTranscodingService::MAX_UPLOAD_SIZE_BYTES + 1, 'mp4'],
			'large audio' => ['audio/wav', 'wav bytes', 'long.wav', AudioTranscodingService::MAX_UPLOAD_SIZE_BYTES + 1, 'wav'],
			'unusual format' => ['audio/aac', self::ADTS_AAC, 'memo.aac', null, 'aac'],
			'unknown format' => ['audio/x-unknown', 'unknown bytes', 'recording', null, 'mp3'],
		];
	}

	/**
	 * @dataProvider unconvertedWithoutFfmpegProvider
	 */
	public function testFileIsSentUnconvertedWithoutFfmpeg(string $mimeType, string $content, string $name, ?int $size, string $expectedExtension): void {
		$this->binaryFinder->method('findBinaryPath')->with('ffmpeg')->willReturn(false);

		$chunks = $this->prepare($this->createFile($mimeType, $content, $name, $size));

		$this->assertSame([['content' => $content, 'extension' => $expectedExtension, 'offset' => 0.0]], $chunks);
	}

	public function testVeryLargeFileWithoutFfmpegFails(): void {
		$this->binaryFinder->method('findBinaryPath')->with('ffmpeg')->willReturn(false);
		$file = $this->createFile('video/mp4', 'mp4 bytes', 'huge.mp4', AudioTranscodingService::MAX_UNCONVERTED_SIZE_BYTES + 1);
		$file->expects($this->never())->method('getContent');

		try {
			$this->prepare($file);
			$this->fail('Expected a user facing exception');
		} catch (UserFacingProcessingException $e) {
			$this->assertStringContainsString('ffmpeg', $e->getUserFacingMessage());
		}
	}

	public function testConfiguredFfmpegPathTakesPrecedence(): void {
		$this->binaryFinder->expects($this->never())->method('findBinaryPath');
		$service = $this->createService(
			'/nonexistent/ffmpeg',
			$this->createConfiguredMock(ITempManager::class, ['getTemporaryFile' => false, 'getTemporaryFolder' => false]),
		);
		$file = $this->createFile('video/mp4', 'data', 'input.mp4', AudioTranscodingService::MAX_UPLOAD_SIZE_BYTES + 1);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Could not create temporary files');
		$this->prepare($file, $service);
	}

	public function testChunkSecondsFittingInto(): void {
		// 25 MB of 48 kbit/s MP3 is 4166 seconds, minus 5%
		$this->assertSame(3958, AudioTranscodingService::chunkSecondsFittingInto(25 * 1000 * 1000));
		$this->assertLessThan(
			AudioTranscodingService::MAX_UPLOAD_SIZE_BYTES,
			AudioTranscodingService::chunkSecondsFittingInto(AudioTranscodingService::MAX_UPLOAD_SIZE_BYTES) * AudioTranscodingService::MP3_BITRATE / 8,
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

	/**
	 * @dataProvider smallAudioProvider
	 */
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
		foreach ($this->tempFolders as $folder) {
			$this->assertDirectoryDoesNotExist($folder);
		}
	}

	public static function failedConversionProvider(): array {
		return [
			'ffmpeg fails' => ['echo boom >&2; exit 1', 'exit code 1: boom'],
			'no output' => ['exit 0', 'ffmpeg produced no output'],
			'empty chunk' => ['printf "chunk000.mp3,0.0,1.0\n" > "$dir/chunks.csv"; : > "$dir/chunk000.mp3"', 'ffmpeg produced an empty chunk'],
		];
	}

	/**
	 * @dataProvider failedConversionProvider
	 */
	public function testFailedConversionOfLargeFileFails(string $script, string $expectedReason): void {
		$service = $this->createServiceWithFakeFfmpeg($script);
		$file = $this->createFile('audio/wav', 'wav bytes', 'long.wav', AudioTranscodingService::MAX_UPLOAD_SIZE_BYTES + 1);

		try {
			$this->prepare($file, $service);
			$this->fail('Expected a user facing exception');
		} catch (UserFacingProcessingException $e) {
			$this->assertStringContainsString($expectedReason, $e->getMessage());
			$this->assertSame('Could not extract the audio from the input file.', $e->getUserFacingMessage());
		}
		foreach ($this->tempFolders as $folder) {
			$this->assertDirectoryDoesNotExist($folder);
		}
	}

	/**
	 * @dataProvider failedConversionProvider
	 */
	public function testFailedConversionOfSmallFileFallsBackToTheOriginal(string $script): void {
		$service = $this->createServiceWithFakeFfmpeg($script);

		$chunks = $this->prepare($this->createFile('video/mp4', 'mp4 bytes', 'clip.mp4'), $service);

		$this->assertSame([['content' => 'mp4 bytes', 'extension' => 'mp4', 'offset' => 0.0]], $chunks);
	}

	public function testTemporaryFileIsRemovedWhenTheFolderCannotBeCreated(): void {
		$inputPath = tempnam(sys_get_temp_dir(), 'oc_openai_test');
		$this->tempFiles[] = $inputPath;
		$tempManager = $this->createConfiguredMock(ITempManager::class, ['getTemporaryFile' => $inputPath, 'getTemporaryFolder' => false]);
		$service = $this->createService('/nonexistent/ffmpeg', $tempManager);
		$file = $this->createFile('video/mp4', 'mp4 bytes', 'clip.mp4', AudioTranscodingService::MAX_UPLOAD_SIZE_BYTES + 1);

		try {
			$this->prepare($file, $service);
			$this->fail('Expected a runtime exception');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('Could not create temporary files', $e->getMessage());
		}
		$this->assertFileDoesNotExist($inputPath);
	}

	public function testUnreadableLargeFileFails(): void {
		$service = $this->createServiceWithFakeFfmpeg('exit 0');
		$file = $this->createMock(File::class);
		$file->method('getMimeType')->willReturn('video/mp4');
		$file->method('getSize')->willReturn(AudioTranscodingService::MAX_UPLOAD_SIZE_BYTES + 1);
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
			$this->assertLessThan(AudioTranscodingService::MAX_UPLOAD_SIZE_BYTES, strlen($chunk['content']));
			$this->assertEqualsWithDelta($i * $chunkSeconds, $chunk['offset'], 1);
		}
		foreach ($this->tempFolders as $folder) {
			$this->assertDirectoryDoesNotExist($folder);
		}
	}

	public function testSmallVideoWithoutAudioIsSentUnconverted(): void {
		$ffmpeg = $this->findFfmpegOrSkip();
		$video = $this->generateVideo($ffmpeg, []);

		$chunks = $this->prepare($this->createFile('video/mp4', $video, 'silent.mp4'));

		$this->assertSame([['content' => $video, 'extension' => 'mp4', 'offset' => 0.0]], $chunks);
	}
}
