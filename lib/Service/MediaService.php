<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

use OCA\TownSquare\Db\Media;
use OCA\TownSquare\Db\MediaMapper;
use OCA\TownSquare\Exception\NotFoundException;
use OCA\TownSquare\Exception\ValidationException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotEnoughSpaceException;
use OCP\Files\NotFoundException as FilesNotFoundException;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Photos, animations and short videos on posts and comments: checks what was uploaded, and
 * keeps the result in the author's own Nextcloud files, in a "Town Square" folder, so it counts
 * towards the author's quota and is covered by the normal backups.
 */
class MediaService {
	public const FOLDER_NAME = 'Town Square';

	/** Videos take real work to convert, so a post or comment may have one. */
	public const MAX_VIDEOS = 1;

	public function __construct(
		private IRootFolder $rootFolder,
		private MediaMapper $mediaMapper,
		private SettingsService $settings,
		private ImageProcessor $images,
		private VideoProcessor $videos,
		private IUserManager $userManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Check, convert and clean everything that was uploaded. Nothing is written to the person's
	 * files here, so a post that has a problem with one file can be refused as a whole.
	 *
	 * @param mixed ...$raw the values of $request->getUploadedFile() for each field that may hold files
	 * @return list<array<string, mixed>> the prepared files, ready for store()
	 * @throws ValidationException
	 */
	public function prepareUploads(mixed ...$raw): array {
		$files = [];
		foreach ($raw as $field) {
			array_push($files, ...$this->flatten($field));
		}
		if ($files === []) {
			return [];
		}

		$max = $this->settings->getMaxImagesPerPost();
		if (count($files) > $max) {
			throw new ValidationException(sprintf('You can attach at most %d photos or videos.', $max));
		}

		$prepared = [];
		$videos = 0;
		try {
			foreach ($files as $file) {
				$name = $this->displayName($file['name']);
				$this->checkUpload($file, $name);

				$videoFormat = VideoProcessor::sniff($file['tmp_name']);
				if ($videoFormat !== null) {
					if (++$videos > self::MAX_VIDEOS) {
						throw new ValidationException('You can attach one video at a time.');
					}
					if ($file['size'] > $this->settings->getMaxVideoBytes()) {
						throw new ValidationException(sprintf(
							'“%s” is %d MB. Videos can be at most %d MB.',
							$name,
							(int)ceil($file['size'] / 1048576),
							(int)($this->settings->getMaxVideoBytes() / 1048576),
						));
					}
					$result = $this->videos->process($file['tmp_name'], $videoFormat, $name, $this->settings->getMaxVideoSeconds());
					$prepared[] = $result + ['kind' => Media::KIND_VIDEO, 'name' => $name];
					continue;
				}

				$kind = $this->images->detect($file['tmp_name']);
				if ($kind === null) {
					throw new ValidationException(sprintf(
						'“%s” is not a photo or video this server can use. Photos can be JPEG, PNG, WebP, GIF, HEIC or AVIF; videos can be MP4, MOV or WebM.',
						$name,
					));
				}
				if ($file['size'] > $this->settings->getMaxImageBytes()) {
					throw new ValidationException(sprintf(
						'“%s” is %d MB. Photos can be at most %d MB.',
						$name,
						(int)ceil($file['size'] / 1048576),
						(int)($this->settings->getMaxImageBytes() / 1048576),
					));
				}
				$result = $this->images->process($file['tmp_name'], $kind, $name);
				$prepared[] = $result + ['kind' => Media::KIND_IMAGE, 'durationMs' => 0, 'posterPath' => null, 'name' => $name];
			}
		} catch (\Throwable $e) {
			$this->discard($prepared);
			throw $e;
		}

		return $prepared;
	}

	/** Remove the temporary files of prepared uploads that will not be stored. */
	public function discard(array $prepared): void {
		foreach ($prepared as $item) {
			@unlink($item['path']);
			if (!empty($item['posterPath'])) {
				@unlink($item['posterPath']);
			}
		}
	}

	/**
	 * Save one prepared upload into the author's files and register it.
	 *
	 * @param array<string, mixed> $item one entry of the result of prepareUploads()
	 * @throws ValidationException
	 */
	public function store(string $uid, int $postId, ?int $commentId, int $position, array $item): Media {
		$folder = $this->getFolder($uid, true);
		$base = date('Y-m-d_His') . '_' . bin2hex(random_bytes(4));

		$file = null;
		$poster = null;
		try {
			$file = $this->save($folder, $base . '.' . $item['extension'], $item['path']);
			if ($item['kind'] === Media::KIND_VIDEO) {
				$poster = $this->save($folder, $base . '_poster.jpg', $item['posterPath']);
			}
		} catch (NotEnoughSpaceException) {
			$file?->delete();
			throw new ValidationException('You do not have enough storage space left for this.');
		}

		$media = new Media();
		$media->setPostId($postId);
		$media->setCommentId($commentId);
		$media->setUserId($uid);
		$media->setFileId($file->getId());
		$media->setKind($item['kind']);
		$media->setMime($item['mime']);
		$media->setWidth($item['width']);
		$media->setHeight($item['height']);
		$media->setPosition($position);
		$media->setPosterFileId($poster?->getId());
		$media->setDurationMs($item['durationMs']);
		$media->setAnimated($item['animated'] ? 1 : 0);
		return $this->mediaMapper->insert($media);
	}

	/**
	 * @throws NotFoundException
	 */
	public function getFile(Media $media, ?string $fallbackOwner = null): File {
		return $this->open($media->getUserId() ?? $fallbackOwner, $media->getFileId());
	}

	/**
	 * @throws NotFoundException
	 */
	public function getPoster(Media $media, ?string $fallbackOwner = null): File {
		if ($media->getPosterFileId() === null) {
			throw new NotFoundException('No preview picture');
		}
		return $this->open($media->getUserId() ?? $fallbackOwner, $media->getPosterFileId());
	}

	/**
	 * Delete the files of media that is being removed. The rows are removed by the caller.
	 *
	 * @param Media[] $items
	 */
	public function deleteFiles(array $items, ?string $fallbackOwner = null): void {
		foreach ($items as $media) {
			$owner = $media->getUserId() ?? $fallbackOwner;
			// A deleted account's files go with its home, and asking for the home would only recreate it.
			if ($owner === null || !$this->userManager->userExists($owner)) {
				continue;
			}
			foreach ([$media->getFileId(), $media->getPosterFileId()] as $fileId) {
				if ($fileId === null) {
					continue;
				}
				try {
					$this->open($owner, $fileId)->delete();
				} catch (NotFoundException|FilesNotFoundException) {
					// already gone
				} catch (\Throwable $e) {
					$this->logger->warning('Town Square could not delete a media file', ['exception' => $e]);
				}
			}
		}
	}

	/**
	 * What the interface needs to show a piece of media.
	 *
	 * @return array{id: int, kind: string, mime: string, width: int, height: int, animated: bool, duration: float, poster: bool}
	 */
	public function describe(Media $media): array {
		return [
			'id' => $media->getId(),
			'kind' => $media->getKind(),
			'mime' => $media->getMime(),
			'width' => $media->getWidth(),
			'height' => $media->getHeight(),
			'animated' => $media->getAnimated() === 1,
			'duration' => round($media->getDurationMs() / 1000, 1),
			'poster' => $media->getPosterFileId() !== null,
		];
	}

	/**
	 * @throws NotFoundException
	 */
	private function open(?string $ownerUid, int $fileId): File {
		if ($ownerUid === null) {
			throw new NotFoundException('File not found');
		}
		try {
			$nodes = $this->rootFolder->getUserFolder($ownerUid)->getById($fileId);
		} catch (\Throwable $e) {
			$this->logger->warning('Town Square could not open the files of ' . $ownerUid, ['exception' => $e]);
			throw new NotFoundException('File not found');
		}
		foreach ($nodes as $node) {
			if ($node instanceof File) {
				return $node;
			}
		}
		// The author removed the file in the Files app.
		throw new NotFoundException('File not found');
	}

	private function save(Folder $folder, string $name, string $path): File {
		$stream = fopen($path, 'rb');
		if ($stream === false) {
			throw new ValidationException('A prepared file could not be read.');
		}
		try {
			return $folder->newFile($name, $stream);
		} finally {
			if (is_resource($stream)) {
				fclose($stream);
			}
		}
	}

	private function getFolder(string $uid, bool $create): ?Folder {
		$home = $this->rootFolder->getUserFolder($uid);
		if ($home->nodeExists(self::FOLDER_NAME)) {
			$node = $home->get(self::FOLDER_NAME);
			if ($node instanceof Folder) {
				return $node;
			}
			throw new ValidationException('A file called "' . self::FOLDER_NAME . '" is in the way. Rename it to post photos and videos.');
		}
		return $create ? $home->newFolder(self::FOLDER_NAME) : null;
	}

	/**
	 * @param array{error: int, tmp_name: string, size: int} $file
	 * @throws ValidationException
	 */
	private function checkUpload(array $file, string $name): void {
		$error = $file['error'];
		if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
			throw new ValidationException(sprintf(
				'“%s” is larger than this server allows in one upload (PHP currently allows %s). Ask your administrator to raise upload_max_filesize and post_max_size.',
				$name,
				(string)ini_get('upload_max_filesize'),
			));
		}
		if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
			throw new ValidationException(sprintf('“%s” could not be uploaded. Please try again.', $name));
		}
	}

	/** A name that is safe to show back to the person: no control characters, not too long. */
	private function displayName(string $name): string {
		$name = basename(str_replace('\\', '/', $name));
		$name = (string)preg_replace('/[\x00-\x1F\x7F\p{Cf}]+/u', '', $name);
		if (mb_strlen($name) > 60) {
			$name = mb_substr($name, 0, 57) . '…';
		}
		return $name === '' ? 'file' : $name;
	}

	/**
	 * @return list<array{error: int, tmp_name: string, size: int, name: string}>
	 */
	private function flatten(mixed $raw): array {
		if (!is_array($raw) || !isset($raw['tmp_name'])) {
			return [];
		}

		$files = [];
		if (is_array($raw['tmp_name'])) {
			foreach ($raw['tmp_name'] as $i => $tmp) {
				$files[] = [
					'error' => (int)($raw['error'][$i] ?? UPLOAD_ERR_NO_FILE),
					'tmp_name' => (string)$tmp,
					'size' => (int)($raw['size'][$i] ?? 0),
					'name' => (string)($raw['name'][$i] ?? ''),
				];
			}
		} else {
			$files[] = [
				'error' => (int)($raw['error'] ?? UPLOAD_ERR_NO_FILE),
				'tmp_name' => (string)$raw['tmp_name'],
				'size' => (int)($raw['size'] ?? 0),
				'name' => (string)($raw['name'] ?? ''),
			];
		}

		// A form submitted with no file selected still sends one empty entry.
		return array_values(array_filter($files, fn (array $f) => $f['error'] !== UPLOAD_ERR_NO_FILE));
	}
}
