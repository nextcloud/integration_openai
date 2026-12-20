<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenAi\Service;

use OCA\OpenAi\Vendor\RtfHtmlPhp\Document;
use OCA\OpenAi\Vendor\RtfHtmlPhp\Html\HtmlFormatter;
use OCA\OpenAi\Vendor\Smalot\PdfParser\Parser;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotPermittedException;
use OCP\TaskProcessing\Exception\ProcessingException;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use Psr\Log\LoggerInterface;

class OpenAiFileService {
	private const MAX_FILE_SIZE_BYTES = 50_000_000;

	private const VALID_IMAGE_MIME_TYPES = [
		'image/jpeg',
		'image/png',
		'image/gif',
		'image/webp',
	];

	// OpenAI supports wav and mp3
	// https://platform.openai.com/docs/api-reference/chat/create#chat-create-messages
	private const SUPPORTED_INPUT_AUDIO_FORMATS = [
		'audio/mp3' => 'mp3',
		'audio/mpeg' => 'mp3',
		'audio/wav' => 'wav',
		'audio/x-wav' => 'wav',
	];

	private const VALID_TEXT_MIME_TYPES = [
		'application/javascript',
		'application/typescript',
		'message/rfc822',
		'application/x-sql',
		'application/x-scala',
		'application/x-rust',
		'application/x-powershell',
		'application/x-patch',
		'application/x-php',
		'application/x-httpd-php',
		'application/x-httpd-php-source',
		'application/json',
		'application/x-bash',
		'application/x-protobuf',
		'application/x-terraform',
		'application/x-toml',
		'application/graphql',
		'application/x-graphql',
		'application/x-ndjson',
		'application/json5',
		'application/x-json5',
		'application/toml',
		'application/x-yaml',
		'application/yaml',
		'application/x-awk',
		'application/x-subrip',
		'application/csv'
	];

	public function __construct(
		private IRootFolder $rootFolder,
		private ITaskProcessingManager $taskProcessingManager,
		private LoggerInterface $logger,
		private TaskUserL10n $taskUserL10n,
	) {
	}

	/**
	 * Builds file content from a file ID within a given user folder.
	 *
	 * @param int $fileId The ID of the file to build content from.
	 * @param ?string $userId The user ID.
	 * @param ?int $taskId The ID of the task
	 * @param ServiceConfig $service The service the content is built for
	 * @param bool $includeFileId Whether to prepend a text part exposing the file ID to the model (e.g. for tool calls)
	 * @return list<array<string, mixed>> Content parts suitable for OpenAI chat message content.
	 * @throws ProcessingException
	 * @throws UserFacingProcessingException
	 */
	public function buildFileContentFromId(int $fileId, ?string $userId, ?int $taskId, ServiceConfig $service, bool $includeFileId = false): array {
		$file = null;
		if ($taskId !== null) {
			$task = $this->taskProcessingManager->getUserTask($taskId, $userId);
			$files = $this->taskProcessingManager->extractFileIdsFromTask($task);

			if (array_search($fileId, $files, true) === false) {
				throw new UserFacingProcessingException('File does not exist', userFacingMessage: $this->taskUserL10n->get($userId)->t('The input file does not exist'));
			}
			$file = $this->rootFolder->getFirstNodeById($fileId);

			if ($file === null) {
				$file = $this->rootFolder->getFirstNodeByIdInPath($fileId, '/' . $this->rootFolder->getAppDataDirectoryName() . '/');
			}
			// If the userId is not specified they don't have a user folder
		} elseif ($userId !== null) {
			$userFolder = $this->rootFolder->getUserFolder($userId);
			$file = $userFolder->getFirstNodeById($fileId);
		}
		return $this->buildFileContentFromFile($file, $service, $userId, $includeFileId);
	}

	/**
	 * Builds file content from a File object.
	 *
	 * @param ?File $file The file to build content from.
	 * @param ServiceConfig $service The service the content is built for
	 * @param bool $includeFileId Whether to prepend a text part exposing the file ID to the model (e.g. for tool calls)
	 * @return list<array<string, mixed>> Content parts suitable for OpenAI chat message content.
	 * @throws ProcessingException
	 * @throws UserFacingProcessingException
	 */
	public function buildFileContentFromFile(?File $file, ServiceConfig $service, ?string $userId = null, bool $includeFileId = false): array {
		if (!$file instanceof File || !$file->isReadable()) {
			throw new UserFacingProcessingException('File is not readable', userFacingMessage: $this->taskUserL10n->get($userId)->t('The input file could not be read'));
		}
		$content = $this->buildContentForFileType($file, $service, $userId);
		if ($includeFileId && $this->isInUserFolder($file, $userId)) {
			array_unshift($content, [
				'type' => 'text',
				'text' => 'Attached file "' . $file->getName() . '" (file ID: ' . $file->getId() . ')',
			]);
		}
		return $content;
	}

