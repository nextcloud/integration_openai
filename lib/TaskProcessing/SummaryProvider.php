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
use OCP\TaskProcessing\ShapeEnumValue;
use OCP\TaskProcessing\TaskTypes\TextToTextSummary;

class SummaryProvider implements ISynchronousProvider {
	use ProviderIdentity;

	public const DEFAULT_SYSTEM_PROMPT = 'You are a helpful assistant that summarizes text in the same language as the text. '
		. 'You should only return the summary without any additional information. ';

	public function __construct(
		private OpenAiAPIService $openAiAPIService,
		private IL10N $l,
		private ChunkService $chunkService,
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
		return TextToTextSummary::ID;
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
			'format' => new ShapeDescriptor(
				$this->l->t('Format'),
				$this->l->t('The format of the summary'),
				EShapeType::Enum
			),
			'complexity' => new ShapeDescriptor(
				$this->l->t('Complexity'),
				$this->l->t('The complexity of the summary'),
				EShapeType::Enum
			),
			'max_tokens' => new ShapeDescriptor(
				$this->l->t('Maximum output words'),
				$this->l->t('The maximum number of words/tokens that can be generated in the completion.'),
				EShapeType::Number
			),
		];
	}

	public function getOptionalInputShapeEnumValues(): array {
		return [
			'format' => [
				new ShapeEnumValue($this->l->t('Auto'), 'auto'),
				new ShapeEnumValue($this->l->t('One Sentence'), 'sentence'),
				new ShapeEnumValue($this->l->t('One Paragraph'), 'paragraph'),
				new ShapeEnumValue($this->l->t('Bullet Points'), 'bullet_points')
			],
			'complexity' => [
				new ShapeEnumValue($this->l->t('Simple'), 'simple'),
				new ShapeEnumValue($this->l->t('Medium'), 'medium'),
				new ShapeEnumValue($this->l->t('Complex'), 'complex')
			],
		];
	}

	public function getOptionalInputShapeDefaults(): array {
		return [
			'max_tokens' => $this->service->getMaxTokens(),
			'format' => 'auto',
			'complexity' => 'medium',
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

		$maxTokens = $this->service->getMaxTokens();
		if (isset($input['max_tokens']) && is_int($input['max_tokens'])) {
			$maxTokens = $input['max_tokens'];
		}

		$model = $this->model;

		$prompts = $this->chunkService->chunkSplitPrompt($this->service, $prompt);
		$newNumChunks = count($prompts);
		$progress = 0.0;
		do {
			// Ensure that progress never finishes no matter how many times this loop runs
			$increase = (1.0 - $progress) / 2.0 / (float)$newNumChunks;
			$oldNumChunks = $newNumChunks;
			$running = $reportProgress($progress);
			if (!$running) {
				throw new UserFacingProcessingException('OpenAI/LocalAI task cancelled', userFacingMessage: $this->taskUserL10n->get($userId)->t('The task was cancelled'));
			}

			try {
				$completions = [];

				// Use the admin-configured prompt, then default. Format and complexity appended
				$summarySystemPrompt = $this->service->getSystemPromptSummary();
				if ($summarySystemPrompt === '') {
					$summarySystemPrompt = self::DEFAULT_SYSTEM_PROMPT;
				} else {
					$summarySystemPrompt .= ' ';
				}

				if (isset($input['format'])) {
					if ($input['format'] === 'paragraph') {
						$summarySystemPrompt .= 'Return the summary as a paragraph. ';
					} elseif ($input['format'] === 'bullet_points') {
						$summarySystemPrompt .= 'Return the summary as a list of bullet points. ';
					} elseif ($input['format'] === 'sentence') {
						$summarySystemPrompt .= 'Return the summary as a single sentence. Do not include more than one sentence. ';
					}
				}
				if (isset($input['complexity'])) {
					if ($input['complexity'] === 'complex') {
						$summarySystemPrompt .= 'Use complex language and vocabulary appropriate for an expert in the subject. ';
					} elseif ($input['complexity'] === 'simple') {
						$summarySystemPrompt .= 'Use simple language and vocabulary appropriate for a 5 year old. ';
					}
				}

				if ($this->service->isUsingOpenAi() || $this->service->getChatEndpointEnabled()) {

					foreach ($prompts as $p) {
						$completion = $this->openAiAPIService->createChatCompletion($userId, $this->service, $model, $p, $summarySystemPrompt, null, 1, $maxTokens);
						$completions[] = $completion['messages'];
						$progress += $increase;
						$running = $reportProgress($progress);
						if (!$running) {
							throw new UserFacingProcessingException('OpenAI/LocalAI task cancelled', userFacingMessage: $this->taskUserL10n->get($userId)->t('The task was cancelled'));
						}
					}
				} else {
					$wrapSummaryPrompt = static fn (string $p) => $summarySystemPrompt
						. 'Here is the text to summarize:\n\n' . $p . '\n';

					foreach (array_map($wrapSummaryPrompt, $prompts) as $p) {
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

			// Take only one completion for each chunk and combine them into a single summary (which may be used as the next prompt)
			$completionStrings = array_values(array_filter(
				array_map(fn (array $val): false|string => end($val), $completions),
				fn (false|string $val): bool => $val !== false,
			));
			$summary = implode(' ', $completionStrings);

			$prompts = $this->chunkService->chunkSplitPrompt($this->service, $summary);
			$newNumChunks = count($prompts);
		} while ($oldNumChunks > $newNumChunks);

		$endTime = time();
		$this->openAiAPIService->updateExpTextProcessingTime($endTime - $startTime, $this->service);
		return ['output' => $summary];
	}

}
