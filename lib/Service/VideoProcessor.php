<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

use OCA\TownSquare\Exception\ValidationException;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;

/**
 * Checks a short video, converts it into one that plays in every browser, and takes a still
 * picture to show before it plays.
 *
 * Phones record in whatever suits the phone: HEVC in a .mov on iPhones, large 4K files, rotated
 * with a flag, with the place where it was filmed written into the file. What is stored is an
 * MP4 with H.264 video and AAC sound, no bigger than 1280 pixels on the long side, with all
 * metadata removed. A video that is already like that is only copied, which is quick.
 *
 * The file is untrusted, and video programs have a long history of flaws, so:
 *  - the format is decided from the file's first bytes and handed to ffmpeg explicitly, so
 *    playlist, script and network "formats" that ffmpeg would otherwise recognise by themselves
 *    are never used, and only local files may be opened;
 *  - nothing is read beyond the allowed length, the output has a size limit, and a program that
 *    takes too long is stopped;
 *  - the length is measured on the finished file as well as stated by the original, because a
 *    file can lie about how long it is;
 *  - one video is converted at a time, so a small server is not brought to its knees.
 */
class VideoProcessor {
	/** Videos fit inside a box this many pixels on each side (1280 x 720 landscape, 720 x 1280 portrait). */
	public const BOX = 1280;
	/** The biggest file that is kept. At about 4 megabits a second, 30 seconds is 15 MB. */
	public const MAX_STORED_BYTES = 60 * 1024 * 1024;
	/** A file is copied rather than converted if it is no more than this many bits a second. */
	private const COPY_MAX_BITRATE = 5_000_000;
	private const CONVERT_TIMEOUT = 420;
	private const LENGTH_TOLERANCE = 0.5;

