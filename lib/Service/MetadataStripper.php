<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

use OCA\TownSquare\Exception\ValidationException;

/**
 * Reads the structure of PNG, WebP, GIF and JPEG files to do two jobs: remove metadata (GPS
 * position, camera and software details, free text, thumbnails) and make sure the picture
 * is not bigger than it claims to be.
 *
 * Metadata: PNG, WebP and GIF are rewritten at the container level. The picture data is
 * copied across byte for byte and only an allow-list of known-needed blocks is kept, so
 * the picture is not changed in any way (animation, transparency and colour depth all
 * survive). Nothing is decoded. (JPEG is re-encoded by ImageProcessor.)
 *
 * Size: every format stores its dimensions in more than one place, and different programs
 * trust different places. A GIF has a "logical screen" size and a size for each frame, a
 * WebP has a canvas size and the size inside its bitstream, an animated PNG has a size per
 * frame. A browser shows a GIF whose screen says 1 x 1 at the size of its frame, so a
 * 130 KB file can make every viewer's browser allocate close to a gigabyte. So every one of
 * these fields is checked against the limit, files whose fields contradict each other are
 * refused, and the size that is returned (and stored) is the one a viewer will actually get.
 *
 * Anything that is not understood is dropped rather than copied, and a file whose structure
 * is broken is refused instead of being stored.
 */
class MetadataStripper {
	/**
	 * Largest picture, in pixels, that will be accepted (50 megapixels, which covers every
	 * current phone camera). The file size limit does not protect against this: a flat-colour
	 * picture of 20000 x 20000 pixels is only a few kilobytes yet needs about 1.6 GB of memory
	 * to open. The size is read from the file header and checked before anything is decoded.
	 */
	public const MAX_PIXELS = 50_000_000;
	public const MAX_SIDE = 20_000;

	/**
	 * Most pixels an animation may add up to over all its frames (frames x width x height). A
	 * viewer's browser decodes the frames one after another, so a long animation of a large
	 * picture can use as much memory and processing as a huge still even though the file is small.
	 * 400 million is, for example, 400 frames of 1000 x 1000 or 1500 frames of 500 x 500.
	 */
	public const MAX_ANIMATION_PIXELS = 400_000_000;

	private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

	/** Chunks that are needed to show the picture. Text, EXIF, time and unknown chunks are dropped. */
	private const PNG_KEEP = [
		'IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS',
		'gAMA', 'cHRM', 'sRGB', 'iCCP', 'sBIT', 'bKGD', 'pHYs',
		'acTL', 'fcTL', 'fdAT', // animated PNG
	];

	/** WebP chunks that are needed to show the picture. EXIF and XMP are dropped. */
	private const WEBP_KEEP = ['VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF', 'ICCP'];

	/** Application extensions that GIF players need (looping). All others, such as XMP, are dropped. */
	private const GIF_KEEP_APPLICATIONS = ['NETSCAPE2.0', 'ANIMEXTS1.0'];

	/**
	 * @return array{data: string, width: int, height: int, frames: int, animated: bool} the cleaned file, the size it will be shown at and whether it is an animation
	 * @throws ValidationException
	 */
	public function strip(string $mime, string $data): array {
		return match ($mime) {
			'image/png' => $this->stripPng($data),
			'image/webp' => $this->stripWebp($data),
			'image/gif' => $this->stripGif($data),
			default => throw new \InvalidArgumentException('No stripper for ' . $mime),
		};
	}

