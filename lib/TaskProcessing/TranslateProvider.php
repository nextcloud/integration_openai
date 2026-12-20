<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\TaskProcessing;

use OCA\OpenAi\Service\OpenAiAPIService;
use OCA\OpenAi\Service\ServiceConfig;
use OCA\OpenAi\Service\TaskUserL10n;
use OCA\OpenAi\Service\TranslateService;
use OCP\IL10N;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use OCP\TaskProcessing\IProvider;
use OCP\TaskProcessing\ISynchronousOptionsAwareProvider;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\ShapeEnumValue;
use OCP\TaskProcessing\SynchronousProviderOptions;
use OCP\TaskProcessing\TaskTypes\TextToTextTranslate;

class TranslateProvider implements IProvider, ISynchronousOptionsAwareProvider {
	use ProviderIdentity;

	public function __construct(
		private OpenAiAPIService $openAiAPIService,
		private IL10N $l,
		private TranslateService $translateService,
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
		return TextToTextTranslate::ID;
	}

	public function getExpectedRuntime(): int {
		return $this->openAiAPIService->getExpTextProcessingTime($this->service);
	}

	public function getInputShapeEnumValues(): array {
		$languages = TranslateService::getStaticLanguages();
		$languageEnumValues = array_map(static function (array $language) {
			return new ShapeEnumValue($language['name'], $language['code']);
		}, $languages);
		$detectLanguageEnumValue = new ShapeEnumValue($this->l->t('Detect language'), 'detect_language');
		return [
			'origin_language' => array_merge([$detectLanguageEnumValue], $languageEnumValues),
			'target_language' => $languageEnumValues,
		];
	}

	public function getInputShapeDefaults(): array {
		return [
			'origin_language' => 'detect_language',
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

	public function getOptionalOutputShape(): array {
		return [];
	}

	public function getOutputShapeEnumValues(): array {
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

		$startTime = time();
		$model = $this->model;

		if (!isset($input['input']) || !is_string($input['input'])) {
			throw new UserFacingProcessingException('Invalid input text', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied input is invalid'));
		}
		if (empty($input['input'])) {
			throw new UserFacingProcessingException('Input text cannot be empty', userFacingMessage: $this->taskUserL10n->get($userId)->t('Input text cannot be empty'));
		}
		$inputText = $input['input'];

		$maxTokens = null;
		if (isset($input['max_tokens']) && is_int($input['max_tokens'])) {
			$maxTokens = $input['max_tokens'];
		}

		$coreLanguages = TranslateService::getCoreLanguagesByCode();
		$fromLanguage = $input['origin_language'];
		$toLanguage = $coreLanguages[$input['target_language']] ?? $input['target_language'];

		try {
			$reportTranslationOutput = function (string $translationOutput) use ($reportOutput, $userId) {
				$running = $reportOutput([
					'output' => $translationOutput,
				]);
				if (!$running) {
					throw new UserFacingProcessingException('OpenAI/LocalAI task cancelled', userFacingMessage: $this->taskUserL10n->get($userId)->t('The task was cancelled'));
				}
			};
			$translation = $this->translateService->translate(
				$this->service,
				$inputText, $input['origin_language'] ?? '', $input['target_language'] ?? '',
				$model, $maxTokens, $userId, $reportProgress,
				$preferStreaming, $reportTranslationOutput,
			);

			$endTime = time();
			$this->openAiAPIService->updateExpTextProcessingTime($endTime - $startTime, $this->service);

			if (empty(trim($translation))) {
				throw new UserFacingProcessingException("Empty translation result from {$fromLanguage} to {$toLanguage}", userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: AI backend did not return a result. It may be temporarily unavailable.', [$this->service->getDisplayName()]));
			}
			return ['output' => trim($translation)];
		} catch (UserFacingProcessingException $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw new UserFacingProcessingException(
				"Failed to translate from {$fromLanguage} to {$toLanguage}: {$e->getMessage()}",
				$e->getCode(),
				$e,
				userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: AI backend is currently not available. Contact your system administrator.', [$this->service->getDisplayName()]),
			);
		}
	}
}
