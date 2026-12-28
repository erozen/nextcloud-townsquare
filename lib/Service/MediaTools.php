<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

use OCA\TownSquare\AppInfo\Application;
use OCP\IAppConfig;

/**
 * Finds the programs that Town Square can use to handle phone photos and videos (ImageMagick and
 * libheif for HEIC photos, ffmpeg and ffprobe for videos), runs them safely, and says what this
 * server is able to do.
 *
 * Nothing here is required: a server without them still posts text and ordinary photos, and the
 * interface hides what the server cannot do.
 */
class MediaTools {
	/** Where programs are looked for besides the PATH of the web server, which is often short. */
	private const EXTRA_DIRECTORIES = ['/usr/local/bin', '/usr/bin', '/bin', '/opt/homebrew/bin', '/snap/bin'];

	/** @var array<string, string|null> */
	private array $found = [];

	/** @var array<string, mixed>|null */
	private ?array $capabilities = null;

	public function __construct(
		private IAppConfig $config,
	) {
	}

	/**
	 * Full path of a program, or null when it is not installed. An administrator can point at a
	 * program that is somewhere unusual with: occ config:app:set townsquare ffmpeg_path --value=/path
	 */
	public function binary(string $name): ?string {
		if (array_key_exists($name, $this->found)) {
			return $this->found[$name];
		}

		$configured = $this->config->getValueString(Application::APP_ID, str_replace('-', '_', $name) . '_path', '');
		if ($configured !== '') {
			return $this->found[$name] = (is_file($configured) && is_executable($configured)) ? $configured : null;
		}

		$directories = array_merge(
			array_filter(explode(PATH_SEPARATOR, (string)getenv('PATH'))),
			self::EXTRA_DIRECTORIES,
		);
		foreach ($directories as $directory) {
			$candidate = rtrim($directory, '/') . '/' . $name;
			if (@is_file($candidate) && @is_executable($candidate)) {
				return $this->found[$name] = $candidate;
			}
		}
		return $this->found[$name] = null;
	}

	/** Whether programs can be started from PHP at all (some hosts switch proc_open off). */
	public function canRunPrograms(): bool {
		return function_exists('proc_open');
	}

	/**
	 * Run a program without a shell, wait for it, and stop it if it takes too long.
	 *
	 * @param list<string> $command program followed by its arguments
	 * @param int $maxOutput the most standard output to keep, in bytes (the rest is discarded)
	 * @return array{code: int, stdout: string, stderr: string, timedOut: bool}
	 */
	public function run(array $command, int $timeoutSeconds, int $maxOutput = 4_000_000): array {
		if (!$this->canRunPrograms()) {
			return ['code' => -1, 'stdout' => '', 'stderr' => 'proc_open is disabled', 'timedOut' => false];
		}

		$process = @proc_open(
			$command,
			[0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			sys_get_temp_dir(),
			// A small, fixed environment: nothing from the web server's own is passed on.
			['PATH' => implode(PATH_SEPARATOR, self::EXTRA_DIRECTORIES), 'HOME' => sys_get_temp_dir(), 'LC_ALL' => 'C'],
		);
		if (!is_resource($process)) {
			return ['code' => -1, 'stdout' => '', 'stderr' => 'could not start the program', 'timedOut' => false];
		}

		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);
		$stdout = '';
		$stderr = '';
		$deadline = microtime(true) + $timeoutSeconds;
		$timedOut = false;

		while (true) {
			$status = proc_get_status($process);
			$read = [$pipes[1], $pipes[2]];
			$write = null;
			$except = null;
			if (@stream_select($read, $write, $except, 0, 200_000) > 0) {
				foreach ($read as $pipe) {
					$chunk = fread($pipe, 65536);
					if ($chunk === false || $chunk === '') {
						continue;
					}
					if ($pipe === $pipes[1]) {
						if (strlen($stdout) < $maxOutput) {
							$stdout .= $chunk;
						}
					} elseif (strlen($stderr) < 20000) {
						// Only the first part of the error output is kept: the cause comes first.
						$stderr .= $chunk;
					}
				}
			}
			if (!$status['running']) {
				break;
			}
			if (microtime(true) > $deadline) {
				$timedOut = true;
				proc_terminate($process, 9);
				break;
			}
		}

		// Whatever is still waiting in the pipes once the program has ended.
		foreach ([1, 2] as $i) {
			$rest = stream_get_contents($pipes[$i]);
			if (is_string($rest) && $rest !== '') {
				if ($i === 1 && strlen($stdout) < $maxOutput) {
					$stdout .= $rest;
				} elseif ($i === 2 && strlen($stderr) < 20000) {
					$stderr .= $rest;
				}
			}
			fclose($pipes[$i]);
		}
		$code = proc_close($process);
		// proc_close() cannot say how a program that was already reaped ended: use the status taken earlier.
		if (isset($status) && !$status['running'] && ($status['exitcode'] ?? -1) >= 0) {
			$code = (int)$status['exitcode'];
		}

		return ['code' => $timedOut ? -1 : $code, 'stdout' => $stdout, 'stderr' => $stderr, 'timedOut' => $timedOut];
	}

	/**
	 * What this server can do with media, for the settings page and for the picker in the browser.
	 *
	 * @return array{heic: array{ok: bool, via: string}, video: array{ok: bool, ffmpeg: string, version: string}, gd: bool}
	 */
	public function capabilities(): array {
		if ($this->capabilities !== null) {
			return $this->capabilities;
		}

		$heic = ['ok' => false, 'via' => ''];
		if (class_exists(\Imagick::class)) {
			try {
				if (count((new \Imagick())->queryFormats('HEIC')) > 0) {
					$heic = ['ok' => true, 'via' => 'Imagick'];
				}
			} catch (\Throwable) {
				// treated as not available
			}
		}
		if (!$heic['ok'] && $this->canRunPrograms()) {
			foreach (['magick', 'convert'] as $program) {
				$path = $this->binary($program);
				if ($path !== null && $this->imageMagickReadsHeic($path)) {
					$heic = ['ok' => true, 'via' => $program];
					break;
				}
			}
		}
		if (!$heic['ok'] && $this->canRunPrograms() && $this->binary('heif-convert') !== null) {
			$heic = ['ok' => true, 'via' => 'heif-convert'];
		}

		$video = ['ok' => false, 'ffmpeg' => '', 'version' => ''];
		if ($this->canRunPrograms()) {
			$ffmpeg = $this->binary('ffmpeg');
			$ffprobe = $this->binary('ffprobe');
			if ($ffmpeg !== null && $ffprobe !== null) {
				$result = $this->run([$ffmpeg, '-hide_banner', '-version'], 10, 4000);
				$encoders = $this->run([$ffmpeg, '-hide_banner', '-encoders'], 10, 200_000);
				$hasH264 = $result['code'] === 0 && str_contains($encoders['stdout'], 'libx264');
				$version = preg_match('/version\s+(\S+)/', $result['stdout'], $m) === 1 ? $m[1] : '';
				$video = ['ok' => $hasH264, 'ffmpeg' => $ffmpeg, 'version' => $version];
			}
		}

		return $this->capabilities = [
			'heic' => $heic,
			'video' => $video,
			'gd' => function_exists('imagecreatefromjpeg') && function_exists('imagejpeg'),
		];
	}

	private function imageMagickReadsHeic(string $path): bool {
		$result = $this->run([$path, '-list', 'format'], 10, 200_000);
		return $result['code'] === 0 && preg_match('/^\s*HEIC\*?\s+(?:\S+\s+)?r[w-][+-]\s/mi', $result['stdout']) === 1;
	}
}
