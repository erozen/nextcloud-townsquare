<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

/**
 * Carries a JPEG's colour profile across a re-encode.
 *
 * Phones record photos in wide-gamut colour (Display P3 on iPhones) and say so with an ICC
 * profile. PHP's image library drops the profile when it saves a JPEG, which leaves such photos
 * looking flat. Town Square cleans every photo of its metadata by re-encoding it, so it puts
 * the colour profile back afterwards. The profile is colour tables only; it holds no location
 * or device information worth keeping, and it is size and format checked before it is reused.
 */
class JpegIcc {
	private const MAX_PROFILE_BYTES = 262_144;
	private const SIGNATURE = "ICC_PROFILE\0";

	/**
	 * The colour profile of a JPEG file, or null if it has none or it looks wrong.
	 */
	public static function extract(string $path): ?string {
		$head = @file_get_contents($path, false, null, 0, 1_048_576);
		if ($head === false || strlen($head) < 4 || !str_starts_with($head, "\xFF\xD8")) {
			return null;
		}

		$chunks = [];
		$total = null;
		$position = 2;
		$length = strlen($head);
		while ($position + 4 <= $length) {
			if ($head[$position] !== "\xFF") {
				break;
			}
			$marker = ord($head[$position + 1]);
			if ($marker === 0xFF) { // fill byte
				$position++;
				continue;
			}
			if ($marker === 0xDA || $marker === 0xD9) { // picture data starts: no more headers
				break;
			}
			if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD8)) { // markers without a length
				$position += 2;
				continue;
			}
			$size = (ord($head[$position + 2]) << 8) | ord($head[$position + 3]);
			if ($size < 2 || $position + 2 + $size > $length) {
				break;
			}
			if ($marker === 0xE2 && $size >= 2 + 14 && substr($head, $position + 4, 12) === self::SIGNATURE) {
				$sequence = ord($head[$position + 16]);
				$count = ord($head[$position + 17]);
				if ($sequence < 1 || $count < 1 || $sequence > $count || ($total !== null && $total !== $count)) {
					return null;
				}
				$total = $count;
				$chunks[$sequence] = substr($head, $position + 18, $size - 16);
			}
			$position += 2 + $size;
		}

		if ($total === null || count($chunks) !== $total) {
			return null;
		}
		ksort($chunks);
		$profile = implode('', $chunks);
		// A real profile states its own length at the start and has "acsp" at byte 36.
		if (strlen($profile) < 128 || strlen($profile) > self::MAX_PROFILE_BYTES
			|| unpack('N', substr($profile, 0, 4))[1] !== strlen($profile)
			|| substr($profile, 36, 4) !== 'acsp') {
			return null;
		}
		return $profile;
	}

	/**
	 * Put a colour profile into a JPEG that has none.
	 */
	public static function inject(string $jpeg, string $profile): string {
		if (!str_starts_with($jpeg, "\xFF\xD8")) {
			return $jpeg;
		}
		$position = 2;
		// After the JFIF header, if there is one: that is where the specification puts it.
		if (isset($jpeg[5]) && substr($jpeg, 2, 2) === "\xFF\xE0") {
			$position = 4 + ((ord($jpeg[4]) << 8) | ord($jpeg[5]));
		}

		$pieces = str_split($profile, 65519);
		$segments = '';
		foreach ($pieces as $i => $piece) {
			$segments .= "\xFF\xE2" . pack('n', 2 + 12 + 2 + strlen($piece)) . self::SIGNATURE . chr($i + 1) . chr(count($pieces)) . $piece;
		}
		return substr($jpeg, 0, $position) . $segments . substr($jpeg, $position);
	}
}
