<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Http;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;
use OCP\Files\File;

/**
 * Sends a file, or the part of it that was asked for with a Range header.
 *
 * Browsers play and seek in a video by asking for pieces of the file, and Safari and iPhones will
 * not play a video from a server that cannot answer such a request. Nextcloud's own file
 * response sends whole files only.
 */
class RangeResponse extends Response implements ICallbackResponse {
	private int $start = 0;
	private int $length;

	/**
	 * @param string|null $range the request's Range header, if any
	 */
	public function __construct(
		private File $file,
		string $mime,
		?string $range,
		array $headers = [],
	) {
		parent::__construct();
		$size = $file->getSize();
		$this->length = $size;

		$this->addHeader('Content-Type', $mime);
		$this->addHeader('Accept-Ranges', 'bytes');
		foreach ($headers as $name => $value) {
			$this->addHeader($name, $value);
		}
		$this->setETag($file->getEtag());
		$modified = new \DateTime('@' . $file->getMTime());
		$this->setLastModified($modified);

		$parsed = $range === null ? null : self::parse($range, $size);
		if ($parsed === false) {
			$this->setStatus(Http::STATUS_REQUEST_RANGE_NOT_SATISFIABLE);
			$this->addHeader('Content-Range', 'bytes */' . $size);
			$this->length = 0;
		} elseif ($parsed !== null) {
			[$this->start, $end] = $parsed;
			$this->length = $end - $this->start + 1;
			$this->setStatus(Http::STATUS_PARTIAL_CONTENT);
			$this->addHeader('Content-Range', sprintf('bytes %d-%d/%d', $this->start, $end, $size));
		}
		$this->addHeader('Content-Length', (string)$this->length);
	}

	/**
	 * @return array{0: int, 1: int}|false|null first and last byte; false if it cannot be satisfied; null to send everything
	 */
	public static function parse(string $header, int $size): array|false|null {
		if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) !== 1) {
			// Not a single byte range (several ranges are rare and allowed to be ignored).
			return null;
		}
		if ($m[1] === '' && $m[2] === '') {
			return null;
		}
		if ($m[1] === '') {
			// The last N bytes.
			$suffix = (int)$m[2];
			if ($suffix === 0 || $size === 0) {
				return false;
			}
			return [max(0, $size - $suffix), $size - 1];
		}
		$start = (int)$m[1];
		$end = $m[2] === '' ? $size - 1 : min((int)$m[2], $size - 1);
		if ($start >= $size || $end < $start) {
			return false;
		}
		return [$start, $end];
	}

	public function callback(IOutput $output): void {
		if ($this->length <= 0) {
			return;
		}
		$stream = $this->file->fopen('r');
		if ($stream === false) {
			return;
		}
		try {
			if ($this->start > 0 && @fseek($stream, $this->start) !== 0) {
				// A stream that cannot seek: read and drop what comes before.
				$skip = $this->start;
				while ($skip > 0 && !feof($stream)) {
					$skip -= strlen((string)fread($stream, min(65536, $skip)));
				}
			}
			$remaining = $this->length;
			while ($remaining > 0 && !feof($stream)) {
				$chunk = fread($stream, min(65536, $remaining));
				if ($chunk === false || $chunk === '') {
					break;
				}
				$output->setOutput($chunk);
				$remaining -= strlen($chunk);
				if (connection_aborted()) {
					break;
				}
			}
		} finally {
			fclose($stream);
		}
	}
}
