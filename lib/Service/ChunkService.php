<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Service;

/**
 * Helper Service to help with chunking
 */
class ChunkService {
	/**
	 * @param ServiceConfig $service the service the prompt is sent to
	 * @param bool $outputChunking If the output is about the same size as the input so output tokens matter. Ex: translate
	 * @param int|null $maxTokens The maximum number of output tokens if specified by the user
	 * @return array
	 */
	public function chunkSplitPrompt(ServiceConfig $service, string $prompt, bool $outputChunking = false, ?int $maxTokens = null): array {
		$chunkSize = $service->getChunkSize();
		if ($outputChunking) {
			$maxTokens = $maxTokens ?? $service->getMaxTokens();
			$chunkSize = min($chunkSize, $maxTokens);
		}

		// https://platform.openai.com/tokenizer
		// Rough approximation, 1 token is approximately 4 bytes for OpenAI models
		// It's safer to have a lower estimate on the max number of tokens, so consider 3 bytes per token instead of 4 (to account for some multibyte characters)
		$maxChars = $chunkSize * 3;

		if ($chunkSize < 0) {
			// A negative per-task output limit would produce non-positive split windows
			throw new \InvalidArgumentException('Chunk size must not be negative');
		}

		if (!$chunkSize || (strlen($prompt) <= $maxChars)) {
			// Chunking is disabled or prompt is short enough to be a single chunk
			return [$prompt];
		}

		return $this->splitText($prompt, $maxChars);
	}

	/**
	 * Split chunk after chunk, so that every part of the input ends up in a
	 * chunk whatever characters the text ends with. Each chunk takes as much
	 * as possible up to the maximum size, cutting at the best available
	 * boundary: paragraph, then sentence, then word, or nowhere.
	 * Byte offsets: mb_substr/mb_strcut would rescan the string linearly
	 * on every call, and every cut here lands on a character boundary.
	 *
	 * @param string $prompt the text to split
	 * @param int $maxChars the maximum number of bytes per chunk
	 * @return string[]
	 */
	public function splitText(string $prompt, int $maxChars): array {
		if ($maxChars < 1) {
			throw new \InvalidArgumentException('Max chars must be positive');
		}

		$chunks = [];
		$byteLength = strlen($prompt);
		$position = 0;
		while ($byteLength - $position > $maxChars) {
			$splitLength = self::findSplitLength(self::windowBytes($prompt, $position, $maxChars));
			$chunks[] = substr($prompt, $position, $splitLength);
			$position += $splitLength;
		}
		if ($position < $byteLength) {
			$chunks[] = substr($prompt, $position);
		}
		// an input shorter than one chunk, including an empty one, is a single chunk
		return $chunks === [] ? [$prompt] : $chunks;
	}

	/**
	 * Up to $length bytes starting at $offset, ending on a character
	 * boundary. When a single multibyte character straddles the limit, it is
	 * taken whole so that splitting always makes progress.
	 */
	private static function windowBytes(string $prompt, int $offset, int $length): string {
		$window = substr($prompt, $offset, $length);
		$i = strlen($window) - 1;
		while ($i > 0 && (ord($window[$i]) & 0xC0) === 0x80) {
			$i--;
		}
		if ($i >= 0 && strlen($window) > 0) {
			$lead = ord($window[$i]);
			$sequenceLength = $lead >= 0xF0 ? 4 : ($lead >= 0xE0 ? 3 : ($lead >= 0xC0 ? 2 : 1));
			if ($i + $sequenceLength > strlen($window)) {
				$window = substr($window, 0, $i);
			}
		}
		if ($window === '') {
			// a single character larger than the window itself: take it whole
			// so that splitting always makes progress
			$lead = ord($prompt[$offset]);
			$sequenceLength = $lead >= 0xF0 ? 4 : ($lead >= 0xE0 ? 3 : ($lead >= 0xC0 ? 2 : 1));
			$window = substr($prompt, $offset, $sequenceLength);
		}
		return $window;
	}

	/**
	 * The number of leading bytes of the window to take as one chunk: up
	 * to the last newline it contains, or the last sentence end, or the last
	 * non-word character, or the whole window when there is no boundary.
	 */
	private static function findSplitLength(string $window): int {
		$newlinePosition = strrpos($window, "\n");
		if ($newlinePosition !== false) {
			return $newlinePosition + 1;
		}

		if (preg_match_all('/[!.?。！？]/u', $window, $matches, PREG_OFFSET_CAPTURE) !== false && $matches[0] !== []) {
			[$match, $byteOffset] = end($matches[0]);
			return $byteOffset + strlen($match);
		}

		if (preg_match_all('/\W/u', $window, $matches, PREG_OFFSET_CAPTURE) !== false && $matches[0] !== []) {
			[$match, $byteOffset] = end($matches[0]);
			return $byteOffset + strlen($match);
		}

		return strlen($window);
	}
}
