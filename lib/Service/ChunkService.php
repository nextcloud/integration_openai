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

		if (!$chunkSize || (mb_strlen($prompt) <= $maxChars)) {
			// Chunking is disabled or prompt is short enough to be a single chunk
			return [$prompt];
		}

		// Split chunk after chunk, so that every part of the input ends up in a
		// chunk whatever characters the text ends with. Each chunk takes as much
		// as possible up to the maximum size, cutting at the best available
		// boundary: paragraph, then sentence, then word, or nowhere.
		$chunks = [];
		$length = mb_strlen($prompt);
		$position = 0;
		while ($length - $position > $maxChars) {
			$splitLength = self::findSplitLength(mb_substr($prompt, $position, $maxChars));
			$chunks[] = mb_substr($prompt, $position, $splitLength);
			$position += $splitLength;
		}
		$chunks[] = mb_substr($prompt, $position);
		return $chunks;
	}

	/**
	 * The number of leading characters of the window to take as one chunk: up
	 * to the last newline it contains, or the last sentence end, or the last
	 * non-word character, or the whole window when there is no boundary.
	 */
	private static function findSplitLength(string $window): int {
		$newlinePosition = mb_strrpos($window, "\n");
		if ($newlinePosition !== false) {
			return $newlinePosition + 1;
		}

		// Sentence ends, including CJK variants (、 。 ！ ？), then any other
		// non-word character. Byte offsets are safe to cut at since matches
		// are aligned on character boundaries.
		$sentenceEndLength = null;
		if (preg_match_all('/[!.?。！？、]/u', $window, $matches, PREG_OFFSET_CAPTURE) !== false && $matches[0] !== []) {
			[$match, $byteOffset] = end($matches[0]);
			$sentenceEndLength = mb_strlen(mb_strcut($window, 0, $byteOffset + strlen($match)));
		}
		if ($sentenceEndLength !== null) {
			return $sentenceEndLength;
		}

		if (preg_match_all('/\W/u', $window, $matches, PREG_OFFSET_CAPTURE) !== false && $matches[0] !== []) {
			[$match, $byteOffset] = end($matches[0]);
			return mb_strlen(mb_strcut($window, 0, $byteOffset + strlen($match)));
		}

		return mb_strlen($window);
	}
}
