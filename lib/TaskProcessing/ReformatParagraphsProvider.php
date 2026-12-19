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
use OCP\TaskProcessing\ISynchronousProvider;
use OCP\TaskProcessing\ShapeDescriptor;

class ReformatParagraphsProvider implements ISynchronousProvider {
	use ProviderIdentity;

	private const TASK_TYPE_ID = 'core:text2text:reformatparagraphs';

	private function parseAnchorsFromModelOutput(string $raw): array {
		if ($raw === '') {
			return [];
		}

		$lines = explode("\n", $raw);
		$anchors = [];
		foreach ($lines as $line) {
			$line = trim($line);
			if ($line === '') {
				continue;
			}
			$anchors[] = $line;
		}
		return $anchors;
	}

	private function insertParagraphBreaksByAnchors(string $text, array $anchors): string {
		if (count($anchors) < 2) {
			return $text;
		}

		$result = $text;
		$searchOffset = 0;
		$delta = 0;
		for ($i = 1; $i < count($anchors); $i++) {
			$anchor = $anchors[$i];
			$pos = strpos($text, $anchor, $searchOffset);
			if ($pos === false) {
				continue;
			}

			$insertAt = $pos + $delta;
			// Makes sure to replace newlines and whitespace that already exists at the split
			$replaceFrom = $insertAt;
			while ($replaceFrom > 0 && preg_match('/\s/u', $result[$replaceFrom - 1]) === 1) {
				$replaceFrom--;
			}
			$result = substr($result, 0, $replaceFrom) . "\n\n" . substr($result, $insertAt);
			$delta += 2 - ($insertAt - $replaceFrom);

			$searchOffset = $pos + strlen($anchor);
		}
		return $result;
	}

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
		return self::TASK_TYPE_ID;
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
		$chunks = $this->chunkService->chunkSplitPrompt($this->service, $prompt, false);
		$result = '';
		$increase = 1.0 / (float)count($chunks);
		$progress = 0.0;

		foreach ($chunks as $chunk) {
			$systemPrompt = <<<TEXT
You will receive a continuous block of text without line breaks. Your task is to identify points in the text where the subject or topic changes (e.g., a shift to a new person, place, concept, or thematic focus) and insert a line break at that specific transition.
Do NOT break lines based on sentence length or grammar unless the subject actually changes.
Once you have identified these segments, do NOT output the full text. Instead, for each new line created by a subject change, output ONLY the first 3-5 words of that line. These serve as anchors for programmatic retrieval.
Format your output as a plain list of these anchor words, one per line. Do not include numbers, bullet points, or any additional commentary.

Example input: "The market for electric vehicles is expanding rapidly. In contrast, traditional motorcycle sales are declining globally. Aside from transportation, the price of copper remains volatile."

Example output:
The market for electric vehicles
In contrast, traditional motorcycle
Aside from transportation, the price
TEXT;
			try {
				if ($this->service->isUsingOpenAi() || $this->service->getChatEndpointEnabled()) {
					$completion = $this->openAiAPIService->createChatCompletion($userId, $this->service, $model, $chunk, $systemPrompt, null, 1, $maxTokens);
					$completion = $completion['messages'];
				} else {
					$instruction = $systemPrompt . ' Here is the text:' . "\n\n" . $chunk;
					$completion = $this->openAiAPIService->createCompletion($userId, $this->service, $instruction, 1, $model, $maxTokens);
				}
			} catch (UserFacingProcessingException $e) {
				throw $e;
			} catch (\Throwable $e) {
				throw new UserFacingProcessingException('OpenAI/LocalAI request failed: ' . $e->getMessage(), 0, $e, userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: AI backend is currently not available. Contact your system administrator.', [$this->service->getDisplayName()]));
			}
			if (count($completion) > 0) {
				// The llm only needs to generate the first 8 to 12 words of each paragraph, and we get the rest of the output from the original input.
				$raw = (string)array_pop($completion);
				$anchors = $this->parseAnchorsFromModelOutput($raw);
				$result .= $this->insertParagraphBreaksByAnchors($chunk, $anchors);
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
		return ['output' => $result];
	}
}
