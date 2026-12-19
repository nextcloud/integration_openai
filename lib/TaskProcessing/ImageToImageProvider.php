<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\TaskProcessing;

use OCA\OpenAi\AppInfo\Application;
use OCA\OpenAi\Service\FileFormatDetector;
use OCA\OpenAi\Service\OpenAiAPIService;
use OCA\OpenAi\Service\ServiceConfig;
use OCA\OpenAi\Service\TaskUserL10n;
use OCA\OpenAi\Service\WatermarkingService;
use OCP\Files\File;
use OCP\Http\Client\IClientService;
use OCP\IL10N;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use OCP\TaskProcessing\FileShaped;
use OCP\TaskProcessing\ISynchronousOptionsAwareProvider;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\SynchronousProviderOptions;
use Psr\Log\LoggerInterface;

class ImageToImageProvider implements ISynchronousOptionsAwareProvider {
	use ProviderIdentity;

	private const VALID_IMAGE_MIME_TYPES = [
		'image/jpeg',
		'image/png',
		'image/webp',
	];

	private const MAX_FILE_SIZE_BYTES = 25_000_000;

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
		if (class_exists('OCP\\TaskProcessing\\TaskTypes\\ImageToImage')) {
			return \OCP\TaskProcessing\TaskTypes\ImageToImage::ID;
		}
		return ImageToImageTaskType::ID;
	}

	public function getExpectedRuntime(): int {
		return $this->openAiAPIService->getExpImgProcessingTime($this->service);
	}

	public function getInputShapeEnumValues(): array {
		return [];
	}

	public function getInputShapeDefaults(): array {
		return [];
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

	public function process(
		?string $userId,
		array $input,
		callable $reportProgress,
		SynchronousProviderOptions $options = new SynchronousProviderOptions(),
	): array {
		$startTime = time();
		$includeWatermark = $options->getIncludeWatermarks();

		if (!isset($input['input']) || !is_array($input['input']) || $input['input'] === []) {
			throw new UserFacingProcessingException('Invalid input files', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied file input is invalid'));
		}

		if (!isset($input['prompt']) || !is_string($input['prompt'])) {
			throw new UserFacingProcessingException('Invalid prompt', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied prompt is invalid'));
		}
		$prompt = $input['prompt'];

		$images = [];

		if (count($input['input']) > 16) {
			throw new UserFacingProcessingException(
				'Too many input images. Max is 16',
				0,
				null,
				$this->taskUserL10n->get($userId)->t('Cannot use more than 16 input images.'),
			);
		}

		$fileSizeTotal = array_reduce(
			$input['input'],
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

		foreach ($input['input'] as $inputFile) {
			if (!$inputFile instanceof File || !$inputFile->isReadable()) {
				throw new UserFacingProcessingException('Invalid input file', userFacingMessage: $this->taskUserL10n->get($userId)->t('The supplied file input is invalid'));
			}
			if ($inputFile->getSize() > self::MAX_FILE_SIZE_BYTES) {
				throw new UserFacingProcessingException(
					'Filesize of input file too large. Max is 25MB',
					0,
					null,
					$this->taskUserL10n->get($userId)->t('The size of the input file is too large. A maximum of 25MB is allowed.'),
				);
			}

			$mimeType = $inputFile->getMimeType();
			if (!in_array($mimeType, self::VALID_IMAGE_MIME_TYPES, true)) {
				throw new UserFacingProcessingException(
					'Invalid input file type for OpenAI ' . $mimeType,
					0,
					null,
					$this->taskUserL10n->get($userId)->t('Invalid input file type "%1$s".', [$mimeType]),
				);
			}

			$images[] = [
				'content' => $inputFile->getContent(),
				'mimeType' => $mimeType,
			];
		}

		$size = $this->resolveSize($userId, $input);

		try {
			$apiResponse = $this->openAiAPIService->requestImageEdit(
				$userId,
				$this->service,
				$prompt,
				$images,
				$this->model,
				$size,
			);
			$b64s = array_map(static function (array $result) {
				return $result['b64_json'] ?? null;
			}, $apiResponse['data']);
			$b64s = array_values(array_filter($b64s, static function (?string $b64) {
				return $b64 !== null;
			}));

			$urls = array_map(static function (array $result) {
				return $result['url'] ?? null;
			}, $apiResponse['data']);
			$urls = array_values(array_filter($urls, static function (?string $url) {
				return $url !== null;
			}));

			if (empty($urls) && empty($b64s)) {
				$this->logger->warning('OpenAI/LocalAI\'s image to image generation failed: no image returned');
				throw new UserFacingProcessingException('OpenAI/LocalAI\'s image to image generation failed: no image returned', userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: AI backend did not return a result. It may be temporarily unavailable.', [$this->service->getDisplayName()]));
			}

			$image = null;
			if (!empty($urls)) {
				$client = $this->clientService->newClient();
				$requestOptions = $this->openAiAPIService->getImageRequestOptions($userId, $this->service);
				$imageResponse = $client->get($urls[0], $requestOptions);
				$image = $imageResponse->getBody();
			} else {
				$image = base64_decode($b64s[0]);
			}

			$image = $includeWatermark ? $this->watermarkingService->markImage($image) : $image;
			$endTime = time();
			$this->openAiAPIService->updateExpImgProcessingTime($endTime - $startTime, $this->service);
			return ['output' => new FileShaped(EShapeType::Image, $image, FileFormatDetector::getImageExtension($image))];
		} catch (UserFacingProcessingException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$this->logger->warning('OpenAI/LocalAI\'s image to image generation failed with: ' . $e->getMessage(), ['exception' => $e]);
			throw new UserFacingProcessingException('OpenAI/LocalAI\'s image to image generation failed with: ' . $e->getMessage(), 0, $e, userFacingMessage: $this->taskUserL10n->get($userId)->t('%s API error: AI backend is currently not available. Contact your system administrator.', [$this->service->getDisplayName()]));
		}
	}

	/**
	 * @param array<string, mixed> $input
	 */
	private function resolveSize(?string $userId, array $input): string {
		$size = $this->service->getDefaultImageSize();
		if (isset($input['size']) && is_string($input['size']) && preg_match('/^\d+x\d+$/', $input['size']) === 1) {
			$size = trim($input['size']);
		}
		if (preg_match('/^\d+x\d+$/', $size) !== 1) {
			$size = Application::DEFAULT_DEFAULT_IMAGE_SIZE;
		}

		[$widthStr, $heightStr] = explode('x', $size, 2);
		$width = (int)$widthStr;
		$height = (int)$heightStr;
		$this->validateSize($userId, $size, $width, $height);

		return $size;
	}

	private function validateSize(?string $userId, string $size, int $width, int $height): void {
		// https://api.ionos.com/docs/inference-openai/v1/
		$ionosMinDimension = 64;
		$ionosMaxDimension = 2048;
		$ionosDimensionMultiple = 16;
		// https://platform.openai.com/docs/api-reference/images/createEdit
		$openAiImageSizes = [
			'1024x1024',
			'1024x1536',
			'1536x1024'
		];
		$maxDimension = 4096;

		if ($this->service->isUsingIonos()) {
			$valid = $width >= $ionosMinDimension
				&& $height >= $ionosMinDimension
				&& $width <= $ionosMaxDimension
				&& $height <= $ionosMaxDimension
				&& $width % $ionosDimensionMultiple === 0
				&& $height % $ionosDimensionMultiple === 0;
			if (!$valid) {
				throw new UserFacingProcessingException(
					'size is out of bounds',
					0,
					null,
					$this->taskUserL10n->get($userId)->t(
						'Image size must use dimensions that are multiples of %1$d and between %2$d and %3$d.',
						[
							$ionosDimensionMultiple,
							$ionosMinDimension,
							$ionosMaxDimension,
						],
					),
				);
			}
			return;
		}

		if ($this->service->isUsingOpenAi()) {
			if (!in_array($size, $openAiImageSizes, true)) {
				throw new UserFacingProcessingException(
					'size is out of bounds',
					0,
					null,
					$this->taskUserL10n->get($userId)->t(
						'Image size must be one of: %s',
						[implode(', ', $openAiImageSizes)],
					),
				);
			}
			return;
		}

		if ($width > $maxDimension || $height > $maxDimension) {
			throw new UserFacingProcessingException(
				'size is out of bounds',
				0,
				null,
				$this->taskUserL10n->get($userId)->t('Cannot generate images larger than %1$dx%2$d', [$maxDimension, $maxDimension]),
			);
		}
	}
}