	/**
	 * @return array{data: string, width: int, height: int, frames: int, animated: bool}
	 * @throws ValidationException
	 */
	public function stripPng(string $data): array {
		$length = strlen($data);
		if (!str_starts_with($data, self::PNG_SIGNATURE)) {
			throw $this->broken();
		}

		$out = self::PNG_SIGNATURE;
		$position = 8;
		$first = true;
		$finished = false;
		$width = 0;
		$height = 0;
		$frames = 0;

		// Each chunk is: 4 bytes length, 4 bytes type, data, 4 bytes checksum.
		while ($position + 12 <= $length) {
			$size = $this->uint32be($data, $position);
			if ($size > $length - $position - 12) {
				throw $this->broken();
			}
			$type = substr($data, $position + 4, 4);
			if ($first && $type !== 'IHDR') {
				throw $this->broken();
			}
			$first = false;

			if ($type === 'IHDR') {
				if ($size < 13) {
					throw $this->broken();
				}
				$width = $this->uint32be($data, $position + 8);
				$height = $this->uint32be($data, $position + 12);
				if ($width < 1 || $height < 1) {
					throw $this->broken();
				}
				$this->assertSize($width, $height);
			}

			if ($type === 'fcTL') {
				// Frame control of an animated PNG: size and offset of this frame. A decoder may
				// size its buffer from this, so it gets the same scrutiny as the main header, and
				// a frame must fit inside the picture.
				if ($size < 26) {
					throw $this->broken();
				}
				$frameWidth = $this->uint32be($data, $position + 12);
				$frameHeight = $this->uint32be($data, $position + 16);
				$frameX = $this->uint32be($data, $position + 20);
				$frameY = $this->uint32be($data, $position + 24);
				$frames++;
				$this->assertSize($frameWidth, $frameHeight);
				if ($frameWidth < 1 || $frameHeight < 1 || $frameX + $frameWidth > $width || $frameY + $frameHeight > $height) {
					throw $this->broken();
				}
			}

			if (in_array($type, self::PNG_KEEP, true)) {
				$out .= substr($data, $position, 12 + $size);
			}
			$position += 12 + $size;

			if ($type === 'IEND') {
				// Anything after the end marker is not part of the picture and is discarded.
				$finished = true;
				break;
			}
		}

		if (!$finished) {
			throw $this->broken();
		}
		$this->assertAnimationBudget($frames, $width, $height);
		return ['data' => $out, 'width' => $width, 'height' => $height, 'frames' => max(1, $frames), 'animated' => $frames > 1];
	}

	/**
	 * @return array{data: string, width: int, height: int, frames: int, animated: bool}
	 * @throws ValidationException
	 */
	public function stripWebp(string $data): array {
		$length = strlen($data);
		if ($length < 20 || !str_starts_with($data, 'RIFF') || substr($data, 8, 4) !== 'WEBP') {
			throw $this->broken();
		}

		$declared = unpack('V', substr($data, 4, 4))[1] + 8;
		$end = min($length, $declared);
		$position = 12;
		$body = '';
		$sawImage = false;
		$canvas = null;    // [w, h] from the VP8X header, if there is one
		$bitstream = null; // [w, h] from the picture data itself
		$animated = false;
		$frames = 0;

		while ($position + 8 <= $end) {
			$type = substr($data, $position, 4);
			$size = unpack('V', substr($data, $position + 4, 4))[1];
			if ($position + 8 + $size > $end) {
				throw $this->broken();
			}

			if (in_array($type, self::WEBP_KEEP, true)) {
				$payload = substr($data, $position + 8, $size);

				if ($type === 'VP8X') {
					if ($size < 10) {
						throw $this->broken();
					}
					$canvas = [$this->uint24le($payload, 4) + 1, $this->uint24le($payload, 7) + 1];
					$this->assertSize($canvas[0], $canvas[1]);
					// Clear the "has EXIF" and "has XMP" flags to match the removed chunks.
					$payload[0] = chr(ord($payload[0]) & ~(0x08 | 0x04));
				} elseif ($type === 'VP8 ' || $type === 'VP8L') {
					$bitstream = $this->webpBitstreamSize($type, $payload) ?? throw $this->broken();
					$this->assertSize($bitstream[0], $bitstream[1]);
					$sawImage = true;
				} elseif ($type === 'ANMF') {
					// One frame of an animation: position and size, then the frame's own picture data.
					if ($canvas === null || $size < 16) {
						throw $this->broken();
					}
					$animated = true;
					$frames++;
					$frameX = 2 * $this->uint24le($payload, 0);
					$frameY = 2 * $this->uint24le($payload, 3);
					$frameWidth = $this->uint24le($payload, 6) + 1;
					$frameHeight = $this->uint24le($payload, 9) + 1;
					$this->assertSize($frameWidth, $frameHeight);
					if ($frameX + $frameWidth > $canvas[0] || $frameY + $frameHeight > $canvas[1]) {
						throw $this->broken();
					}
					$inner = $this->webpFramePictureSize($payload);
					if ($inner === null || $inner !== [$frameWidth, $frameHeight]) {
						throw $this->broken();
					}
					$sawImage = true;
				}

				$body .= $type . pack('V', $size) . $payload . ($size & 1 ? "\0" : '');
			}

			// Chunks are padded to an even length.
			$position += 8 + $size + ($size & 1);
		}

		if (!$sawImage) {
			throw $this->broken();
		}
		// In a still picture the canvas and the picture data must agree. Programs differ in
		// which of the two they believe, so a file where they differ is refused.
		if (!$animated && $canvas !== null && $bitstream !== null && $canvas !== $bitstream) {
			throw $this->broken();
		}

		[$width, $height] = $canvas ?? $bitstream;
		$this->assertAnimationBudget($frames, $width, $height);
		return [
			'data' => 'RIFF' . pack('V', 4 + strlen($body)) . 'WEBP' . $body,
			'width' => $width,
			'height' => $height,
			'frames' => max(1, $frames),
			'animated' => $animated && $frames > 1,
		];
	}

