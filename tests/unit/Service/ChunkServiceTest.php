<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Tests\Unit\Service;

use OCA\OpenAi\Service\ChunkService;
use OCA\OpenAi\Service\ServiceConfig;
use PHPUnit\Framework\TestCase;

class ChunkServiceTest extends TestCase {
	private ChunkService $chunkService;

	/**
	 * max_tokens = 10 makes outputChunking split at min(chunk_size, 10) * 3 = 30
	 * characters, so the cases can stay compact.
	 */
	private const MAX_CHARS = 30;

	protected function setUp(): void {
		parent::setUp();
		$this->chunkService = new ChunkService();
	}

	private function split(string $text): array {
		$service = ServiceConfig::fromArray('test', ['max_tokens' => 10]);
		return $this->chunkService->chunkSplitPrompt($service, $text, true);
	}

	private function assertLossless(array $chunks, string $input): void {
		$this->assertSame($input, implode('', $chunks), 'concatenating the chunks must give back the full input');
		foreach ($chunks as $chunk) {
			$this->assertLessThanOrEqual(self::MAX_CHARS, mb_strlen($chunk), 'each chunk must fit in the size bound');
		}
	}

	public function testShortTextIsNotSplit(): void {
		$this->assertSame(['short text'], $this->split('short text'));
	}

	public function testNewlineRichTextWithTrailingNewline(): void {
		$input = "aaaa bbbb cccc dddd\neeee ffff gggg hhhh\niiii jjjj kkkk llll\n";
		$this->assertLossless($this->split($input), $input);
	}

	public function testNewlineRichTextWithoutTrailingNewline(): void {
		$input = "aaaa bbbb cccc dddd\neeee ffff gggg hhhh\niiii jjjj";
		$this->assertLossless($this->split($input), $input);
	}

	public function testTailLongerThanOneChunkWithoutNewlines(): void {
		// a newline-rich header, then a long tail without any newline:
		// the tail must go through the finer split levels, not disappear
		$input = "intro line\n" . str_repeat('word ', 30) . 'finalword';
		$this->assertLossless($this->split($input), $input);
	}

	public function testSentencesWithoutFinalPunctuation(): void {
		$input = 'First sentence here! Second sentence follows! Third part has no end';
		$this->assertLossless($this->split($input), $input);
	}

	public function testWordsWithoutFinalSeparator(): void {
		$input = 'aaaaa bbbbb ccccc ddddd eeeee fffff ggggg';
		$this->assertLossless($this->split($input), $input);
	}

	public function testSingleLongWordIsHardSplit(): void {
		$input = str_repeat('a', 100);
		$this->assertLossless($this->split($input), $input);
	}

	public function testMultibyteCharacters(): void {
		$input = "Voilà un texte accentué\n日本語のテキスト。次の文です！第三の文\net-un-final-sans-saut";
		$this->assertLossless($this->split($input), $input);
	}

	public function testNewlineRichTextSplitsAtNewlines(): void {
		$input = "aaaa bbbb cccc dddd\neeee ffff gggg hhhh\niiii jjjj kkkk llll\nmmmm nnnn oooo pppp\n";
		foreach ($this->split($input) as $chunk) {
			$this->assertStringEndsWith("\n", $chunk, 'newline-rich text should split at newline boundaries');
		}
	}

	public function testSingleMultibyteCharInTinyWindow(): void {
		// the whole-character fallback may consume the rest of the input
		// exactly, in which case no empty remainder is appended
		$service = ServiceConfig::fromArray('test', ['max_tokens' => 1]);
		$this->assertSame(['😀'], $this->chunkService->chunkSplitPrompt($service, '😀', true));
	}

	public function testEmptyInput(): void {
		$this->assertSame([''], $this->split(''));
	}

	public function testChunkingDisabledReturnsInputUnchanged(): void {
		$service = ServiceConfig::fromArray('test', ['chunk_size' => 0]);
		$input = str_repeat("aaaa bbbb\n", 20);
		$this->assertSame([$input], $this->chunkService->chunkSplitPrompt($service, $input));
	}

	public function testNegativeOutputLimitFailsPromptly(): void {
		$service = ServiceConfig::fromArray('test', []);
		$this->expectException(\InvalidArgumentException::class);
		$this->chunkService->chunkSplitPrompt($service, 'Hi', true, -1);
	}
}
