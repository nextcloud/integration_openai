<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Tests\Unit\Service;

use OCA\OpenAi\Service\ServiceConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ServiceConfigTest extends TestCase {
	public static function transcriptionChunkProvider(): array {
		return [
			'OpenAI by default' => ['', 3958],
			'OpenAI' => ['https://api.openai.com/v1', 3958],
			'Eden AI' => ['https://api.edenai.run/v3', 3958],
			'Eden AI EU' => ['https://api.eu.edenai.run/v3', 3958],
			'Mistral' => ['https://api.mistral.ai/v1', 55 * 60],
			'IONOS' => ['https://openai.inference.de-txl.ionos.com/v1', 9 * 60],
			'OpenRouter' => ['https://openrouter.ai/api/v1', 5 * 60],
			'other service' => ['http://localai:8080/v1', 5 * 60],
		];
	}

	#[DataProvider('transcriptionChunkProvider')]
	public function testTranscriptionChunkSecondsDependOnTheService(string $url, int $expected): void {
		$service = new ServiceConfig('s1', url: $url);

		$this->assertSame($expected, $service->getTranscriptionChunkSeconds());
	}

	public static function transcriptionUploadLimitProvider(): array {
		return [
			'OpenAI by default' => ['', 25 * 1000 * 1000],
			'OpenAI' => ['https://api.openai.com/v1', 25 * 1000 * 1000],
			'Eden AI' => ['https://api.edenai.run/v3', 100 * 1000 * 1000],
			'Eden AI EU' => ['https://api.eu.edenai.run/v3', 100 * 1000 * 1000],
			'IONOS' => ['https://openai.inference.de-txl.ionos.com/v1', 15 * 1024 * 1024],
			'Mistral' => ['https://api.mistral.ai/v1', null],
			'other service' => ['http://localai:8080/v1', null],
		];
	}

	#[DataProvider('transcriptionUploadLimitProvider')]
	public function testTranscriptionUploadLimitDependsOnTheService(string $url, ?int $expected): void {
		$service = new ServiceConfig('s1', url: $url);

		$this->assertSame($expected, $service->getTranscriptionUploadLimitBytes());
	}
}
