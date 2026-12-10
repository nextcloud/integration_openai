<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Tests\Unit\Service;

use OCA\OpenAi\Service\ChunkService;
use OCA\OpenAi\Service\OpenAiAPIService;
use OCA\OpenAi\Service\ServiceConfig;
use OCA\OpenAi\Service\TranslateService;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TranslateServiceTest extends TestCase {
	private ICache&MockObject $cache;
	private OpenAiAPIService&MockObject $openAiAPIService;
	private TranslateService $translateService;

	protected function setUp(): void {
		parent::setUp();
		$this->cache = $this->createMock(ICache::class);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->cache);

		$chunkService = $this->createMock(ChunkService::class);
		$chunkService->method('chunkSplitPrompt')->willReturnCallback(fn ($service, string $text) => [$text]);

		$this->openAiAPIService = $this->createMock(OpenAiAPIService::class);

		$this->translateService = new TranslateService(
			$this->createMock(LoggerInterface::class),
			$this->openAiAPIService,
			$chunkService,
			$cacheFactory,
		);
	}

	private function translate(): string {
		return $this->translateService->translate(new ServiceConfig('s1'), 'Hallo Welt', 'de', 'en', 'model-a', null, 'user1');
	}

	public function testTranslationIsCachedWithTtl(): void {
		$this->cache->method('get')->willReturn(null);
		$this->openAiAPIService->expects($this->once())->method('createChatCompletion')
			->willReturn(['messages' => [json_encode(['translation' => 'Hello world'])]]);
		$this->cache->expects($this->once())->method('set')
			->with($this->anything(), 'Hello world', TranslateService::CACHE_TTL);

		$this->assertSame('Hello world', $this->translate());
	}

	public function testCachedTranslationIsReused(): void {
		$this->cache->method('get')->willReturn('Hello world');
		$this->openAiAPIService->expects($this->never())->method('createChatCompletion');
		$this->cache->expects($this->never())->method('set');

		$this->assertSame('Hello world', $this->translate());
	}
}