	public function __construct(
		private MediaTools $tools,
		private ITempManager $tempManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * What the file is, going by its first bytes.
	 *
	 * @return 'mov,mp4,m4a,3gp,3g2,mj2'|'matroska,webm'|null the format name to hand to ffmpeg
	 */
	public static function sniff(string $path): ?string {
		$head = @file_get_contents($path, false, null, 0, 64);
		if ($head === false || strlen($head) < 12) {
			return null;
		}
		if (substr($head, 4, 4) === 'ftyp' && HeicConverter::sniff($path) === null) {
			return 'mov,mp4,m4a,3gp,3g2,mj2';
		}
		if (str_starts_with($head, "\x1A\x45\xDF\xA3")) {
			return 'matroska,webm';
		}
		return null;
	}

	public function isAvailable(): bool {
		return $this->tools->capabilities()['video']['ok'];
	}

	/**
	 * @param string $format the result of sniff()
	 * @param int $maxSeconds the longest video that is accepted
	 * @return array{path: string, mime: string, extension: string, width: int, height: int, durationMs: int, posterPath: string, animated: bool}
	 * @throws ValidationException
	 */
	public function process(string $path, string $format, string $name, int $maxSeconds): array {
		if (!$this->isAvailable()) {
			throw new ValidationException('Videos cannot be posted on this server yet: it needs ffmpeg. Ask your administrator to install it.');
		}
		$ffmpeg = (string)$this->tools->binary('ffmpeg');
		$ffprobe = (string)$this->tools->binary('ffprobe');

		$info = $this->probe($ffprobe, $path, $format, $name);
		$tooLong = fn (float $seconds) => new ValidationException(sprintf(
			'“%s” is %s long. Videos can be at most %d seconds.',
			$name,
			$this->formatSeconds($seconds),
			$maxSeconds,
		));
		if ($info['duration'] > $maxSeconds + self::LENGTH_TOLERANCE) {
			throw $tooLong($info['duration']);
		}
		if ($info['width'] > 8192 || $info['height'] > 8192 || $info['width'] * $info['height'] > 40_000_000) {
			throw new ValidationException(sprintf('“%s” has a picture of %d x %d pixels, which is too large. Videos up to 4K can be posted.', $name, $info['width'], $info['height']));
		}

		$lock = $this->acquireLock();
		$out = $this->tempFile('.mp4');
		$poster = $this->tempFile('.jpg');
		try {
			@set_time_limit(self::CONVERT_TIMEOUT + 120);
			$this->convert($ffmpeg, $path, $format, $out, $info, $maxSeconds, $name);

			$result = $this->probe($ffprobe, $out, 'mov,mp4,m4a,3gp,3g2,mj2', $name);
			// The original may have claimed a shorter length than it has. The finished file cannot.
			if ($result['duration'] > $maxSeconds + self::LENGTH_TOLERANCE) {
				throw $tooLong($result['duration']);
			}
			if (filesize($out) > self::MAX_STORED_BYTES) {
				throw new ValidationException(sprintf('“%s” is still too large after conversion. Try a shorter clip.', $name));
			}

			$this->makePoster($ffmpeg, $out, $poster, $result['duration']);
		} catch (\Throwable $e) {
			@unlink($out);
			@unlink($poster);
			throw $e;
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}

		return [
			'path' => $out,
			'mime' => 'video/mp4',
			'extension' => 'mp4',
			'width' => $result['width'],
			'height' => $result['height'],
			'durationMs' => (int)round($result['duration'] * 1000),
			'posterPath' => $poster,
			'animated' => false,
		];
	}

	/**
	 * @return array{duration: float, width: int, height: int, codec: string, pixFmt: string, bitrate: int, fps: float, rotation: int, audio: string, transfer: string}
	 * @throws ValidationException
	 */
	private function probe(string $ffprobe, string $path, string $format, string $name): array {
		$result = $this->tools->run([
			$ffprobe, '-v', 'error', '-hide_banner',
			'-f', $format, '-protocol_whitelist', 'file',
			'-print_format', 'json', '-show_format', '-show_streams',
			'-i', $path,
		], 60, 2_000_000);
		$json = json_decode($result['stdout'], true);
		if ($result['code'] !== 0 || !is_array($json) || !isset($json['streams'])) {
			throw new ValidationException(sprintf('“%s” could not be read as a video. It may be damaged.', $name));
		}

		$video = null;
		$audio = '';
		foreach ($json['streams'] as $stream) {
			$type = $stream['codec_type'] ?? '';
			if ($type === 'video' && $video === null && empty($stream['disposition']['attached_pic'])) {
				$video = $stream;
			} elseif ($type === 'audio' && $audio === '') {
				$audio = (string)($stream['codec_name'] ?? '');
			}
		}
		if ($video === null) {
			throw new ValidationException(sprintf('“%s” has no video in it.', $name));
		}

		$duration = (float)($json['format']['duration'] ?? $video['duration'] ?? 0);
		if ($duration <= 0) {
			throw new ValidationException(sprintf('The length of “%s” could not be read.', $name));
		}

		$width = (int)($video['width'] ?? 0);
		$height = (int)($video['height'] ?? 0);
		if ($width < 1 || $height < 1) {
			throw new ValidationException(sprintf('“%s” could not be read as a video.', $name));
		}

		$rotation = 0;
		foreach ($video['side_data_list'] ?? [] as $side) {
			if (isset($side['rotation'])) {
				$rotation = (int)$side['rotation'];
			}
		}
		if ($rotation === 0 && isset($video['tags']['rotate'])) {
			$rotation = (int)$video['tags']['rotate'];
		}
		$rotation = (($rotation % 360) + 360) % 360;
		if ($rotation === 90 || $rotation === 270) {
			[$width, $height] = [$height, $width];
		}

		$fps = 0.0;
		if (preg_match('#^(\d+)/(\d+)$#', (string)($video['avg_frame_rate'] ?? ''), $m) === 1 && (int)$m[2] > 0) {
			$fps = (int)$m[1] / (int)$m[2];
		}

		return [
			'duration' => $duration,
			'width' => $width,
			'height' => $height,
			'codec' => (string)($video['codec_name'] ?? ''),
			'pixFmt' => (string)($video['pix_fmt'] ?? ''),
			'bitrate' => (int)($json['format']['bit_rate'] ?? 0),
			'fps' => $fps,
			'rotation' => $rotation,
			'audio' => $audio,
			'transfer' => (string)($video['color_transfer'] ?? ''),
		];
	}

	/**
	 * @param array{duration: float, width: int, height: int, codec: string, pixFmt: string, bitrate: int, fps: float, rotation: int, audio: string, transfer: string} $info
	 * @throws ValidationException
	 */
	private function convert(string $ffmpeg, string $in, string $format, string $out, array $info, int $maxSeconds, string $name): void {
		$alreadyFine = $format === 'mov,mp4,m4a,3gp,3g2,mj2'
			&& $info['codec'] === 'h264'
			&& $info['pixFmt'] === 'yuv420p'
			&& max($info['width'], $info['height']) <= self::BOX
			&& $info['rotation'] === 0
			&& $info['fps'] <= 30.5
			&& $info['bitrate'] > 0 && $info['bitrate'] <= self::COPY_MAX_BITRATE
			&& ($info['audio'] === '' || $info['audio'] === 'aac');

		$command = [
			$ffmpeg, '-hide_banner', '-nostdin', '-v', 'error', '-y',
			// Read at most a second more than is allowed, however long the file really is.
			'-f', $format, '-protocol_whitelist', 'file', '-t', (string)($maxSeconds + 1), '-i', $in,
			// First video track and first sound track only; no subtitles, data tracks, chapters or metadata.
			'-map', '0:v:0', '-map', '0:a:0?', '-sn', '-dn', '-map_metadata', '-1', '-map_chapters', '-1',
		];

		if ($alreadyFine) {
			array_push($command, '-c', 'copy');
		} else {
			$filters = [];
			if (in_array($info['transfer'], ['smpte2084', 'arib-std-b67'], true) && $this->hasFilters(['zscale', 'tonemap'], $ffmpeg)) {
				// HDR (an iPhone's default) looks washed out if it is just converted. Map it to normal colour.
				$filters[] = 'zscale=t=linear:npl=100,format=gbrpf32le,zscale=p=bt709,tonemap=tonemap=hable:desat=0,zscale=t=bt709:m=bt709:r=tv';
			}
			$box = self::BOX;
			$filters[] = "scale=w='min({$box},iw)':h='min({$box},ih)':force_original_aspect_ratio=decrease:force_divisible_by=2";
			if ($info['fps'] > 30.5) {
				$filters[] = 'fps=30';
			}
			$filters[] = 'format=yuv420p';
			array_push(
				$command,
				'-vf', implode(',', $filters),
				'-c:v', 'libx264', '-preset', 'veryfast', '-crf', '26', '-profile:v', 'high',
				'-maxrate', '4M', '-bufsize', '8M',
				'-c:a', 'aac', '-b:a', '96k', '-ac', '2',
			);
		}

		array_push($command, '-movflags', '+faststart', '-fs', (string)self::MAX_STORED_BYTES, '-f', 'mp4', $out);

		$nice = $this->tools->binary('nice');
		if ($nice !== null) {
			$command = array_merge([$nice, '-n', '10'], $command);
		}

		$result = $this->tools->run($command, self::CONVERT_TIMEOUT);
		if ($result['timedOut']) {
			throw new ValidationException(sprintf('Converting “%s” took too long and was stopped. Try a shorter or smaller clip.', $name));
		}
		if ($result['code'] !== 0 || !is_file($out) || filesize($out) < 1000) {
			$this->logger->info('Town Square: ffmpeg could not convert a video: ' . substr($result['stderr'], 0, 400));
			throw new ValidationException(sprintf('“%s” could not be converted. The video may be damaged or use a format this server cannot read.', $name));
		}
	}

	/**
	 * @param list<string> $names
	 */
	private function hasFilters(array $names, string $ffmpeg): bool {
		$result = $this->tools->run([$ffmpeg, '-hide_banner', '-filters'], 10, 200_000);
		foreach ($names as $filter) {
			if (preg_match('/^\s*\S+\s+' . preg_quote($filter, '/') . '\s/m', $result['stdout']) !== 1) {
				return false;
			}
		}
		return true;
	}

	/** A still picture from near the start, shown until the video is played. */
	private function makePoster(string $ffmpeg, string $video, string $poster, float $duration): void {
		$box = 720;
		foreach ([min(1.0, $duration / 3), 0.0] as $at) {
			$result = $this->tools->run([
				$ffmpeg, '-hide_banner', '-nostdin', '-v', 'error', '-y',
				'-ss', sprintf('%.2f', $at), '-i', $video,
				'-frames:v', '1',
				'-vf', "scale=w='min({$box},iw)':h='min({$box},ih)':force_original_aspect_ratio=decrease:force_divisible_by=2",
				'-q:v', '4', '-pix_fmt', 'yuvj420p', '-f', 'image2', '-c:v', 'mjpeg', $poster,
			], 60);
			if ($result['code'] === 0 && is_file($poster) && filesize($poster) > 200) {
				return;
			}
		}
		throw new ValidationException('A preview picture could not be made for the video.');
	}

	/**
	 * Wait for the turn to convert a video. Converting is heavy, and several at once could stall a small server.
	 *
	 * @return resource
	 * @throws ValidationException
	 */
	private function acquireLock() {
		$lock = fopen(sys_get_temp_dir() . '/townsquare-video.lock', 'c');
		if ($lock === false) {
			throw new ValidationException('The server could not start converting the video.');
		}
		$deadline = time() + 120;
		while (!flock($lock, LOCK_EX | LOCK_NB)) {
			if (time() > $deadline) {
				fclose($lock);
				throw new ValidationException('The server is busy converting another video. Please try again in a minute.');
			}
			sleep(1);
		}
		return $lock;
	}

	private function formatSeconds(float $seconds): string {
		return $seconds < 90 ? sprintf('%d seconds', (int)round($seconds)) : sprintf('%d min %02d s', (int)($seconds / 60), (int)$seconds % 60);
	}

	private function tempFile(string $suffix): string {
		$path = $this->tempManager->getTemporaryFile($suffix);
		if ($path === false) {
			throw new ValidationException('The server could not create a temporary file.');
		}
		return $path;
	}
}
