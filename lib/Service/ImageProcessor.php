<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

use OCA\TownSquare\Exception\ValidationException;
use OCP\ITempManager;

/**
 * Checks an uploaded picture, converts it if browsers could not show it, shrinks it to a
 * sensible size and removes everything from it that should not be shared.
 *
 * Phones take big pictures (a modern phone photo is 12 to 48 megapixels and 3 to 10 MB, or more
 * as a PNG), so uploads are allowed to be large and are compressed here. What is kept is at most
 * MAX_DIMENSION pixels on the long side as a JPEG of about 0.5 to 2 MB, which looks the same on
 * any screen a feed is read on.
 *
 * - JPEG: re-encoded (which removes EXIF, GPS and the rest, and applies the camera's rotation).
 * - HEIC, HEIF, AVIF: converted to JPEG first, then handled as a JPEG.
 * - PNG, WebP: cleaned at the container level; only resized or recompressed when too big.
 * - GIF and animated WebP or PNG: cleaned at the container level and otherwise left alone, because
 *   re-encoding would freeze the animation. They are limited in size and length instead.
 */
class ImageProcessor {
	/** Longest side that is kept. 2560 pixels is a full-screen picture on a 1440p monitor. */
	public const MAX_DIMENSION = 2560;
	public const JPEG_QUALITY = 85;
	/** The biggest file that is stored, whatever was uploaded. */
	public const MAX_STORED_BYTES = 12 * 1024 * 1024;
	/** An opaque PNG bigger than this is stored as a JPEG instead: it is almost certainly a photo. */
	private const PNG_KEEP_BYTES = 2_500_000;

	private const NAMES = [
		'image/jpeg' => 'JPEG',
		'image/png' => 'PNG',
		'image/webp' => 'WebP',
		'image/gif' => 'GIF',
	];

	public function __construct(
		private MetadataStripper $stripper,
		private HeicConverter $heic,
		private ITempManager $tempManager,
	) {
	}

	/**
	 * What kind of picture a file is, by its content. Null if it is not one we handle.
	 *
	 * @return 'image/jpeg'|'image/png'|'image/webp'|'image/gif'|'HEIC'|'AVIF'|null
	 */
	public function detect(string $path): ?string {
		$heif = HeicConverter::sniff($path);
		if ($heif !== null) {
			return $heif;
		}
		$mime = (string)(new \finfo(FILEINFO_MIME_TYPE))->file($path);
		return isset(self::NAMES[$mime]) ? $mime : null;
	}

	/**
	 * @param string $kind the result of detect()
	 * @param string $name the name the person gave the file, for messages
	 * @return array{path: string, mime: string, extension: string, width: int, height: int, animated: bool}
	 * @throws ValidationException
	 */
	public function process(string $path, string $kind, string $name): array {
		try {
			return $this->dispatch($path, $kind, $name);
		} catch (ValidationException $e) {
			// The size and format checks do not know the file's name; the person needs to know which file it was.
			if (str_starts_with($e->getMessage(), 'One of the images')) {
				throw new ValidationException(sprintf('“%s” is damaged and could not be processed.', $name), 0, $e);
			}
			throw $e;
		}
	}

	/**
	 * @return array{path: string, mime: string, extension: string, width: int, height: int, animated: bool}
	 * @throws ValidationException
	 */
	private function dispatch(string $path, string $kind, string $name): array {
		if ($kind === 'HEIC' || $kind === 'AVIF') {
			$converted = $this->heic->toJpeg($path, $kind, $name);
			try {
				return $this->processJpeg($converted, $name);
			} finally {
				@unlink($converted);
			}
		}
		if ($kind === 'image/jpeg') {
			return $this->processJpeg($path, $name);
		}

		$data = @file_get_contents($path);
		if ($data === false) {
			throw new ValidationException(sprintf('“%s” could not be read.', $name));
		}
		$clean = $this->stripper->strip($kind, $data);
		unset($data);

		if ($clean['animated']) {
			if (strlen($clean['data']) > self::MAX_STORED_BYTES) {
				throw new ValidationException(sprintf(
					'“%s” is an animation of %.1f MB. Animations cannot be shrunk here, and the limit is %d MB. Try a shorter or smaller one, or post it as a video.',
					$name,
					strlen($clean['data']) / 1048576,
					self::MAX_STORED_BYTES / 1048576,
				));
			}
			return $this->write($clean['data'], $kind, $clean['width'], $clean['height'], true);
		}

		return match ($kind) {
			'image/png' => $this->processPng($clean, $name),
			'image/webp' => $this->processWebp($clean, $name),
			default => $this->processStillGif($clean, $name),
		};
	}

