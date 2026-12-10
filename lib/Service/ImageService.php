<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

use OCA\TownSquare\Db\PostImage;
use OCA\TownSquare\Db\PostImageMapper;
use OCA\TownSquare\Exception\NotFoundException;
use OCA\TownSquare\Exception\ValidationException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotEnoughSpaceException;
use OCP\Files\NotFoundException as FilesNotFoundException;
use Psr\Log\LoggerInterface;

/**
 * Validates uploaded images and keeps them in the author's own Nextcloud files,
 * in a "Town Square" folder, so they count towards the author's quota and are
 * covered by the normal backups.
 */
class ImageService {
	public const FOLDER_NAME = 'Town Square';

	/** Only formats every browser can show and that cannot carry scripts (no SVG). */
	private const ALLOWED_TYPES = [
		'image/jpeg' => 'jpg',
		'image/png' => 'png',
		'image/webp' => 'webp',
		'image/gif' => 'gif',
	];

	/**
	 * Largest picture, in pixels, that will be accepted (50 megapixels, which covers every
	 * current phone camera). The file size limit does not protect against this: a flat-colour
	 * picture of 20000 x 20000 pixels is only a few kilobytes yet needs about 1.6 GB of memory
	 * to open. The size is read from the file header and checked before anything is decoded.
	 */
	public const MAX_PIXELS = 50_000_000;
	public const MAX_SIDE = 20_000;

	public function __construct(
		private IRootFolder $rootFolder,
		private PostImageMapper $imageMapper,
		private SettingsService $settings,
		private LoggerInterface $logger,
		private MetadataStripper $stripper,
	) {
	}

	/**
	 * Turn the raw $_FILES entry (single or multiple) into a flat list and check each file.
	 *
	 * @param mixed $raw value of $request->getUploadedFile('images')
	 * @return list<array{tmp_name: string, size: int, mime: string, width: int, height: int}>
	 * @throws ValidationException
	 */
	public function validateUploads(mixed $raw): array {
		$files = $this->flatten($raw);
		if ($files === []) {
			return [];
		}

		$max = $this->settings->getMaxImagesPerPost();
		if (count($files) > $max) {
			throw new ValidationException(sprintf('You can attach at most %d images to a post.', $max));
		}

		$maxBytes = $this->settings->getMaxImageBytes();
		$finfo = new \finfo(FILEINFO_MIME_TYPE);
		$validated = [];

		foreach ($files as $file) {
			$error = $file['error'];
			if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
				throw new ValidationException('An image is larger than the server allows.');
			}
			if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
				throw new ValidationException('An image could not be uploaded. Please try again.');
			}
			if ($file['size'] > $maxBytes) {
				throw new ValidationException(sprintf('Images can be at most %d MB.', (int)($maxBytes / 1024 / 1024)));
			}

			// Trust the file content, never the name or the browser-supplied type.
			$mime = (string)$finfo->file($file['tmp_name']);
			if (!isset(self::ALLOWED_TYPES[$mime])) {
				throw new ValidationException('Only JPEG, PNG, WebP and GIF images can be posted.');
			}
			$info = @getimagesize($file['tmp_name']);
			if ($info === false || $info[0] < 1 || $info[1] < 1) {
				throw new ValidationException('One of the files is not a valid image.');
			}

			// getimagesize() reads one size field and different programs trust different
			// fields, so a file can claim to be small to this check and be huge to a browser.
			// The size is therefore taken from the file's own structure: JPEG by a strict
			// header parser, the other formats by the stripper, which checks every size field
			// and refuses files whose fields disagree.
			$clean = null;
			if ($mime === 'image/jpeg') {
				[$width, $height] = $this->stripper->jpegSize($file['tmp_name']);
			} else {
				$original = file_get_contents($file['tmp_name']);
				if ($original === false) {
					throw new ValidationException('An image could not be read.');
				}
				$clean = $this->stripper->strip($mime, $original);
				$width = $clean['width'];
				$height = $clean['height'];
			}