	/**
	 * @return array{data: string, width: int, height: int, frames: int, animated: bool}
	 * @throws ValidationException
	 */
	public function stripGif(string $data): array {
		$length = strlen($data);
		if ($length < 14 || !in_array(substr($data, 0, 6), ['GIF87a', 'GIF89a'], true)) {
			throw $this->broken();
		}

		// Header, logical screen descriptor and the global colour table.
		$screenWidth = unpack('v', substr($data, 6, 2))[1];
		$screenHeight = unpack('v', substr($data, 8, 2))[1];
		$this->assertSize($screenWidth, $screenHeight);
		$width = $screenWidth;
		$height = $screenHeight;

		$packed = ord($data[10]);
		$position = 13 + (($packed & 0x80) ? 3 * (1 << (($packed & 0x07) + 1)) : 0);
		if ($position > $length) {
			throw $this->broken();
		}
		$out = substr($data, 0, $position);
		$sawImage = false;
		$frames = 0;

		while ($position < $length) {
			$introducer = ord($data[$position]);

			if ($introducer === 0x3B) { // trailer: end of file
				if (!$sawImage) {
					throw $this->broken();
				}
				return $this->gifResult($out, $width, $height, $frames);
			}

			if ($introducer === 0x21) { // extension block
				if ($position + 2 > $length) {
					throw $this->broken();
				}
				$label = ord($data[$position + 1]);
				$next = $this->skipSubBlocks($data, $position + 2);
				$keep = $label === 0xF9; // graphic control (frame delay, transparency)
				if ($label === 0xFF && ord($data[$position + 2]) === 11) {
					$application = substr($data, $position + 3, 11);
					$keep = in_array($application, self::GIF_KEEP_APPLICATIONS, true);
				}
				if ($keep) {
					$out .= substr($data, $position, $next - $position);
				}
				$position = $next;
				continue;
			}

			if ($introducer === 0x2C) { // image
				if ($position + 10 > $length) {
					throw $this->broken();
				}
				// Each frame states its own position and size. Browsers size the picture to fit
				// the frame even when it is bigger than the logical screen, so the frame is what
				// counts, not the screen size that getimagesize() reports.
				[, $left, $top, $frameWidth, $frameHeight] = unpack('v4', substr($data, $position + 1, 8)) + [1 => 0, 2 => 0, 3 => 0, 4 => 0];
				$this->assertSize($frameWidth, $frameHeight);
				if ($frameWidth < 1 || $frameHeight < 1) {
					throw $this->broken();
				}
				$width = max($width, $left + $frameWidth);
				$height = max($height, $top + $frameHeight);
				$this->assertSize($width, $height);

				$local = ord($data[$position + 9]);
				$table = ($local & 0x80) ? 3 * (1 << (($local & 0x07) + 1)) : 0;
				$dataStart = $position + 10 + $table + 1; // +1 for the LZW minimum code size byte
				if ($dataStart > $length) {
					throw $this->broken();
				}
				$next = $this->skipSubBlocks($data, $dataStart);
				$out .= substr($data, $position, $next - $position);
				$position = $next;
				$sawImage = true;
				$frames++;
				continue;
			}

			throw $this->broken();
		}

		// A file that just stops without a trailer: still usable, close it properly.
		if (!$sawImage) {
			throw $this->broken();
		}
		return $this->gifResult($out, $width, $height, $frames);
	}

