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
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TranslateServiceTest extends TestCase {
	private function buildService(ICache $cache, OpenAiAPIService $api): TranslateService {
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);
		return new TranslateService(
			$this->createMock(LoggerInterface::class),
			$api,
			new ChunkService(),
			$cacheFactory,
		);
	}

	public function testTranslationIsCachedWithFiniteTtl(): void {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(null);

		$api = $this->createMock(OpenAiAPIService::class);
		$api->method('createChatCompletion')->willReturn(
			['messages' => [json_encode(['translation' => 'bonjour'])]]
		);

		// an explicit TTL keeps the entry from living forever on backends
		// where a 0 TTL means "no expiry" (e.g. Memcached)
		$cache->expects($this->once())->method('set')
			->with('en/fr/' . md5('hello'), 'bonjour', ICache::DEFAULT_TTL);

		$service = $this->buildService($cache, $api);
		$this->assertSame(
			'bonjour',
			$service->translate(new ServiceConfig('s1'), 'hello', 'en', 'fr', 'some-model', null, 'user1'),
		);
	}

	public function testCachedTranslationSkipsTheProvider(): void {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn('cached value');

		$api = $this->createMock(OpenAiAPIService::class);
		$api->expects($this->never())->method('createChatCompletion');
		$api->expects($this->never())->method('createCompletion');
		$cache->expects($this->never())->method('set');

		$service = $this->buildService($cache, $api);
		$this->assertSame(
			'cached value',
			$service->translate(new ServiceConfig('s1'), 'hello', 'en', 'fr', 'some-model', null, 'user1'),
		);
	}
}
