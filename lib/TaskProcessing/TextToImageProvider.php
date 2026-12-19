<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\TaskProcessing;

use OCA\OpenAi\AppInfo\Application;
use OCA\OpenAi\Service\FileFormatDetector;
use OCA\OpenAi\Service\OpenAiAPIService;
use OCA\OpenAi\Service\ServiceConfig;
use OCA\OpenAi\Service\TaskUserL10n;
use OCA\OpenAi\Service\WatermarkingService;
use OCP\Http\Client\IClientService;
use OCP\IL10N;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use OCP\TaskProcessing\FileShaped;
use OCP\TaskProcessing\ISynchronousWatermarkingProvider;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\TaskTypes\TextToImage;
use Psr\Log\LoggerInterface;

class TextToImageProvider implements ISynchronousWatermarkingProvider {
	use ProviderIdentity;

	public function __construct(
		private OpenAiAPIService $openAiAPIService,
		private IL10N $l,
		private LoggerInterface $logger,
		private IClientService $clientService,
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
		return TextToImage::ID;
	}

	public function getExpectedRuntime(): int {
		// this provider feeds updateExpImgProcessingTime() below, so the
		// estimate has to be read back from the same place
		return $this->openAiAPIService->getExpImgProcessingTime($this->service);
	}

	public function getInputShapeEnumValues(): array {
		return [];
	}

	public function getInputShapeDefaults(): array {
		return [
			'numberOfImages' => 1,
		];
	}

	public function getOptionalInputShape(): array {
		$defaultImageSize = $this->service->getDefaultImageSize();
		return [
			'size' => new ShapeDescriptor(
				$this->l->t('Size'),
				$this->l->t('Optional. The size of the generated images. Must be in 256x256 format. Default is %s', [$defaultImageSize]),
				EShapeType::Text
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
		return [];
	}

	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}

	public function process(?string $userId, array $input, callable $reportProgress, bool $includeWatermark = true): array {
		$startTime = time();

		if (!isset($input['input']) || !is_string($input['input'])) {
			throw new UserFacingProcessingException('Invalid prompt', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied prompt is invalid'));
		}
		$prompt = $input['input'];

		$nbImages = 1;
		if (isset($input['numberOfImages']) && is_int($input['numberOfImages'])) {
			$nbImages = $input['numberOfImages'];
		}
		if ($nbImages > 12) {
			throw new UserFacingProcessingException('numberOfImages is out of bounds', userFacingMessage: $this->taskUserL10n->get($userId)->t('Cannot generate more than 12 images at once'));
		}
		if ($nbImages < 1) {
			throw new UserFacingProcessingException('numberOfImages is out of bounds', userFacingMessage: $this->taskUserL10n->get($userId)->t('Cannot generate less than 1 image'));
		}

		$size = $this->service->getDefaultImageSize();
		if (isset($input['size']) && is_string($input['size']) && preg_match('/^\d+x\d+$/', $input['size'])) {
			$size = trim($input['size']);
		}
		if (preg_match('/^\d+x\d+$/', $size) !== 1) {
			// the service is misconfigured, fall back to the default rather
			// than sending a size the API cannot parse
			$size = Application::DEFAULT_DEFAULT_IMAGE_SIZE;
		}
		[$x, $y] = explode('x', $size, 2);
		if ((int)$x > 4096 || (int)$y > 4096) {
			throw new UserFacingProcessingException('size is out of bounds', userFacingMessage: $this->taskUserL10n->get($userId)->t('Cannot generate images larger than 4096x4096'));
		}
		$model = $this->model;

		try {
			$apiResponse = $this->openAiAPIService->requestImageCreation($userId, $this->service, $prompt, $model, $nbImages, $size);
			$b64s = array_map(static function (array $result) {
				return $result['b64_json'] ?? null;
			}, $apiResponse['data']);
			$b64s = array_filter($b64s, static function (?string $b64) {
				return $b64 !== null;
			});
			$b64s = array_values($b64s);

			$urls = array_map(static function (array $result) {
				return $result['url'] ?? null;
			}, $apiResponse['data']);
			$urls = array_filter($urls, static function (?string $url) {
				return $url !== null;
			});
			$urls = array_values($urls);

			if (empty($urls) && empty($b64s)) {
				$this->logger->warning('OpenAI/LocalAI\'s text to image generation failed: no image returned');
				throw new UserFacingProcessingException('OpenAI/LocalAI\'s text to image generation failed: no image returned', userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: AI backend did not return a result. It may be temporarily unavailable.', [$this->service->getDisplayName()]));
			}
			$client = $this->clientService->newClient();
			$requestOptions = $this->openAiAPIService->getImageRequestOptions($userId, $this->service);
			$output = ['images' => []];
			foreach ($urls as $url) {
				$imageResponse = $client->get($url, $requestOptions);
				$image = $imageResponse->getBody();
				$image = $includeWatermark ? $this->watermarkingService->markImage($image) : $image;
				$output['images'][] = new FileShaped(EShapeType::Image, $image, FileFormatDetector::getImageExtension($image));
			}
			foreach ($b64s as $b64) {
				$imagePayload = base64_decode($b64);
				$image = $includeWatermark ? $this->watermarkingService->markImage($imagePayload) : $imagePayload;
				$output['images'][] = new FileShaped(EShapeType::Image, $image, FileFormatDetector::getImageExtension($image));
			}
			$endTime = time();
			$this->openAiAPIService->updateExpImgProcessingTime($endTime - $startTime, $this->service);
			/** @var array<string, list<numeric|string|FileShaped>|numeric|string|FileShaped> $output */
			return $output;
		} catch (UserFacingProcessingException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$this->logger->warning('OpenAI/LocalAI\'s text to image generation failed with: ' . $e->getMessage(), ['exception' => $e]);
			throw new UserFacingProcessingException('OpenAI/LocalAI\'s text to image generation failed with: ' . $e->getMessage(), 0, $e, userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: AI backend is currently not available. Contact your system administrator.', [$this->service->getDisplayName()]));
		}
	}
}