	/**
	 * @return array{data: string, width: int, height: int, frames: int, animated: bool}
	 * @throws ValidationException
	 */
	private function gifResult(string $out, int $width, int $height, int $frames): array {
		$this->assertAnimationBudget($frames, $width, $height);
		return ['data' => $out . "\x3B", 'width' => $width, 'height' => $height, 'frames' => $frames, 'animated' => $frames > 1];
	}

	/**
	 * Size of a JPEG as the decoder will see it, read from the file's own frame header.
	 *
	 * This follows the rules of libjpeg, the decoder behind PHP's GD: the first frame header
	 * (SOF) wins, and a second one is an error. Using the same field and the same rule means
	 * the size checked here is the size that will be allocated. A file with two frame headers
	 * is refused outright so the two readers cannot be made to disagree.
	 *
	 * @return array{0: int, 1: int} width and height
	 * @throws ValidationException
	 */
	public function jpegSize(string $path): array {
		$handle = @fopen($path, 'rb');
		if ($handle === false) {
			throw new ValidationException('An image could not be read.');
		}

		try {
			$fileSize = (int)(fstat($handle)['size'] ?? 0);
			if (fread($handle, 2) !== "\xFF\xD8") {
				throw $this->broken();
			}

			$size = null;
			while (!feof($handle)) {
				// Find the next marker: skip stray bytes, then any run of 0xFF fill bytes.
				$byte = fread($handle, 1);
				if ($byte === false || $byte === '') {
					break;
				}
				if ($byte !== "\xFF") {
					continue;
				}
				do {
					$marker = fread($handle, 1);
				} while ($marker === "\xFF");
				if ($marker === false || $marker === '') {
					break;
				}
				$marker = ord($marker);

				if ($marker === 0x00) {
					continue; // an escaped data byte, not a marker
				}
				if ($marker === 0xD8) {
					throw $this->broken(); // a second start-of-image
				}
				if ($marker === 0xD9) {
					break; // end of image
				}
				if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
					continue; // markers that have no length
				}

				$lengthBytes = fread($handle, 2);
				if ($lengthBytes === false || strlen($lengthBytes) !== 2) {
					throw $this->broken();
				}
				$segment = unpack('n', $lengthBytes)[1] - 2;
				if ($segment < 0 || ftell($handle) + $segment > $fileSize) {
					throw $this->broken();
				}

				if ($marker === 0xDA) {
					break; // start of the picture data: the headers are done
				}

				$isFrameHeader = $marker >= 0xC0 && $marker <= 0xCF && !in_array($marker, [0xC4, 0xC8, 0xCC], true);
				if ($isFrameHeader) {
					if ($size !== null || $segment < 6) {
						throw $this->broken(); // two frame headers, or one that is cut short
					}
					$fields = unpack('Cprecision/nheight/nwidth', (string)fread($handle, 5));
					$size = [$fields['width'], $fields['height']];
					fseek($handle, $segment - 5, SEEK_CUR);
				} else {
					fseek($handle, $segment, SEEK_CUR);
				}
			}
		} finally {
			fclose($handle);
		}

