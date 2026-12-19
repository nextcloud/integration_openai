<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\TaskProcessing;

use OCA\OpenAi\Service\ChunkService;
use OCA\OpenAi\Service\OpenAiAPIService;
use OCA\OpenAi\Service\ServiceConfig;
use OCA\OpenAi\Service\TaskUserL10n;
use OCP\IL10N;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use OCP\TaskProcessing\ISynchronousProvider;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\TaskTypes\TextToTextTopics;
use Psr\Log\LoggerInterface;

class TopicsProvider implements ISynchronousProvider {
	use ProviderIdentity;

	public function __construct(
		private OpenAiAPIService $openAiAPIService,
		private IL10N $l,
		private ChunkService $chunkService,
		private LoggerInterface $logger,
		private ServiceConfig $service,
		private string $model,
		private TaskUserL10n $taskUserL10n,
	) {
	}

	public function getId(): string {
		return $this->buildProviderId();
	}

	public function getName(): string {
		return $this->buildProviderName();
	}

	public function getTaskTypeId(): string {
		return TextToTextTopics::ID;
	}

	public function getExpectedRuntime(): int {
		return $this->openAiAPIService->getExpTextProcessingTime($this->service);
	}

	public function getInputShapeEnumValues(): array {
		return [];
	}

	public function getInputShapeDefaults(): array {
		return [];
	}

	public function getOptionalInputShape(): array {
		return [
			'max_tokens' => new ShapeDescriptor(
				$this->l->t('Maximum output words'),
				$this->l->t('The maximum number of words/tokens that can be generated in the completion.'),
				EShapeType::Number
			),
		];
	}

	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}

	public function getOptionalInputShapeDefaults(): array {
		return [
			'max_tokens' => $this->service->getMaxTokens(),
		];
	}

	public function getOutputShapeEnumValues(): array {
		return [];
	}

	public function getOptionalOutputShape(): array {
		return [];
	}

	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}

	public function process(?string $userId, array $input, callable $reportProgress): array {
		$startTime = time();

		if (!isset($input['input']) || !is_string($input['input'])) {
			throw new UserFacingProcessingException('Invalid prompt', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied prompt is invalid'));
		}
		$prompt = $input['input'];

		$maxTokens = null;
		if (isset($input['max_tokens']) && is_int($input['max_tokens'])) {
			$maxTokens = $input['max_tokens'];
		}

		$model = $this->model;
		$prompts = $this->chunkService->chunkSplitPrompt($this->service, $prompt);
		$newNumChunks = count($prompts);
		$progress = 0.0;
		$firstRun = true;
		do {
			// Make sure to run again if there is more than one chunk after the first run to remove duplicates
			$runAgain = $firstRun && $newNumChunks > 1;
			$firstRun = false;

			// Ensure that progress never finishes no matter how many times this loop runs
			$increase = (1.0 - $progress) / (float)$newNumChunks * 0.9;
			$oldNumChunks = $newNumChunks;
			$running = $reportProgress($progress);
			if (!$running) {
				throw new UserFacingProcessingException('OpenAI/LocalAI task cancelled', userFacingMessage: $this->taskUserL10n->get($userId)->t('The task was cancelled'));
			}

			try {
				$completions = [];
				if ($this->service->isUsingOpenAi() || $this->service->getChatEndpointEnabled()) {
					$topicsSystemPrompt = 'Extract topics from the following text. Detect the language of the text. Use the same language as the text. Output only the topics, comma separated.';

					foreach ($prompts as $p) {
						$completion = $this->openAiAPIService->createChatCompletion($userId, $this->service, $model, $p, $topicsSystemPrompt, null, 1, $maxTokens);
						$completions[] = $completion['messages'];
						$progress += $increase;
						$running = $reportProgress($progress);
						if (!$running) {
							throw new UserFacingProcessingException('OpenAI/LocalAI task cancelled', userFacingMessage: $this->taskUserL10n->get($userId)->t('The task was cancelled'));
						}
					}
				} else {
					$wrapTopicsPrompt = function (string $p): string {
						return 'Extract topics from the following text. Detect the language of the text. Use the same language as the text.'
							. 'Output only the topics, comma separated. Here is the text:\n\n' . $p . "\n";
					};

					foreach (array_map($wrapTopicsPrompt, $prompts) as $p) {
						$completions[] = $this->openAiAPIService->createCompletion($userId, $this->service, $p, 1, $model, $maxTokens);
						$progress += $increase;
						$running = $reportProgress($progress);
						if (!$running) {
							throw new UserFacingProcessingException('OpenAI/LocalAI task cancelled', userFacingMessage: $this->taskUserL10n->get($userId)->t('The task was cancelled'));
						}
					}
				}
			} catch (UserFacingProcessingException $e) {
				throw $e;
			} catch (\Throwable $e) {
				throw new UserFacingProcessingException('OpenAI/LocalAI request failed: ' . $e->getMessage(), 0, $e, userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: AI backend is currently not available. Contact your system administrator.', [$this->service->getDisplayName()]));
			}

			// Each prompt chunk should return a non-empty array of completions, this will return false if at least one array is empty
			$allPromptsHaveCompletions = array_reduce($completions, fn (bool $prev, array $next): bool => $prev && count($next), true);
			if (!$allPromptsHaveCompletions) {
				throw new UserFacingProcessingException('No result in OpenAI/LocalAI response.', userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: AI backend did not return a result. It may be temporarily unavailable.', [$this->service->getDisplayName()]));
			}

			// Take only one completion for each chunk and combine them into a completion
			$completionStrings = array_map(fn (array $completions): string => trim(array_pop($completions)), $completions);
			$topics = implode(', ', $completionStrings);

			$prompts = $this->chunkService->chunkSplitPrompt($this->service, $topics);
			$this->logger->error('TopicsProvider(dsadsaads): ' . $topics);
			$newNumChunks = count($prompts);
		} while ($oldNumChunks > $newNumChunks || $runAgain);

		$endTime = time();
		$this->openAiAPIService->updateExpTextProcessingTime($endTime - $startTime, $this->service);
		return ['output' => $topics];
	}
}