			$validated[] = [
				'tmp_name' => $file['tmp_name'],
				'size' => $file['size'],
				'mime' => $mime,
				'width' => $width,
				'height' => $height,
				'clean' => $clean['data'] ?? null,
			];
		}

		return $validated;
	}

	/**
	 * Save one validated upload into the author's files and register it with the post.
	 *
	 * @param array{tmp_name: string, size: int, mime: string, width: int, height: int} $upload
	 * @throws ValidationException
	 */
	public function store(string $uid, int $postId, int $position, array $upload): PostImage {
		$folder = $this->getFolder($uid, true);
		$extension = self::ALLOWED_TYPES[$upload['mime']];
		$name = date('Y-m-d_His') . '_' . bin2hex(random_bytes(4)) . '.' . $extension;

		$width = $upload['width'];
		$height = $upload['height'];

		// Photos and screenshots can carry GPS position, device and software details and free
		// text. Other members must not get those, so every format is cleaned before it is
		// stored. A file that cannot be cleaned is refused: storing it as it is would leak.
		if ($upload['mime'] === 'image/jpeg') {
			// JPEG is re-encoded, which also applies the EXIF rotation so the picture is not left sideways.
			$clean = $this->stripJpegMetadata($upload['tmp_name']);
			if ($clean === null) {
				throw new ValidationException('One of the images is damaged and could not be processed.');
			}
			[$content, $width, $height] = $clean;
		} else {
			// PNG, WebP and GIF were rewritten without decoding during validation, so the picture itself is untouched.
			$content = $upload['clean'] ?? throw new ValidationException('An image could not be read.');
		}

		try {
			$file = $folder->newFile($name, $content);
		} catch (NotEnoughSpaceException) {
			throw new ValidationException('You do not have enough storage space left for this image.');
		}

		$image = new PostImage();
		$image->setPostId($postId);
		$image->setFileId($file->getId());
		$image->setMime($upload['mime']);
		$image->setWidth($width);
		$image->setHeight($height);
		$image->setPosition($position);
		return $this->imageMapper->insert($image);
	}

	/**
	 * @throws NotFoundException
	 */
	public function getFile(string $ownerUid, PostImage $image): File {
		try {
			$nodes = $this->rootFolder->getUserFolder($ownerUid)->getById($image->getFileId());
		} catch (\Throwable $e) {
			$this->logger->warning('Town Square could not open the files of ' . $ownerUid, ['exception' => $e]);
			throw new NotFoundException('Image not found');
		}
		foreach ($nodes as $node) {
			if ($node instanceof File) {
				return $node;
			}
		}
		// The author removed the file in the Files app.
		throw new NotFoundException('Image not found');
	}

	/**
	 * @param PostImage[] $images
	 */
	public function deleteFiles(string $ownerUid, array $images): void {
		foreach ($images as $image) {
			try {
				$this->getFile($ownerUid, $image)->delete();
			} catch (NotFoundException|FilesNotFoundException) {
				// already gone
			} catch (\Throwable $e) {
				$this->logger->warning('Town Square could not delete an image file', ['exception' => $e]);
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
			throw new ValidationException('A file called "' . self::FOLDER_NAME . '" is in the way. Rename it to post images.');
		}
		return $create ? $home->newFolder(self::FOLDER_NAME) : null;
	}

	/**
	 * @return list<array{error: int, tmp_name: string, size: int}>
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
				];
			}
		} else {
			$files[] = [
				'error' => (int)($raw['error'] ?? UPLOAD_ERR_NO_FILE),
				'tmp_name' => (string)$raw['tmp_name'],
				'size' => (int)($raw['size'] ?? 0),
			];
		}

		// A form submitted with no file selected still sends one empty entry.
		return array_values(array_filter($files, fn (array $f) => $f['error'] !== UPLOAD_ERR_NO_FILE));
	}

	/**
	 * Re-encode a JPEG so that EXIF/XMP metadata (including GPS) is gone, applying the
	 * EXIF orientation first so the picture is not left sideways.
	 *
	 * @return array{0: string, 1: int, 2: int}|null encoded bytes, width, height; null if it could not be done
	 */
	private function stripJpegMetadata(string $path): ?array {
		if (!function_exists('imagecreatefromjpeg') || !function_exists('imagejpeg')) {
			return null;
		}

		$orientation = 1;
		if (function_exists('exif_read_data')) {
			$exif = @exif_read_data($path);
			if (is_array($exif) && isset($exif['Orientation'])) {
				$orientation = (int)$exif['Orientation'];
			}
		}

		$image = @imagecreatefromjpeg($path);
		if ($image === false) {
			return null;
		}
		// Belt and braces: the decoder's own idea of the size must match what was checked.
		$this->stripper->assertSize(imagesx($image), imagesy($image));

		switch ($orientation) {
			case 2:
				imageflip($image, IMG_FLIP_HORIZONTAL);
				break;
			case 3:
				$image = imagerotate($image, 180, 0) ?: $image;
				break;
			case 4:
				imageflip($image, IMG_FLIP_VERTICAL);
				break;
			case 5:
				imageflip($image, IMG_FLIP_HORIZONTAL);
				$image = imagerotate($image, 90, 0) ?: $image;
				break;
			case 6:
				$image = imagerotate($image, -90, 0) ?: $image;
				break;
			case 7:
				imageflip($image, IMG_FLIP_HORIZONTAL);
				$image = imagerotate($image, -90, 0) ?: $image;
				break;
			case 8:
				$image = imagerotate($image, 90, 0) ?: $image;
				break;
		}

		ob_start();
		$ok = imagejpeg($image, null, 90);
		$bytes = ob_get_clean();
		$width = imagesx($image);
		$height = imagesy($image);
		imagedestroy($image);

		if (!$ok || $bytes === false || $bytes === '') {
			return null;
		}
		return [$bytes, $width, $height];
	}
}
