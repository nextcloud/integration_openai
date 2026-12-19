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
use OCP\IL10N;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\Exception\ProcessingException;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use OCP\TaskProcessing\IProvider;
use OCP\TaskProcessing\ISynchronousOptionsAwareProvider;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\SynchronousProviderOptions;
use OCP\TaskProcessing\TaskTypes\ImageToTextOpticalCharacterRecognition;
use Psr\Log\LoggerInterface;

class ImageToTextOcrProvider implements IProvider, ISynchronousOptionsAwareProvider {
	use ProviderIdentity;

	public function __construct(
		private OpenAiAPIService $openAiAPIService,
		private IL10N $l,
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
		return ImageToTextOpticalCharacterRecognition::ID;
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
				$this->l->t('The maximum number of words/tokens that can be generated in the output.'),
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

	public function process(
		?string $userId, array $input, callable $reportProgress, SynchronousProviderOptions $options = new SynchronousProviderOptions(),
	): array {
		$reportOutput = $options->getReportIntermediateOutput();
		$preferStreaming = $options->getPreferStreaming();

		if (!$this->service->isUsingOpenAi() && !$this->service->getChatEndpointEnabled()) {
			throw new UserFacingProcessingException('Must support chat completion endpoint', userFacingMessage: $this->taskUserL10n->get($userId)->t('The configured AI service does not support chat completion. Contact your system administrator.'));
		}

		if (!isset($input['input']) || !is_array($input['input'])) {
			throw new UserFacingProcessingException('Invalid file list', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied file input is invalid'));
		}
		if (count($input['input']) === 0) {
			throw new UserFacingProcessingException('Invalid file list', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied file input is invalid'));
		}

		$files = $input['input'];

		$model = $this->model;

		$maxTokens = null;
		if (isset($input['max_tokens']) && is_int($input['max_tokens'])) {
			$maxTokens = $input['max_tokens'];
		}

		$fileSizeTotal = array_reduce(
			$files,
			function ($carry, $file) {
				return $carry + (method_exists($file, 'getSize') ? $file->getSize() : 0);
			},
			0
		);
		if ($fileSizeTotal > 50 * 1000 * 1000) {
			throw new UserFacingProcessingException(
				'Filesize of input files too large. Max is 50MB',
				0,
				null,
				$this->taskUserL10n->get($userId)->t('The total size of the input files is too large. A maximum of 50MB is allowed.'),
			);
		}

		$outputs = [];
		$streamedOutputs = [];
		$fileCount = (float)count($files);
		$systemPrompt = 'Extract all visible text from the file. Return only the extracted text without additional commentary. Preserve the original language of the text.';
		$userPrompt = 'Extract all text from this file.';

		$fileIndex = 0;
		foreach ($files as $file) {
			$streamedOutputs[] = '';
			try {
				if ($preferStreaming) {
					$chunks = $this->openAiAPIService->createStreamedChatCompletion(
						$userId, $this->service, $this->model, $userPrompt, $systemPrompt, null, 1, $maxTokens, null, null, null, [$file],
					);
					$time = microtime(true);
					foreach ($chunks as $chunk) {
						if (!in_array($chunk['kind'] ?? null, ['content'], true)) {
							continue;
						}
						$streamedOutputs[$fileIndex] .= $chunk['text'];
						// we don't report more often than every 250ms
						if (microtime(true) - $time >= 0.25) {
							$running = $reportOutput([
								'output' => $streamedOutputs,
							]);
							if (!$running) {
								throw new UserFacingProcessingException('OpenAI/LocalAI task cancelled', userFacingMessage: $this->taskUserL10n->get($userId)->t('The task was cancelled'));
							}
							$time = microtime(true);
						}
					}
					if ($streamedOutputs[$fileIndex] !== '') {
						$running = $reportOutput([
							'output' => $streamedOutputs,
						]);
						if (!$running) {
							throw new UserFacingProcessingException('OpenAI/LocalAI task cancelled', userFacingMessage: $this->taskUserL10n->get($userId)->t('The task was cancelled'));
						}
					}
					$returnValue = $chunks->getReturn();
					$messages = $returnValue['messages'];
				} else {
					$completion = $this->openAiAPIService->createChatCompletion(
						$userId, $this->service, $this->model, $userPrompt, $systemPrompt, null, 1, $maxTokens, null, null, null, [$file],
					);
					$messages = $completion['messages'];
				}
				$reportProgress(((float)$fileIndex + 1.0) / $fileCount);

				if (count($messages) === 0) {
					$this->logger->warning('No result in OpenAI/LocalAI response.');
					$outputs[] = '';
					$fileIndex++;
					continue;
				}

				$outputs[] = array_pop($messages);
			} catch (UserFacingProcessingException|ProcessingException $e) {
				throw $e;
			} catch (\Throwable $e) {
				$this->logger->warning('OpenAI/LocalAI\'s OCR failed with: ' . $e->getMessage(), ['exception' => $e]);
				throw new UserFacingProcessingException('OpenAI/LocalAI\'s OCR failed with: ' . $e->getMessage(), 0, $e, userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: AI backend is currently not available. Contact your system administrator.', [$this->service->getDisplayName()]));
			}
			$fileIndex++;
		}

		return ['output' => $outputs];
	}
}