	/**
	 * @return array{path: string, mime: string, extension: string, width: int, height: int, animated: bool}
	 * @throws ValidationException
	 */
	private function processJpeg(string $path, string $name): array {
		[$width, $height] = $this->stripper->jpegSize($path);
		$profile = JpegIcc::extract($path);

		$image = $this->decode($path, 'imagecreatefromjpeg', $width, $height, $name);
		$image = $this->applyOrientation($image, $this->exifOrientation($path));
		// Belt and braces: the decoder's own idea of the size must match what was checked.
		$this->stripper->assertSize(imagesx($image), imagesy($image));

		[$image, $bytes] = $this->shrinkToFit($image, $name, fn ($img, $quality) => $this->encodeJpeg($img, $quality));
		$finalWidth = imagesx($image);
		$finalHeight = imagesy($image);
		imagedestroy($image);

		if ($profile !== null) {
			$bytes = JpegIcc::inject($bytes, $profile);
		}
		return $this->write($bytes, 'image/jpeg', $finalWidth, $finalHeight, false);
	}

	/**
	 * @param array{data: string, width: int, height: int, frames: int, animated: bool} $clean
	 * @return array{path: string, mime: string, extension: string, width: int, height: int, animated: bool}
	 * @throws ValidationException
	 */
	private function processPng(array $clean, string $name): array {
		$bytes = strlen($clean['data']);
		$alpha = $this->pngHasAlpha($clean['data']);
		$fits = max($clean['width'], $clean['height']) <= self::MAX_DIMENSION;

		if ($fits && $bytes <= self::MAX_STORED_BYTES && ($alpha || $bytes <= self::PNG_KEEP_BYTES)) {
			return $this->write($clean['data'], 'image/png', $clean['width'], $clean['height'], false);
		}

		$tmp = $this->tempFile('.png');
		file_put_contents($tmp, $clean['data']);
		try {
			$image = $this->decode($tmp, 'imagecreatefrompng', $clean['width'], $clean['height'], $name);
		} finally {
			@unlink($tmp);
		}
		$image = $this->fitInside($image);

		if (!$alpha) {
			// A big opaque PNG is a photo or a screenshot of one: as a JPEG it is a tenth of the size.
			[$image, $jpeg] = $this->shrinkToFit($image, $name, fn ($img, $quality) => $this->encodeJpeg($img, $quality));
			$result = $this->write($jpeg, 'image/jpeg', imagesx($image), imagesy($image), false);
			imagedestroy($image);
			return $result;
		}

		imagealphablending($image, false);
		imagesavealpha($image, true);
		ob_start();
		imagepng($image, null, 7);
		$png = (string)ob_get_clean();
		$width = imagesx($image);
		$height = imagesy($image);
		imagedestroy($image);
		if (strlen($png) > self::MAX_STORED_BYTES) {
			throw $this->tooBig($name, strlen($png));
		}
		return $this->write($png, 'image/png', $width, $height, false);
	}