	/**
	 * Only files in the user's folder can be used by tools, files in appdata (e.g. task outputs) cannot
	 */
	private function isInUserFolder(File $file, ?string $userId): bool {
		if ($userId === null) {
			return false;
		}
		try {
			return $this->rootFolder->getUserFolder($userId)->getFirstNodeById($file->getId()) !== null;
		} catch (NotPermittedException $e) {
			return false;
		}
	}

	/**
	 * @return list<array<string, mixed>>
	 * @throws ProcessingException
	 * @throws UserFacingProcessingException
	 */
	private function buildContentForFileType(File $file, ServiceConfig $service, ?string $userId): array {
		// Maximum file size for openai is 50MB.
		if ($service->isUsingOpenAi() && $file->getSize() > self::MAX_FILE_SIZE_BYTES) {
			throw new UserFacingProcessingException(
				'Filesize of input files too large. Max is 50MB',
				0,
				null,
				$this->taskUserL10n->get($userId)->t('The size of the input file is too large. A maximum of 50MB is allowed.'),
			);
		}

		$fileType = $file->getMimeType();
		// Backup incase the file does not have an extension
		if ($fileType === 'application/octet-stream') {
			$fileType = mime_content_type($file->fopen('rb'));
		}
		if (str_starts_with($fileType, 'image/')) {
			return $this->buildImageContent($file, $fileType, $service, $userId);
			// OpenAI only supports this for very specific models and support is not that common
		} elseif (str_starts_with($fileType, 'audio/')) {
			return $this->buildAudioContent($file, $fileType, $service, $userId);
			// OpenAI does not currently support video attachments
		} elseif (str_starts_with($fileType, 'video/')) {
			return $this->buildVideoContent($file, $fileType, $service, $userId);
		} elseif ($fileType === 'application/pdf') {
			return $this->buildDocumentContent($file, $fileType, $service);
		} elseif ($fileType === 'text/rtf') {
			return $this->buildRtfContent($file);
		} else {
			return $this->buildTextContent($file, $fileType, $userId);
		}
	}

	/**
	 * @return list<array{type: string, image_url: array{url: string}}>
	 */
	private function buildImageContent(File $file, string $fileType, ServiceConfig $service, ?string $userId): array {
		if (!$service->getMultimodalImageEnabled()) {
			throw new UserFacingProcessingException(
				'Image attachments are disabled',
				0,
				null,
				$this->taskUserL10n->get($userId)->t('Image attachments are unsupported.'),
			);
		}
		if ($service->isUsingOpenAi() && !in_array($fileType, self::VALID_IMAGE_MIME_TYPES, true)) {
			throw new UserFacingProcessingException(
				'Invalid input file type for OpenAI ' . $fileType,
				0,
				null,
				$this->taskUserL10n->get($userId)->t('Invalid input file type "%1$s".', [$fileType]),
			);
		}
		return [[
			'type' => 'image_url',
			'image_url' => [
				'url' => 'data:' . $fileType . ';base64,' . base64_encode(stream_get_contents($file->fopen('rb'))),
			],
		]];
	}

