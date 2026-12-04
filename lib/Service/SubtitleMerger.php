<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Service;

/**
 * Joins the subtitles of consecutive audio chunks into one subtitle file
 */
class SubtitleMerger {
	private const TIMESTAMP_PATTERN = '/(?:(\d+):)?(\d{1,2}):(\d{2})[.,](\d{3})/';

	/**
	 * @param list<array{body: string, offset: float}> $parts subtitles of each chunk, with the chunk's start time in seconds
	 * @param string $format 'srt' or 'vtt'
	 */
	public static function merge(array $parts, string $format): string {
		$cues = [];
		foreach ($parts as $part) {
			$body = str_replace(["\r\n", "\r"], "\n", $part['body']);
			foreach (preg_split('/\n\s*\n/', trim($body)) ?: [] as $block) {
				$cue = self::shiftCue($block, $part['offset'], $format);
				if ($cue !== null) {
					$cues[] = $cue;
				}
			}
		}

		if ($format === 'vtt') {
			return "WEBVTT\n\n" . implode('', array_map(static fn (string $cue) => $cue . "\n\n", $cues));
		}
		$result = '';
		foreach ($cues as $index => $cue) {
			$result .= ($index + 1) . "\n" . $cue . "\n\n";
		}
		return $result;
	}

	/**
	 * The cue with its timing line shifted by $offset, without the SRT cue number,
	 * or null if the block is not a cue (a WebVTT header, for example)
	 */
	private static function shiftCue(string $block, float $offset, string $format): ?string {
		$lines = explode("\n", $block);
		foreach ($lines as $i => $line) {
			if (!str_contains($line, '-->')) {
				continue;
			}
			$lines[$i] = preg_replace_callback(
				self::TIMESTAMP_PATTERN,
				static fn (array $m) => self::formatTimestamp(
					(float)((int)$m[1] * 3600 + (int)$m[2] * 60 + (int)$m[3]) + (float)$m[4] / 1000.0 + $offset,
					$format,
				),
				$line,
			) ?? $line;
			// the SRT cue number comes before the timing line and is renumbered when merging
			return implode("\n", $format === 'srt' ? array_slice($lines, $i) : $lines);
		}
		return null;
	}

	private static function formatTimestamp(float $seconds, string $format): string {
		$milliseconds = (int)round($seconds * 1000.0);
		return sprintf(
			'%02d:%02d:%02d%s%03d',
			intdiv($milliseconds, 3_600_000),
			intdiv($milliseconds, 60_000) % 60,
			intdiv($milliseconds, 1000) % 60,
			$format === 'srt' ? ',' : '.',
			$milliseconds % 1000,
		);
	}
}