	/**
	 * @param array{data: string, width: int, height: int, frames: int, animated: bool} $clean
	 * @return array{path: string, mime: string, extension: string, width: int, height: int, animated: bool}
	 * @throws ValidationException
	 */
	private function processWebp(array $clean, string $name): array {
		$fits = max($clean['width'], $clean['height']) <= self::MAX_DIMENSION;
		if ($fits && strlen($clean['data']) <= self::MAX_STORED_BYTES) {
			return $this->write($clean['data'], 'image/webp', $clean['width'], $clean['height'], false);
		}
		if (!function_exists('imagecreatefromwebp') || !function_exists('imagewebp')) {
			throw $this->tooBig($name, strlen($clean['data']));
		}

		$tmp = $this->tempFile('.webp');
		file_put_contents($tmp, $clean['data']);
		try {
			$image = $this->decode($tmp, 'imagecreatefromwebp', $clean['width'], $clean['height'], $name);
		} finally {
			@unlink($tmp);
		}
		$image = $this->fitInside($image);
		imagealphablending($image, false);
		imagesavealpha($image, true);
		ob_start();
		imagewebp($image, null, self::JPEG_QUALITY);
		$webp = (string)ob_get_clean();
		$width = imagesx($image);
		$height = imagesy($image);
		imagedestroy($image);
		if ($webp === '' || strlen($webp) > self::MAX_STORED_BYTES) {
			throw $this->tooBig($name, strlen($webp));
		}
		return $this->write($webp, 'image/webp', $width, $height, false);
	}

	/**
	 * @param array{data: string, width: int, height: int, frames: int, animated: bool} $clean
	 * @return array{path: string, mime: string, extension: string, width: int, height: int, animated: bool}
	 * @throws ValidationException
	 */
	private function processStillGif(array $clean, string $name): array {
		if (strlen($clean['data']) > self::MAX_STORED_BYTES) {
			throw $this->tooBig($name, strlen($clean['data']));
		}
		return $this->write($clean['data'], 'image/gif', $clean['width'], $clean['height'], false);
	}

	/**
	 * Encode, and if the result is too big for what is stored, try again smaller until it fits.
	 *
	 * @param callable(\GdImage, int): string $encode
	 * @return array{0: \GdImage, 1: string} the picture as it ended up, and its encoded bytes
	 * @throws ValidationException
	 */
	private function shrinkToFit(\GdImage $image, string $name, callable $encode): array {
		$image = $this->fitInside($image);
		$steps = [[self::JPEG_QUALITY, 1.0], [78, 1.0], [70, 0.75], [62, 0.6]];
		foreach ($steps as [$quality, $scale]) {
			if ($scale < 1.0) {
				$smaller = imagescale($image, max(1, (int)(imagesx($image) * $scale)), -1, IMG_BICUBIC);
				if ($smaller !== false) {
					imagedestroy($image);
					$image = $smaller;
				}
			}
			$bytes = $encode($image, $quality);
			if ($bytes !== '' && strlen($bytes) <= self::MAX_STORED_BYTES) {
				return [$image, $bytes];
			}
		}
		imagedestroy($image);
		throw $this->tooBig($name, 0);
	}