	/**
	 * @return list<array{type: string, input_audio?: array{data: string, format: string}, text?: string}>
	 */
	private function buildAudioContent(File $file, string $fileType, ServiceConfig $service, ?string $userId): array {
		if (!$service->getMultimodalAudioEnabled()) {
			if (!array_key_exists(AudioToText::ID, $this->taskProcessingManager->getAvailableTaskTypes())) {
				throw new UserFacingProcessingException(
					'Audio attachments are disabled',
					0,
					null,
					$this->taskUserL10n->get($userId)->t('Audio attachments are unsupported.'),
				);
			}
			$customTaskID = 'multimodal_fallback:' . $file->getId();

			$potentialTasks = $this->taskProcessingManager->getTasks($userId, AudioToText::ID, 'integration_openai', $customTaskID, Task::STATUS_SUCCESSFUL);
			if (count($potentialTasks) > 0) {
				$resultTask = $potentialTasks[0];
			} else {
				$task = new Task(
					AudioToText::ID,
					[
						'input' => $file->getId(),
					],
					'integration_openai',
					$userId,
					$customTaskID,
				);
				$this->logger->info('Falling back to transcribing the audio for file {file}', ['file' => $file->getName()]);
				try {
					$resultTask = $this->taskProcessingManager->runTask($task);
				} catch (\Throwable $e) {
					$this->logger->error('Failed to transcribe audio for file {file}', ['file' => $file->getName(), 'exception' => $e]);
					throw new UserFacingProcessingException(
						'Failed to transcribe audio',
						0,
						null,
						$this->taskUserL10n->get($userId)->t('Failed to transcribe audio.'),
					);
				}
			}
			if ($resultTask->getStatus() !== Task::STATUS_SUCCESSFUL) {
				throw new UserFacingProcessingException(
					'Failed to transcribe audio',
					0,
					null,
					$resultTask->getUserFacingErrorMessage() ?: $this->taskUserL10n->get($userId)->t('Failed to transcribe audio.'),
				);
			}
			return [[
				'type' => 'text',
				'text' => 'Filename:' . $file->getName() . "\nTranscription:\n" . $resultTask->getOutput()['output'],
			]];
		}

		if (!array_key_exists($fileType, self::SUPPORTED_INPUT_AUDIO_FORMATS)) {
			throw new UserFacingProcessingException(
				'Invalid input file type for OpenAI ' . $fileType,
				0,
				null,
				$this->taskUserL10n->get($userId)->t('Invalid input file type "%1$s".', [$fileType]),
			);
		}
		$format = self::SUPPORTED_INPUT_AUDIO_FORMATS[$fileType];
		return [[
			'type' => 'input_audio',
			'input_audio' => [
				'data' => base64_encode(stream_get_contents($file->fopen('rb'))),
				'format' => $format,
			],
		]];
	}

	/**
	 * @return list<array{type: string, video_url: array{url: string}}>
	 */
	private function buildVideoContent(File $file, string $fileType, ServiceConfig $service, ?string $userId): array {
		if (!$service->getMultimodalVideoEnabled()) {
			throw new UserFacingProcessingException(
				'Video attachments are disabled',
				0,
				null,
				$this->taskUserL10n->get($userId)->t('Video attachments are unsupported.'),
			);
		}
		return [[
			'type' => 'video_url',
			'video_url' => [
				'url' => 'data:' . $fileType . ';base64,' . base64_encode(stream_get_contents($file->fopen('rb'))),
			],
		]];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function buildDocumentContent(File $file, string $fileType, ServiceConfig $service): array {
		if (!$service->getMultimodalDocumentEnabled()) {
			$this->logger->info('Falling back to extracting text from pdf for file', ['fileId' => $file->getId()]);
			$parser = new Parser();
			$pdf = $parser->parseContent(stream_get_contents($file->fopen('rb')));
			$text = $pdf->getText();
			return [[
				'type' => 'text',
				'text' => 'Filename:' . $file->getName() . "\nContent:\n" . $text,
			]];
		}
		$dataUri = 'data:' . $fileType . ';base64,' . base64_encode(stream_get_contents($file->fopen('rb')));

		if ($service->isUsingMistral()) {
			// Mistral does not accept the default openai shape so we use a fallback for them
			return [[
				'type' => 'document_url',
				'document_url' => $dataUri,
				'document_name' => $file->getName(),
			]];
		}

		return [[
			'type' => 'file',
			'file' => [
				'filename' => $file->getName(),
				'file_data' => $dataUri,
			],
		]];
	}

	/**
	 * @return list<array{type: string, text: string}>
	 */
	private function buildRtfContent(File $file): array {
		$document = new Document(stream_get_contents($file->fopen('rb')));
		$formatter = new HtmlFormatter('UTF-8');
		$html = $formatter->Format($document);
		return [[
			'type' => 'text',
			'text' => 'Filename:' . $file->getName() . "\nContent:\n" . $html,
		]];
	}

	/**
	 * @return list<array{type: string, text: string}>
	 */
	private function buildTextContent(File $file, string $fileType, ?string $userId): array {
		// Sanity check that this isn't a binary
		if (!str_starts_with($fileType, 'text/') && !in_array($fileType, self::VALID_TEXT_MIME_TYPES, true)) {
			throw new UserFacingProcessingException(
				'Invalid input file type: ' . $fileType,
				0,
				null,
				$this->taskUserL10n->get($userId)->t('Invalid input file type: "%1$s".', [$fileType]),
			);
		}
		return [[
			'type' => 'text',
			'text' => 'Filename:' . $file->getName() . "\nContent:\n" . stream_get_contents($file->fopen('rb')),
		]];
	}
}
