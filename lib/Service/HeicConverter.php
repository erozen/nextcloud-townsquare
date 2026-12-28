<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

use OCA\TownSquare\Exception\ValidationException;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;

/**
 * Turns the photo formats that phones produce but browsers cannot show (HEIC and HEIF from
 * iPhones and many Android phones, and AVIF) into an ordinary JPEG.
 *
 * It uses whichever of these the server has, best first: PHP's Imagick extension, the
 * ImageMagick command line (`magick` or `convert`), or libheif's `heif-convert`. The
 * conversion also applies the photo's rotation and fits it inside the largest size that is
 * kept, so the result is small enough for the next stage to open without much memory.
 *
 * The file is untrusted. It is only ever opened as the format it was recognised as (so the
 * many other things ImageMagick can read are out of reach), with limits on memory, pixels and
 * time, and its size is read from the header and checked before anything is decoded.
 */
class HeicConverter {
	/** Brands in the first box of a HEIF file that mean "a photo, not a video". */
	private const HEIC_BRANDS = ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'hevm', 'hevs', 'mif1', 'msf1', 'heif'];
	private const AVIF_BRANDS = ['avif', 'avis'];

	public function __construct(
		private MediaTools $tools,
		private MetadataStripper $stripper,
		private ITempManager $tempManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Recognise a HEIF-family photo by its content.
	 *
	 * @return 'HEIC'|'AVIF'|null the format name ImageMagick uses, or null for anything else
	 */
	public static function sniff(string $path): ?string {
		$head = @file_get_contents($path, false, null, 0, 512);
		if ($head === false || strlen($head) < 16 || substr($head, 4, 4) !== 'ftyp') {
			return null;
		}
		$boxSize = unpack('N', substr($head, 0, 4))[1];
		$end = min(strlen($head), max(16, $boxSize));

		$brands = [substr($head, 8, 4)];
		for ($i = 16; $i + 4 <= $end; $i += 4) {
			$brands[] = substr($head, $i, 4);
		}

		if (array_intersect($brands, self::AVIF_BRANDS) !== []) {
			return 'AVIF';
		}
		if (array_intersect($brands, self::HEIC_BRANDS) !== []) {
			return 'HEIC';
		}
		return null;
	}

	/**
	 * The size of the picture as its header states it: the biggest "image spatial extents"
	 * property in the file, or null when the header could not be read from the start of the file.
	 *
	 * @return array{0: int, 1: int}|null
	 */
	public function declaredSize(string $path): ?array {
		$data = @file_get_contents($path, false, null, 0, 4_000_000);
		if ($data === false) {
			return null;
		}
		$best = null;
		$this->walkBoxes($data, 0, strlen($data), 0, $best);
		return $best;
	}

	/**
	 * @param-out array{0: int, 1: int}|null $best
	 */
	private function walkBoxes(string $data, int $start, int $end, int $depth, ?array &$best): void {
		if ($depth > 6) {
			return;
		}
		$position = $start;
		while ($position + 8 <= $end) {
			$size = unpack('N', substr($data, $position, 4))[1];
			$type = substr($data, $position + 4, 4);
			$header = 8;
			if ($size === 1) {
				if ($position + 16 > $end) {
					return;
				}
				$high = unpack('N', substr($data, $position + 8, 4))[1];
				$low = unpack('N', substr($data, $position + 12, 4))[1];
				if ($high > 0) {
					return;
				}
				$size = $low;
				$header = 16;
			} elseif ($size === 0) {
				$size = $end - $position;
			}
			if ($size < $header || $position + $size > $end) {
				// A box that runs past the part of the file that was read: stop here.
				return;
			}

			if ($type === 'ispe' && $size >= $header + 12) {
				$width = unpack('N', substr($data, $position + $header + 4, 4))[1];
				$height = unpack('N', substr($data, $position + $header + 8, 4))[1];
				if ($best === null || $width * $height > $best[0] * $best[1]) {
					$best = [$width, $height];
				}
			} elseif ($type === 'meta') {
				// A "full box": four bytes of version and flags come before the children.
				$this->walkBoxes($data, $position + $header + 4, $position + $size, $depth + 1, $best);
			} elseif ($type === 'iprp' || $type === 'ipco') {
				$this->walkBoxes($data, $position + $header, $position + $size, $depth + 1, $best);
			}
			$position += $size;
		}
	}

	/**
	 * Whether this server can convert such photos.
	 */
	public function isAvailable(): bool {
		return $this->tools->capabilities()['heic']['ok'];
	}

	/**
	 * @param 'HEIC'|'AVIF' $format
	 * @return string path of a temporary JPEG file
	 * @throws ValidationException
	 */
	public function toJpeg(string $path, string $format, string $name): string {
		if (!$this->isAvailable()) {
			throw new ValidationException(sprintf(
				'“%s” is a %s photo, and this server cannot convert those yet. Choose a JPEG instead, or ask your administrator to install ImageMagick with HEIC support.',
				$name,
				$format,
			));
		}

		$declared = $this->declaredSize($path);
		if ($declared !== null) {
			// Checked before anything is opened, whatever the size of the file.
			$this->stripper->assertSize($declared[0], $declared[1]);
		}

		$out = $this->tempManager->getTemporaryFile('.jpg');
		if ($out === false) {
			throw new ValidationException('The server could not create a temporary file.');
		}

		try {
			$via = $this->tools->capabilities()['heic']['via'];
			$done = match ($via) {
				'Imagick' => $this->withImagick($path, $format, $out),
				'heif-convert' => $this->withHeifConvert($path, $out),
				default => $this->withCommandLine($path, $format, $out),
			};
		} catch (ValidationException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$this->logger->warning('Town Square could not convert a ' . $format . ' photo', ['exception' => $e]);
			$done = false;
		}

		if (!$done || !is_file($out) || filesize($out) < 100) {
			throw new ValidationException(sprintf(
				'“%s” could not be converted. The photo may be damaged, or use a variant of %s this server cannot read.',
				$name,
				$format,
			));
		}
		return $out;
	}

	private function withImagick(string $path, string $format, string $out): bool {
		$max = ImageProcessor::MAX_DIMENSION;
		\Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MEMORY, 768 * 1024 * 1024);
		\Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MAP, 1024 * 1024 * 1024);
		\Imagick::setResourceLimit(\Imagick::RESOURCETYPE_AREA, 250_000_000);
		\Imagick::setResourceLimit(\Imagick::RESOURCETYPE_DISK, 2 * 1024 * 1024 * 1024);
		\Imagick::setResourceLimit(\Imagick::RESOURCETYPE_TIME, 90);

		$image = new \Imagick();
		try {
			// The format is named, so the file is read as that and nothing else. [0] is the main picture.
			$image->readImage($format . ':' . $path . '[0]');
			if (method_exists($image, 'autoOrient')) {
				$image->autoOrient();
			}
			if ($image->getImageAlphaChannel()) {
				$image->setImageBackgroundColor('white');
				$flat = $image->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
				$image->clear();
				$image = $flat;
			}
			if ($image->getImageWidth() > $max || $image->getImageHeight() > $max) {
				$image->resizeImage($max, $max, \Imagick::FILTER_LANCZOS, 1, true);
			}
			// Keep the colour profile (phones use wide-gamut ones), drop everything else.
			foreach ($image->getImageProfiles('*', false) as $profile) {
				if ($profile !== 'icc') {
					$image->removeImageProfile($profile);
				}
			}
			$image->setImageFormat('jpeg');
			$image->setImageCompressionQuality(92);
			return $image->writeImage('JPEG:' . $out);
		} finally {
			$image->clear();
		}
	}

	private function withCommandLine(string $path, string $format, string $out): bool {
		$program = $this->tools->binary('magick') ?? $this->tools->binary('convert');
		if ($program === null) {
			return false;
		}
		$max = ImageProcessor::MAX_DIMENSION;
		$result = $this->tools->run([
			$program,
			'-limit', 'memory', '768MiB',
			'-limit', 'map', '1GiB',
			'-limit', 'area', '250MP',
			'-limit', 'disk', '2GiB',
			'-limit', 'time', '90',
			$format . ':' . $path . '[0]',
			'-auto-orient',
			'-resize', $max . 'x' . $max . '>',
			'+profile', '!icc,*',
			'-quality', '92',
			'JPEG:' . $out,
		], 120);
		if ($result['code'] !== 0) {
			$this->logger->info('Town Square: ImageMagick could not convert a photo: ' . substr($result['stderr'], 0, 300));
		}
		return $result['code'] === 0;
	}

	private function withHeifConvert(string $path, string $out): bool {
		$program = $this->tools->binary('heif-convert');
		if ($program === null) {
			return false;
		}
		// It writes name.jpg for a single picture and name-1.jpg, name-2.jpg ... for several.
		$base = substr($out, 0, -4);
		$result = $this->tools->run([$program, '-q', '92', $path, $out], 120);
		if ($result['code'] !== 0) {
			$this->logger->info('Town Square: heif-convert failed: ' . substr($result['stderr'], 0, 300));
			return false;
		}
		if (!is_file($out) || filesize($out) < 100) {
			$first = $base . '-1.jpg';
			if (is_file($first)) {
				rename($first, $out);
			}
		}
		foreach (glob($base . '-*.jpg') ?: [] as $extra) {
			@unlink($extra);
		}
		return is_file($out);
	}
}