		if ($size === null || $size[0] < 1 || $size[1] < 1) {
			throw $this->broken();
		}
		$this->assertSize($size[0], $size[1]);
		return $size;
	}

	/**
	 * Refuse a picture that is too large to open safely. The file size limit does not protect
	 * against this: a flat-colour picture of 20000 x 20000 pixels is only a few kilobytes yet
	 * needs about 1.6 GB of memory to open.
	 *
	 * @throws ValidationException
	 */
	public function assertSize(int $width, int $height): void {
		if ($width > self::MAX_SIDE || $height > self::MAX_SIDE || $width * $height > self::MAX_PIXELS) {
			throw new ValidationException(sprintf(
				'Images can be at most %d megapixels. This one is %d x %d pixels.',
				self::MAX_PIXELS / 1_000_000,
				$width,
				$height,
			));
		}
	}

	/**
	 * @throws ValidationException
	 */
	public function assertAnimationBudget(int $frames, int $width, int $height): void {
		if ($frames > 1 && $frames * $width * $height > self::MAX_ANIMATION_PIXELS) {
			throw new ValidationException(sprintf(
				'This animation is too long or too large to post safely (%d frames of %d x %d pixels). Try a shorter or smaller one, or post it as a video.',
				$frames,
				$width,
				$height,
			));
		}
	}

	/**
	 * The size recorded inside a WebP picture chunk, or null if the chunk is malformed.
	 *
	 * @return array{0: int, 1: int}|null
	 */
	private function webpBitstreamSize(string $type, string $payload): ?array {
		if ($type === 'VP8L') {
			// Lossless: signature byte 0x2F, then two 14-bit fields packed into 28 bits.
			if (strlen($payload) < 5 || $payload[0] !== "\x2F") {
				return null;
			}
			$bits = unpack('V', substr($payload, 1, 4))[1];
			return [($bits & 0x3FFF) + 1, (($bits >> 14) & 0x3FFF) + 1];
		}

		// Lossy: 3 byte frame tag, 3 byte start code, then width and height as 14-bit numbers.
		if (strlen($payload) < 10 || substr($payload, 3, 3) !== "\x9D\x01\x2A") {
			return null;
		}
		return [unpack('v', substr($payload, 6, 2))[1] & 0x3FFF, unpack('v', substr($payload, 8, 2))[1] & 0x3FFF];
	}

	/**
	 * The size of the picture inside an animation frame (an ANMF chunk), after its 16 byte header.
	 *
	 * @return array{0: int, 1: int}|null
	 */
	private function webpFramePictureSize(string $payload): ?array {
		$position = 16;
		$length = strlen($payload);
		while ($position + 8 <= $length) {
			$type = substr($payload, $position, 4);
			$size = unpack('V', substr($payload, $position + 4, 4))[1];
			if ($position + 8 + $size > $length) {
				return null;
			}
			if ($type === 'VP8 ' || $type === 'VP8L') {
				return $this->webpBitstreamSize($type, substr($payload, $position + 8, $size));
			}
			$position += 8 + $size + ($size & 1);
		}
		return null;
	}

	/**
	 * GIF data is stored as length-prefixed sub-blocks that end with a zero-length block.
	 *
	 * @return int offset just after the terminating zero-length block
	 * @throws ValidationException
	 */
	private function skipSubBlocks(string $data, int $position): int {
		$length = strlen($data);
		while (true) {
			if ($position >= $length) {
				throw $this->broken();
			}
			$size = ord($data[$position]);
			$position += 1 + $size;
			if ($size === 0) {
				return $position;
			}
			if ($position > $length) {
				throw $this->broken();
			}
		}
	}

	private function uint32be(string $data, int $position): int {
		return unpack('N', substr($data, $position, 4))[1];
	}

	private function uint24le(string $data, int $position): int {
		return unpack('V', substr($data, $position, 3) . "\0")[1];
	}

	private function broken(): ValidationException {
		return new ValidationException('One of the images is damaged and could not be processed.');
	}
}
