<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

use OCA\TownSquare\AppInfo\Application;
use OCP\IConfig;

/**
 * Each person decides which notifications they get. Both are on until switched off.
 */
class NotificationPreferences {
	public const POSTS = 'notify_posts';
	public const COMMENTS = 'notify_comments';

	public function __construct(
		private IConfig $config,
	) {
	}

	public function wantsPosts(string $uid): bool {
		return $this->get($uid, self::POSTS);
	}

	public function wantsComments(string $uid): bool {
		return $this->get($uid, self::COMMENTS);
	}

	/**
	 * @return array{notifyPosts: bool, notifyComments: bool}
	 */
	public function all(string $uid): array {
		return [
			'notifyPosts' => $this->wantsPosts($uid),
			'notifyComments' => $this->wantsComments($uid),
		];
	}

	/**
	 * Only the values that are given are changed.
	 *
	 * @return array{notifyPosts: bool, notifyComments: bool}
	 */
	public function save(string $uid, ?bool $posts, ?bool $comments): array {
		if ($posts !== null) {
			$this->config->setUserValue($uid, Application::APP_ID, self::POSTS, $posts ? '1' : '0');
		}
		if ($comments !== null) {
			$this->config->setUserValue($uid, Application::APP_ID, self::COMMENTS, $comments ? '1' : '0');
		}
		return $this->all($uid);
	}

	private function get(string $uid, string $key): bool {
		return $this->config->getUserValue($uid, Application::APP_ID, $key, '1') !== '0';
	}
}
