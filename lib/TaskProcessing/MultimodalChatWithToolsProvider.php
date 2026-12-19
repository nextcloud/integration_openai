<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\TaskProcessing;

use OCA\OpenAi\Service\OpenAiAPIService;
use OCA\OpenAi\Service\ServiceConfig;
use OCA\OpenAi\Service\TaskUserL10n;
use OCA\OpenAi\Service\WatermarkingService;
use OCP\IL10N;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use OCP\TaskProcessing\IProvider;
use OCP\TaskProcessing\ISynchronousOptionsAwareProvider;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\SynchronousProviderOptions;
use OCP\TaskProcessing\TaskTypes\MultimodalChatWithTools;
use Psr\Log\LoggerInterface;

class MultimodalChatWithToolsProvider implements IProvider, ISynchronousOptionsAwareProvider {
	use ProviderIdentity;

	private const MAX_INPUT_ATTACHMENTS = 10;

	public function __construct(
		private OpenAiAPIService $openAiAPIService,
		private IL10N $l,
		private LoggerInterface $logger,
		private WatermarkingService $watermarkingService,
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
		return MultimodalChatWithTools::ID;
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
		return [];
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
			throw new UserFacingProcessingException('Invalid input', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied input is invalid'));
		}
		$userPrompt = $input['input'];
		if ($userPrompt === '') {
			$userPrompt = null;
		}

		if (!isset($input['system_prompt']) || !is_string($input['system_prompt'])) {
			throw new UserFacingProcessingException('Invalid system_prompt', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied system prompt is invalid'));
		}
		$systemPrompt = $input['system_prompt'];

		if (!isset($input['tool_message']) || !is_string($input['tool_message'])) {
			throw new UserFacingProcessingException('Invalid tool_message', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied tool data is invalid'));
		}
		$toolMessage = $input['tool_message'];
		if ($toolMessage === '') {
			$toolMessage = null;
		}

		if (!isset($input['tools']) || !is_string($input['tools'])) {
			throw new UserFacingProcessingException('Invalid tools', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied tool data is invalid'));
		}
		$tools = json_decode($input['tools']);
		if (!is_array($tools) || !\array_is_list($tools)) {
			throw new UserFacingProcessingException('Invalid JSON tools', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied tool data is invalid'));
		}

		if (!isset($input['history']) || !is_array($input['history']) || !\array_is_list($input['history'])) {
			throw new UserFacingProcessingException('Invalid history', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied chat history is invalid'));
		}
		$history = $input['history'];

		if (!isset($input['input_attachments']) || !is_array($input['input_attachments'])) {
			throw new UserFacingProcessingException('Invalid input_attachments', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied file input is invalid'));
		}
		$inputAttachments = $input['input_attachments'];
		if (count($inputAttachments) > self::MAX_INPUT_ATTACHMENTS) {
			throw new UserFacingProcessingException(
				'Too many files. Max is ' . self::MAX_INPUT_ATTACHMENTS,
				0,
				null,
				$this->l->t('Too many files given. A maximum of %d files is allowed.', [self::MAX_INPUT_ATTACHMENTS]),
			);
		}

		$maxTokens = null;
		if (isset($input['max_tokens']) && is_int($input['max_tokens'])) {
			$maxTokens = $input['max_tokens'];
		}
		try {
			if ($preferStreaming) {
				$chunks = $this->openAiAPIService->createStreamedChatCompletion(
					$userId, $this->service, $this->model, $userPrompt, $systemPrompt, $history, 1, $maxTokens, null, $toolMessage, $tools, $inputAttachments, true
				);
				$time = microtime(true);
				$streamedOutput = '';
				$streamedReasoning = '';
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
			} else {
				$returnValue = $this->openAiAPIService->createChatCompletion(
					$userId, $this->service, $this->model, $userPrompt, $systemPrompt, $history, 1, $maxTokens, null, $toolMessage, $tools, $inputAttachments, true
				);
			}
		} catch (UserFacingProcessingException $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw new UserFacingProcessingException('OpenAI/LocalAI request failed: ' . $e->getMessage(), 0, $e, userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: AI backend is currently not available. Contact your system administrator.', [$this->service->getDisplayName()]));
		}
		if (count($returnValue['messages']) > 0 || count($returnValue['tool_calls']) > 0 || count($returnValue['images']) > 0 || count($returnValue['audio_messages']) > 0) {
			$endTime = time();
			$this->openAiAPIService->updateExpTextProcessingTime($endTime - $startTime, $this->service);
			$attachments = [];

			// Handle image output
			foreach ($returnValue['images'] as $image) {
				// Currently only data URIs have been seen, but if a real URL is found we should support it
				if ($image['type'] === 'image_url') {
					$url = $image['image_url']['url'];
					$base64Str = explode(',', $url)[1] ?? throw new UserFacingProcessingException('Invalid image URL in multimodal chat: ' . $url, userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: The AI backend returned an unsupported image format. Contact your system administrator.', [$this->service->getDisplayName()]));
					$image = base64_decode($base64Str);
					$image = $this->watermarkingService->markImage($image);
					$attachments[] = $image;
				} else {
					throw new UserFacingProcessingException('Unknown image type in multimodal chat: ' . $image['type'], userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: The AI backend returned an unsupported image type. Contact your system administrator.', [$this->service->getDisplayName()]));
				}
			}

			// Handle audio output
			foreach ($returnValue['audio_messages'] as $audioMessage) {
				if (!isset($audioMessage['audio']['data']) || !is_string($audioMessage['audio']['data'])) {
					continue;
				}
				$attachments[] = base64_decode($audioMessage['audio']['data']);
			}

			return [
				'output' => array_pop($returnValue['messages']) ?? '',
				'output_attachments' => $attachments,
				'reasoning' => count($returnValue['reasoning_messages']) > 0 ? array_pop($returnValue['reasoning_messages']) : '',
				'tool_calls' => array_pop($returnValue['tool_calls']) ?? '',
			];
		}

		throw new UserFacingProcessingException('No result in OpenAI/LocalAI response.', userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: AI backend did not return a result. It may be temporarily unavailable.', [$this->service->getDisplayName()]));
	}
}