	/** Scale a picture down so that its longest side is at most MAX_DIMENSION. */
	private function fitInside(\GdImage $image): \GdImage {
		$width = imagesx($image);
		$height = imagesy($image);
		$longest = max($width, $height);
		if ($longest <= self::MAX_DIMENSION) {
			return $image;
		}
		$factor = self::MAX_DIMENSION / $longest;
		$newWidth = max(1, (int)round($width * $factor));
		$newHeight = max(1, (int)round($height * $factor));
		$scaled = imagecreatetruecolor($newWidth, $newHeight);
		if ($scaled === false) {
			return $image;
		}
		imagealphablending($scaled, false);
		imagesavealpha($scaled, true);
		imagefill($scaled, 0, 0, imagecolorallocatealpha($scaled, 0, 0, 0, 127));
		imagecopyresampled($scaled, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
		imagedestroy($image);
		return $scaled;
	}

	private function encodeJpeg(\GdImage $image, int $quality): string {
		// JPEG has no transparency: put the picture on white, which is what a viewer would see on a light page.
		$flat = imagecreatetruecolor(imagesx($image), imagesy($image));
		if ($flat === false) {
			return '';
		}
		imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
		imagealphablending($flat, true);
		imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
		imageinterlace($flat, true); // progressive: shows a rough picture early on a slow connection
		ob_start();
		$ok = imagejpeg($flat, null, $quality);
		$bytes = (string)ob_get_clean();
		imagedestroy($flat);
		return $ok ? $bytes : '';
	}

	/**
	 * Open a picture with the image library, after making sure the server has the memory for it.
	 *
	 * @param callable-string $decoder
	 * @throws ValidationException
	 */
	private function decode(string $path, string $decoder, int $width, int $height, string $name): \GdImage {
		if (!function_exists($decoder)) {
			throw new ValidationException('This server cannot process pictures (PHP\'s GD extension is missing).');
		}
		$this->ensureMemory($width * $height * 5 + 24 * 1024 * 1024, $name);
		$image = @$decoder($path);
		if ($image === false) {
			throw new ValidationException(sprintf('“%s” is damaged and could not be processed.', $name));
		}
		return $image;
	}

	/**
	 * Opening a picture takes about five bytes per pixel. A 48 megapixel photo needs a quarter of
	 * a gigabyte, which is more than PHP is allowed by default on many servers. Raise the allowance
	 * for this request if possible, otherwise say so instead of letting PHP die half way.
	 *
	 * @throws ValidationException
	 */
	private function ensureMemory(int $needed, string $name): void {
		$limit = $this->memoryLimit();
		if ($limit === -1) {
			return;
		}
		$free = $limit - memory_get_usage(true);
		if ($needed <= $free) {
			return;
		}
		$wanted = memory_get_usage(true) + $needed + 32 * 1024 * 1024;
		if ($wanted <= 1536 * 1024 * 1024 && @ini_set('memory_limit', (string)$wanted) !== false) {
			return;
		}
		throw new ValidationException(sprintf(
			'“%s” is too large for this server to process (it needs about %d MB of memory and %d MB are available). Choose a smaller picture, or ask your administrator to raise PHP\'s memory limit.',
			$name,
			(int)ceil($needed / 1048576),
			max(0, (int)floor($free / 1048576)),
		));
	}

	private function memoryLimit(): int {
		$value = trim((string)ini_get('memory_limit'));
		if ($value === '' || $value === '-1') {
			return -1;
		}
		$number = (int)$value;
		return match (strtolower(substr($value, -1))) {
			'g' => $number * 1024 ** 3,
			'm' => $number * 1024 ** 2,
			'k' => $number * 1024,
			default => $number,
		};
	}

	private function exifOrientation(string $path): int {
		if (!function_exists('exif_read_data')) {
			return 1;
		}
		$exif = @exif_read_data($path);
		return (is_array($exif) && isset($exif['Orientation'])) ? (int)$exif['Orientation'] : 1;
	}

	private function applyOrientation(\GdImage $image, int $orientation): \GdImage {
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
		return $image;
	}

	/** Whether a PNG has transparency: a colour type with an alpha channel, or a transparency chunk. */
	private function pngHasAlpha(string $png): bool {
		$colourType = ord($png[25] ?? "\0");
		return $colourType === 4 || $colourType === 6 || str_contains($png, 'tRNS');
	}

	private function tooBig(string $name, int $bytes): ValidationException {
		return new ValidationException(sprintf(
			'“%s” is still too big after shrinking it%s (the most that is stored is %d MB). Choose a smaller picture.',
			$name,
			$bytes > 0 ? sprintf(' to %.1f MB', $bytes / 1048576) : '',
			self::MAX_STORED_BYTES / 1048576,
		));
	}

	/**
	 * @return array{path: string, mime: string, extension: string, width: int, height: int, animated: bool}
	 * @throws ValidationException
	 */
	private function write(string $bytes, string $mime, int $width, int $height, bool $animated): array {
		$extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$mime];
		$path = $this->tempFile('.' . $extension);
		if (file_put_contents($path, $bytes) === false) {
			throw new ValidationException('The server could not save a temporary file.');
		}
		return ['path' => $path, 'mime' => $mime, 'extension' => $extension, 'width' => $width, 'height' => $height, 'animated' => $animated];
	}

	private function tempFile(string $suffix): string {
		$path = $this->tempManager->getTemporaryFile($suffix);
		if ($path === false) {
			throw new ValidationException('The server could not create a temporary file.');
		}
		return $path;
	}
}
