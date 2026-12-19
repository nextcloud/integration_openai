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
use OCP\TaskProcessing\IProvider;
use OCP\TaskProcessing\ISynchronousOptionsAwareProvider;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\ShapeEnumValue;
use OCP\TaskProcessing\SynchronousProviderOptions;
use OCP\TaskProcessing\TaskTypes\TextToTextChangeTone;

class ChangeToneProvider implements IProvider, ISynchronousOptionsAwareProvider {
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
		return TextToTextChangeTone::ID;
	}

	public function getExpectedRuntime(): int {
		return $this->openAiAPIService->getExpTextProcessingTime($this->service);
	}

	public function getInputShapeEnumValues(): array {
		return [
			'tone' => [
				new ShapeEnumValue($this->l->t('Less wordy'), 'less wordy'),
				new ShapeEnumValue($this->l->t('Simpler'), 'simpler'),
				new ShapeEnumValue($this->l->t('More convincing'), 'more convincing'),
				new ShapeEnumValue($this->l->t('Less buzzwords'), 'less buzzwords'),
				new ShapeEnumValue($this->l->t('Friendlier'), 'friendlier'),
				new ShapeEnumValue($this->l->t('More formal'), 'more formal'),
				new ShapeEnumValue($this->l->t('More urgent'), 'more urgent'),
				new ShapeEnumValue($this->l->t('Funnier'), 'funnier'),
				new ShapeEnumValue($this->l->t('More passionate'), 'more passionate'),
				new ShapeEnumValue($this->l->t('Less emotional'), 'less emotional'),
				new ShapeEnumValue($this->l->t('More casual'), 'more casual'),
			],
		];
	}

	public function getInputShapeDefaults(): array {
		return [
			'tone' => 'less wordy',
		];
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

		if (!isset($input['input']) || !is_string($input['input'])) {
			throw new UserFacingProcessingException('Invalid input text', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied input is invalid'));
		}
		$textInput = $input['input'];
		$toneInput = $input['tone'];

		$maxTokens = null;
		if (isset($input['max_tokens']) && is_int($input['max_tokens'])) {
			$maxTokens = $input['max_tokens'];
		}

		$model = $this->model;

		$chunks = $this->chunkService->chunkSplitPrompt($this->service, $textInput, true, $maxTokens);
		$streamedOutput = '';
		$streamedReasoning = '';
		$fullOutput = '';
		$fullReasoning = '';
		$increase = 1.0 / (float)count($chunks);
		$progress = 0.0;
		foreach ($chunks as $textInput) {
			$prompt = "Reformulate the following text in a $toneInput tone in its original language. Output only the reformulation. Here is the text:" . "\n\n" . $textInput . "\n\n" . 'Do not mention the used language in your reformulation. Here is your reformulation in the same language:';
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
			$progress += $increase;
			$running = $reportProgress($progress);
			if (!$running) {
				throw new UserFacingProcessingException('OpenAI/LocalAI task cancelled', userFacingMessage: $this->taskUserL10n->get($userId)->t('The task was cancelled'));
			}
			if (count($reasoning) > 0) {
				$fullReasoning .= array_pop($reasoning);
			}
			if (count($completion) > 0) {
				$fullOutput .= array_pop($completion);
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
