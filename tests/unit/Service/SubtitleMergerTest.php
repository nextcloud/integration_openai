<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Tests\Unit\Service;

use OCA\OpenAi\Service\SubtitleMerger;
use PHPUnit\Framework\TestCase;

class SubtitleMergerTest extends TestCase {
	public function testSrtCuesAreShiftedAndRenumbered(): void {
		$parts = [
			['body' => "1\n00:00:00,000 --> 00:00:02,000\nHello\n\n2\n00:00:02,000 --> 00:00:04,500\nworld\n", 'offset' => 0.0],
			['body' => "1\r\n00:00:01,250 --> 00:00:03,000\r\nsecond\r\nline\r\n", 'offset' => 3599.5],
		];

		$this->assertSame(
			"1\n00:00:00,000 --> 00:00:02,000\nHello\n\n"
			. "2\n00:00:02,000 --> 00:00:04,500\nworld\n\n"
			. "3\n01:00:00,750 --> 01:00:02,500\nsecond\nline\n\n",
			SubtitleMerger::merge($parts, 'srt'),
		);
	}

	public function testVttKeepsOneHeaderAndShiftsShortTimestamps(): void {
		$parts = [
			['body' => "WEBVTT\n\n00:00.000 --> 00:01.500\nHello\n", 'offset' => 0.0],
			['body' => "WEBVTT\n\n00:00:00.200 --> 00:00:01.000 align:start\nworld\n", 'offset' => 1200.024],
		];

		$this->assertSame(
			"WEBVTT\n\n"
			. "00:00:00.000 --> 00:00:01.500\nHello\n\n"
			. "00:20:00.224 --> 00:20:01.024 align:start\nworld\n\n",
			SubtitleMerger::merge($parts, 'vtt'),
		);
	}

	public function testBlankLinesWithSpacesSeparateCues(): void {
		$parts = [
			['body' => "1\n00:00:00,000 --> 00:00:01,000\nHello\n \n2\n00:00:01,000 --> 00:00:02,000\nworld\n", 'offset' => 60.0],
		];

		$this->assertSame(
			"1\n00:01:00,000 --> 00:01:01,000\nHello\n\n2\n00:01:01,000 --> 00:01:02,000\nworld\n\n",
			SubtitleMerger::merge($parts, 'srt'),
		);
	}

	public function testChunksWithoutSpeechAreSkipped(): void {
		$parts = [
			['body' => "1\n00:00:00,000 --> 00:00:01,000\nHello\n", 'offset' => 0.0],
			['body' => '', 'offset' => 1200.0],
			['body' => "1\n00:00:00,000 --> 00:00:01,000\nagain\n", 'offset' => 2400.0],
		];

		$this->assertSame(
			"1\n00:00:00,000 --> 00:00:01,000\nHello\n\n2\n00:40:00,000 --> 00:40:01,000\nagain\n\n",
			SubtitleMerger::merge($parts, 'srt'),
		);
	}
}
