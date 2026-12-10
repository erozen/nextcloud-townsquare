<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

use OCA\TownSquare\AppInfo\Application;
use OCA\TownSquare\Db\CommentMapper;
use OCA\TownSquare\Db\PostMapper;
use OCP\IConfig;

/**
 * Remembers how far each person has read, so the app can show what is new.
 *
 * Posts and comments have ever-increasing ids, so "read up to here" is a single number for
 * each. Someone's first visit counts everything that exists as already read, so a person
 * is not greeted by a pile of old posts as "new".
 */
class UnreadService {
	private const POSTS = 'seen_post_id';
	private const COMMENTS = 'seen_comment_id';

	public function __construct(
		private IConfig $config,
		private PostMapper $posts,
		private CommentMapper $comments,
	) {
	}

	/**
	 * @return array{posts: int, comments: int, seenPostId: int, seenCommentId: int}
	 */
	public function counts(string $uid): array {
		$seenPost = $this->seenPostId($uid);
		$seenComment = $this->seenCommentId($uid);
		return [
			'posts' => $this->posts->countFeedSince($uid, $seenPost),
			'comments' => $this->comments->countOnPostsOf($uid, $seenComment),
			'seenPostId' => $seenPost,
			'seenCommentId' => $seenComment,
		];
	}

	public function seenPostId(string $uid): int {
		return $this->seen($uid, self::POSTS, fn () => $this->posts->maxId());
	}

	public function seenCommentId(string $uid): int {
		return $this->seen($uid, self::COMMENTS, fn () => $this->comments->maxId());
	}

	/** Mark posts up to this id as read. It only ever moves forward. */
	public function markPostsRead(string $uid, int $upTo): void {
		$this->advance($uid, self::POSTS, min($upTo, $this->posts->maxId()), $this->seenPostId($uid));
	}

	/** Mark comments up to this id as read. It only ever moves forward. */
	public function markCommentsRead(string $uid, int $upTo): void {
		$this->advance($uid, self::COMMENTS, min($upTo, $this->comments->maxId()), $this->seenCommentId($uid));
	}

	public function latestPostId(): int {
		return $this->posts->maxId();
	}

	public function latestCommentId(): int {
		return $this->comments->maxId();
	}

	private function advance(string $uid, string $key, int $upTo, int $current): void {
		if ($upTo > $current) {
			$this->config->setUserValue($uid, Application::APP_ID, $key, (string)$upTo);
		}
	}

	/** @param callable(): int $initial */
	private function seen(string $uid, string $key, callable $initial): int {
		$value = $this->config->getUserValue($uid, Application::APP_ID, $key, '');
		if ($value === '') {
			$value = (string)$initial();
			$this->config->setUserValue($uid, Application::APP_ID, $key, $value);
		}
		return (int)$value;
	}
}
