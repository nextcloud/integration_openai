<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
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
use OCP\TaskProcessing\IProvider;
use OCP\TaskProcessing\ISynchronousOptionsAwareProvider;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\SynchronousProviderOptions;
use OCP\TaskProcessing\TaskTypes\TextToTextImprove;

class TextToTextImproveProvider implements IProvider, ISynchronousOptionsAwareProvider {
	use ProviderIdentity;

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
		return TextToTextImprove::ID;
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
		return [
			'reasoning' => new ShapeDescriptor(
				$this->l->t('Reasoning content'),
				$this->l->t('The model reasoning behind the output'),
				EShapeType::Text,
			),
		];
	}

	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}

	public function process(
		?string $userId, array $input, callable $reportProgress, SynchronousProviderOptions $options = new SynchronousProviderOptions(),
	): array {
		$reportOutput = $options->getReportIntermediateOutput();
		$preferStreaming = $options->getPreferStreaming();
		$startTime = time();

		if (
			!isset($input['input']) || !is_string($input['input'])
		) {
			throw new UserFacingProcessingException('Invalid input', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied input is invalid'));
		}
		$textInput = $input['input'];

		if (!isset($input['instructions']) || !is_string($input['instructions'])) {
			throw new UserFacingProcessingException('Invalid instructions', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied input is invalid'));
		}

		$instructions = $input['instructions'];

		$maxTokens = null;
		if (isset($input['max_tokens']) && is_int($input['max_tokens'])) {
			$maxTokens = $input['max_tokens'];
		}

		$model = $this->model;
		$chunks = $this->chunkService->chunkSplitPrompt($this->service, $textInput, true, $maxTokens);
		$fullOutput = '';
		$fullReasoning = '';
		$increase = 1.0 / (float)count($chunks);
		$progress = 0.0;
		$streamedOutput = '';
		$streamedReasoning = '';

		foreach ($chunks as $chunk) {
			$prompt = 'Improve the following text based on the provided instructions. Use the same language as the original text. Output only the improved text.'
				. "\n\n*INSTRUCTIONS*:\n$instructions\n\n*TEXT*:\n\n$chunk\n\n"
				. 'Do not mention the used language in your output. Here is your improved text in the same language:';
			try {
				if ($this->service->isUsingOpenAi() || $this->service->getChatEndpointEnabled()) {
					if ($preferStreaming) {
						$chunks = $this->openAiAPIService->createStreamedChatCompletion($userId, $this->service, $model, $prompt, null, null, 1, $maxTokens);
						$time = microtime(true);
						foreach ($chunks as $chunk) {
							if (!in_array($chunk['kind'] ?? null, ['content', 'reasoning_content'], true)) {
								continue;
							}
							if ($chunk['kind'] === 'reasoning_content') {
								$streamedReasoning .= $chunk['text'];
							} elseif ($chunk['kind'] === 'content') {
								$streamedOutput .= $chunk['text'];
							}
							// we don't report more often than every 250ms
							if (microtime(true) - $time >= 0.25) {
								$running = $reportOutput([
									'output' => $streamedOutput,
									'reasoning' => $streamedReasoning,
								]);
								if (!$running) {
									throw new UserFacingProcessingException('OpenAI/LocalAI task cancelled', userFacingMessage: $this->taskUserL10n->get($userId)->t('The task was cancelled'));
								}
								$time = microtime(true);
							}
						}
						if ($streamedOutput !== '' || $streamedReasoning !== '') {
							$running = $reportOutput([
								'output' => $streamedOutput,
								'reasoning' => $streamedReasoning,
							]);
							if (!$running) {
								throw new UserFacingProcessingException('OpenAI/LocalAI task cancelled', userFacingMessage: $this->taskUserL10n->get($userId)->t('The task was cancelled'));
							}
						}
						$returnValue = $chunks->getReturn();
						$completion = $returnValue['messages'];
						$reasoning = $returnValue['reasoning_messages'];
					} else {
						$returnValue = $this->openAiAPIService->createChatCompletion($userId, $this->service, $model, $prompt, null, null, 1, $maxTokens);
						$completion = $returnValue['messages'];
						$reasoning = $returnValue['reasoning_messages'];
					}
				} else {
					$completion = $this->openAiAPIService->createCompletion($userId, $this->service, $prompt, 1, $model, $maxTokens);
					$reasoning = [];
				}
			} catch (UserFacingProcessingException $e) {
				throw $e;
			} catch (\Throwable $e) {
				throw new UserFacingProcessingException('OpenAI/LocalAI request failed: ' . $e->getMessage(), 0, $e, userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: AI backend is currently not available. Contact your system administrator.', [$this->service->getDisplayName()]));
			}
			if (count($reasoning) > 0) {
				$fullReasoning .= array_pop($reasoning);
			}
			if (count($completion) > 0) {
				$fullOutput .= array_pop($completion);
				$progress += $increase;
				$running = $reportProgress($progress);
				if (!$running) {
					throw new UserFacingProcessingException('OpenAI/LocalAI task cancelled', userFacingMessage: $this->taskUserL10n->get($userId)->t('The task was cancelled'));
				}
				continue;
			}

			throw new UserFacingProcessingException('No result in OpenAI/LocalAI response.', userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: AI backend did not return a result. It may be temporarily unavailable.', [$this->service->getDisplayName()]));
		}

		$endTime = time();
		$this->openAiAPIService->updateExpTextProcessingTime($endTime - $startTime, $this->service);
		return [
			'output' => $fullOutput,
			'reasoning' => $fullReasoning,
		];
	}
}
