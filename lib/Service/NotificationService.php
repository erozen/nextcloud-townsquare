<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

use OCA\TownSquare\AppInfo\Application;
use OCA\TownSquare\Db\FollowMapper;
use OCP\IUserManager;
use OCP\Notification\IManager;
use Psr\Log\LoggerInterface;

/**
 * Sends Nextcloud notifications (the bell in the top bar) through the Notifications app.
 *
 * - A new post notifies the people who follow its author.
 * - A comment notifies the author of the post.
 *
 * Likes and new followers do not notify. Nobody is notified about their own actions, and
 * each person can switch either kind off (see NotificationPreferences).
 */
class NotificationService {
	public const SUBJECT_POST = 'new_post';
	public const SUBJECT_COMMENT = 'new_comment';
	public const OBJECT_POST = 'post';

	public function __construct(
		private IManager $manager,
		private NotificationPreferences $preferences,
		private FollowMapper $follows,
		private IUserManager $userManager,
		private LoggerInterface $logger,
	) {
	}

	public function newPost(string $author, int $postId): void {
		$this->safely(function () use ($author, $postId) {
			foreach ($this->follows->followerIds($author) as $follower) {
				if ($follower !== $author && $this->preferences->wantsPosts($follower) && $this->canReceive($follower)) {
					$this->send($follower, self::SUBJECT_POST, $author, $postId);
				}
			}
		});
	}

	public function newComment(string $commenter, string $postAuthor, int $postId): void {
		$this->safely(function () use ($commenter, $postAuthor, $postId) {
			if ($commenter !== $postAuthor && $this->preferences->wantsComments($postAuthor) && $this->canReceive($postAuthor)) {
				$this->send($postAuthor, self::SUBJECT_COMMENT, $commenter, $postId);
			}
		});
	}

	/** Remove every notification that points at a post that no longer exists. */
	public function postDeleted(int $postId): void {
		$this->safely(function () use ($postId) {
			$notification = $this->manager->createNotification();
			$notification->setApp(Application::APP_ID)
				->setObject(self::OBJECT_POST, (string)$postId);
			$this->manager->markProcessed($notification);
		});
	}

	private function canReceive(string $uid): bool {
		$user = $this->userManager->get($uid);
		return $user !== null && $user->isEnabled();
	}

	private function send(string $recipient, string $subject, string $actor, int $postId): void {
		$notification = $this->manager->createNotification();
		$notification->setApp(Application::APP_ID)
			->setUser($recipient)
			->setDateTime(new \DateTime())
			->setObject(self::OBJECT_POST, (string)$postId)
			->setSubject($subject, ['actor' => $actor]);
		$this->manager->notify($notification);
	}

	/**
	 * A notification is a courtesy. If the notification system is broken or missing, the
	 * post or comment that caused it must still go through.
	 */
	private function safely(callable $action): void {
		try {
			$action();
		} catch (\Throwable $e) {
			$this->logger->warning('Town Square could not send a notification: ' . $e->getMessage(), ['exception' => $e]);
		}
	}
}
