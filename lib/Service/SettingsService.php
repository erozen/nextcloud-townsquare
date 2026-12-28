<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

use OCA\TownSquare\AppInfo\Application;
use OCA\TownSquare\Exception\ValidationException;
use OCP\IAppConfig;
use OCP\IGroupManager;

class SettingsService {
	public const MAX_POST_LENGTH = 5000;
	public const MAX_COMMENT_LENGTH = 2000;

	/** Photos and videos together, in one post or one comment. */
	public const DEFAULT_MAX_IMAGES = 10;
	/** What may be uploaded. Phone photos are big, and are shrunk after upload, so this is generous. */
	public const DEFAULT_MAX_IMAGE_MB = 50;
	public const DEFAULT_MAX_VIDEO_MB = 300;
	public const DEFAULT_MAX_VIDEO_SECONDS = 30;

	public function __construct(
		private IAppConfig $config,
		private IGroupManager $groupManager,
	) {
	}

	/**
	 * @return string[]
	 */
	public function getAutoFollowGroups(): array {
		$groups = array_map('strval', $this->config->getValueArray(Application::APP_ID, 'auto_follow_groups', []));
		// A group an admin deleted later should simply stop counting, not linger in the settings.
		return array_values(array_filter($groups, fn (string $gid) => $this->groupManager->groupExists($gid)));
	}

	public function getMaxImagesPerPost(): int {
		return $this->config->getValueInt(Application::APP_ID, 'max_images_per_post', self::DEFAULT_MAX_IMAGES);
	}

	public function getMaxImageBytes(): int {
		return $this->config->getValueInt(Application::APP_ID, 'max_image_mb', self::DEFAULT_MAX_IMAGE_MB) * 1024 * 1024;
	}

	public function getMaxVideoBytes(): int {
		return $this->config->getValueInt(Application::APP_ID, 'max_video_mb', self::DEFAULT_MAX_VIDEO_MB) * 1024 * 1024;
	}

	public function getMaxVideoSeconds(): int {
		return $this->config->getValueInt(Application::APP_ID, 'max_video_seconds', self::DEFAULT_MAX_VIDEO_SECONDS);
	}

	/**
	 * @return array{autoFollowGroups: string[], maxImagesPerPost: int, maxImageMb: int, maxVideoMb: int, maxVideoSeconds: int}
	 */
	public function getAll(): array {
		return [
			'autoFollowGroups' => $this->getAutoFollowGroups(),
			'maxImagesPerPost' => $this->getMaxImagesPerPost(),
			'maxImageMb' => (int)($this->getMaxImageBytes() / 1024 / 1024),
			'maxVideoMb' => (int)($this->getMaxVideoBytes() / 1024 / 1024),
			'maxVideoSeconds' => $this->getMaxVideoSeconds(),
		];
	}

	/**
	 * @param string[] $autoFollowGroups
	 * @throws ValidationException
	 */
	public function save(array $autoFollowGroups, int $maxImagesPerPost, int $maxImageMb, int $maxVideoMb, int $maxVideoSeconds): void {
		if ($maxImagesPerPost < 1 || $maxImagesPerPost > 20) {
			throw new ValidationException('Photos and videos per post must be between 1 and 20.');
		}
		if ($maxImageMb < 1 || $maxImageMb > 200) {
			throw new ValidationException('Largest photo upload must be between 1 and 200 MB.');
		}
		if ($maxVideoMb < 5 || $maxVideoMb > 2000) {
			throw new ValidationException('Largest video upload must be between 5 and 2000 MB.');
		}
		if ($maxVideoSeconds < 5 || $maxVideoSeconds > 120) {
			throw new ValidationException('Longest video must be between 5 and 120 seconds.');
		}

		$groups = [];
		foreach ($autoFollowGroups as $gid) {
			$gid = (string)$gid;
			if (!$this->groupManager->groupExists($gid)) {
				throw new ValidationException('Unknown group: ' . $gid);
			}
			$groups[$gid] = $gid;
		}

		$this->config->setValueArray(Application::APP_ID, 'auto_follow_groups', array_values($groups));
		$this->config->setValueInt(Application::APP_ID, 'max_images_per_post', $maxImagesPerPost);
		$this->config->setValueInt(Application::APP_ID, 'max_image_mb', $maxImageMb);
		$this->config->setValueInt(Application::APP_ID, 'max_video_mb', $maxVideoMb);
		$this->config->setValueInt(Application::APP_ID, 'max_video_seconds', $maxVideoSeconds);
	}
}
