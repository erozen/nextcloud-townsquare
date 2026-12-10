<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Controller;

use OCA\TownSquare\Exception\NotFoundException;
use OCA\TownSquare\Service\FollowService;
use OCA\TownSquare\Service\NotificationPreferences;
use OCA\TownSquare\Service\PostService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class UserController extends ApiController {
	/** The signed-in user. Never empty inside an action: Nextcloud answers 401 before one runs. */
	private string $userId;

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private IUserManager $userManager,
		private FollowService $follows,
		private PostService $posts,
		private NotificationPreferences $preferences,
		// Null when nobody is logged in, see PostController.
		?string $userId,
	) {
		parent::__construct($request, $logger);
		$this->userId = $userId ?? '';
	}

	/**
	 * Everyone on this instance, for the "find people" page.
	 */
	#[NoAdminRequired]
	public function people(): DataResponse {
		return $this->respond(function () {
			$following = array_flip($this->follows->followingIds($this->userId));
			$followers = array_flip($this->follows->followerIds($this->userId));

			$people = [];
			foreach ($this->userManager->searchDisplayName('', 500) as $user) {
				if (!$user->isEnabled() || $user->getUID() === $this->userId) {
					continue;
				}
				$uid = $user->getUID();
				$people[] = [
					'uid' => $uid,
					'displayName' => $user->getDisplayName(),
					'following' => isset($following[$uid]),
					'followsYou' => isset($followers[$uid]),
				];
			}
			usort($people, fn (array $a, array $b) => strcasecmp($a['displayName'], $b['displayName']));
			return $people;
		});
	}

	#[NoAdminRequired]
	public function show(string $uid): DataResponse {
		return $this->respond(function () use ($uid) {
			$user = $this->requireUser($uid);
			return [
				'uid' => $user->getUID(),
				'displayName' => $user->getDisplayName(),
				'postCount' => $this->posts->countByUser($uid),
				'followerCount' => count($this->follows->followerIds($uid)),
				'followingCount' => count($this->follows->followingIds($uid)),
				'isMe' => $uid === $this->userId,
				'following' => in_array($uid, $this->follows->followingIds($this->userId), true),
				'followsYou' => in_array($this->userId, $this->follows->followingIds($uid), true),
			];
		});
	}

	#[NoAdminRequired]
	public function posts(string $uid, ?int $before = null, int $limit = PostService::DEFAULT_PAGE_SIZE): DataResponse {
		return $this->respond(function () use ($uid, $before, $limit) {
			$this->requireUser($uid);
			return $this->posts->byUser($uid, $this->userId, $before, $limit);
		});
	}

	#[NoAdminRequired]
	public function followers(string $uid): DataResponse {
		return $this->respond(function () use ($uid) {
			$this->requireUser($uid);
			return $this->describe($this->follows->followerIds($uid));
		});
	}

	#[NoAdminRequired]
	public function following(string $uid): DataResponse {
		return $this->respond(function () use ($uid) {
			$this->requireUser($uid);
			return $this->describe($this->follows->followingIds($uid));
		});
	}

	#[NoAdminRequired]
	public function follow(string $uid): DataResponse {
		return $this->respond(function () use ($uid) {
			$this->follows->follow($this->userId, $uid);
			return ['following' => true];
		});
	}

	#[NoAdminRequired]
	public function unfollow(string $uid): DataResponse {
		return $this->respond(function () use ($uid) {
			$this->follows->unfollow($this->userId, $uid);
			return ['following' => false];
		});
	}

	/**
	 * Which notifications the signed-in person wants.
	 */
	#[NoAdminRequired]
	public function preferences(): DataResponse {
		return $this->respond(fn () => $this->preferences->all($this->userId));
	}

	/**
	 * Send only the settings to change, for example {"notifyPosts": false}.
	 */
	#[NoAdminRequired]
	public function setPreferences(?bool $notifyPosts = null, ?bool $notifyComments = null): DataResponse {
		return $this->respond(fn () => $this->preferences->save($this->userId, $notifyPosts, $notifyComments));
	}

	/**
	 * @throws NotFoundException
	 */
	private function requireUser(string $uid): IUser {
		$user = $this->userManager->get($uid);
		if ($user === null || !$user->isEnabled()) {
			throw new NotFoundException('User not found');
		}
		return $user;
	}

	/**
	 * @param string[] $uids
	 * @return list<array{uid: string, displayName: string}>
	 */
	private function describe(array $uids): array {
		$out = [];
		foreach ($uids as $uid) {
			$user = $this->userManager->get($uid);
			if ($user !== null && $user->isEnabled()) {
				$out[] = ['uid' => $uid, 'displayName' => $user->getDisplayName()];
			}
		}
		usort($out, fn (array $a, array $b) => strcasecmp($a['displayName'], $b['displayName']));
		return $out;
	}
}
