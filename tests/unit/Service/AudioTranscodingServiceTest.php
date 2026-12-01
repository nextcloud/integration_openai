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
	private IBinaryFinder&MockObject $binaryFinder;
	private IConfig&MockObject $config;
	private AudioTranscodingService $service;
	/** @var list<string> */
	private array $tempFiles = [];

	protected function setUp(): void {
		parent::setUp();
		$this->binaryFinder = $this->createMock(IBinaryFinder::class);
		$this->config = $this->createMock(IConfig::class);
		$this->config->method('getSystemValueString')->willReturn('');
		$tempManager = $this->createMock(ITempManager::class);
		$tempManager->method('getTemporaryFile')->willReturnCallback(function (string $postFix = '') {
			$base = tempnam(sys_get_temp_dir(), 'oc_openai_test');
			$this->tempFiles[] = $base;
			$this->tempFiles[] = $base . $postFix;
			return $base . $postFix;
		});
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->service = new AudioTranscodingService(
			$this->binaryFinder, $this->config, $tempManager, $l10n, $this->createMock(LoggerInterface::class),
		);
	}

	protected function tearDown(): void {
		foreach ($this->tempFiles as $path) {
			@unlink($path);
		}
		parent::tearDown();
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

	public static function smallAudioProvider(): array {
		return [
			'detected from content' => ["ID3\x04" . str_repeat("\0", 16), 'recording.bin', 'mp3'],
			'detected wav' => ["RIFF\0\0\0\0WAVEfmt ", 'recording.mp3', 'wav'],
			'from file name' => ['unknown bytes', 'recording.WEBM', 'webm'],
			'fallback' => ['unknown bytes', 'recording', 'mp3'],
		];
	}

	/**
	 * @dataProvider smallAudioProvider
	 */
	public function testSmallAudioIsSentAsIs(string $content, string $name, string $expectedExtension): void {
		$this->binaryFinder->expects($this->never())->method('findBinaryPath');

		$result = $this->service->prepareForTranscription($this->createFile('audio/mpeg', $content, $name));

		$this->assertSame($content, $result['content']);
		$this->assertSame($expectedExtension, $result['extension']);
	}

	public function testNonMediaFileIsRejected(): void {
		$file = $this->createFile('application/pdf', '%PDF', 'doc.pdf');
		$file->expects($this->never())->method('getContent');

		$this->expectException(UserFacingProcessingException::class);
		$this->service->prepareForTranscription($file);
	}

	public function testSmallVideoIsSentAsIsWithoutFfmpeg(): void {
		$this->binaryFinder->method('findBinaryPath')->with('ffmpeg')->willReturn(false);

		$result = $this->service->prepareForTranscription($this->createFile('video/webm', 'webm bytes', 'recording.webm'));

		$this->assertSame('webm bytes', $result['content']);
		$this->assertSame('webm', $result['extension']);
	}

	public static function tooLargeProvider(): array {
		return [
			'video' => ['video/mp4'],
			'audio' => ['audio/wav'],
		];
	}

	/**
	 * @dataProvider tooLargeProvider
	 */
	public function testLargeFileWithoutFfmpegFails(string $mimeType): void {
		$this->binaryFinder->method('findBinaryPath')->with('ffmpeg')->willReturn(false);
		$file = $this->createFile($mimeType, 'data', 'input', AudioTranscodingService::MAX_UPLOAD_SIZE_BYTES + 1);
		$file->expects($this->never())->method('getContent');

		try {
			$this->service->prepareForTranscription($file);
			$this->fail('Expected a user facing exception');
		} catch (UserFacingProcessingException $e) {
			$this->assertStringContainsString('ffmpeg', $e->getUserFacingMessage());
		}
	}

	public function testConfiguredFfmpegPathTakesPrecedence(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->with('preview_ffmpeg_path', '')->willReturn('/nonexistent/ffmpeg');
		$this->binaryFinder->expects($this->never())->method('findBinaryPath');
		$service = new AudioTranscodingService(
			$this->binaryFinder, $config, $this->createConfiguredMock(ITempManager::class, ['getTemporaryFile' => false]),
			$this->createMock(IL10N::class), $this->createMock(LoggerInterface::class),
		);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Could not create temporary files');
		$service->prepareForTranscription($this->createFile('video/mp4', 'data', 'input.mp4'));
	}

	public function testTranscodeArgs(): void {
		$this->assertSame(
			[
				'-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
				'-i', '/tmp/in',
				'-vn', '-map', '0:a:0',
				'-ac', '1', '-ar', '16000',
				'-c:a', 'libmp3lame', '-b:a', '48k',
				'/tmp/out.mp3',
			],
			AudioTranscodingService::getTranscodeArgs('/tmp/in', '/tmp/out.mp3'),
		);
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

		$result = $this->service->prepareForTranscription($this->createFile('video/mp4', $video, 'clip.mp4'));

		$this->assertSame('mp3', $result['extension']);
		$this->assertSame('mp3', FileFormatDetector::getAudioExtension($result['content']));
		$this->assertLessThan(strlen($video), strlen($result['content']));
	}

	public function testVideoWithoutAudioFails(): void {
		$ffmpeg = $this->findFfmpegOrSkip();
		$video = $this->generateVideo($ffmpeg, []);

		$this->expectException(UserFacingProcessingException::class);
		$this->service->prepareForTranscription($this->createFile('video/mp4', $video, 'silent.mp4'));
	}
}
