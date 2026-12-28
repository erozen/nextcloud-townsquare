<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

use OCA\TownSquare\Db\CommentMapper;
use OCA\TownSquare\Db\LikeMapper;
use OCA\TownSquare\Db\Post;
use OCA\TownSquare\Db\Media;
use OCA\TownSquare\Db\MediaMapper;
use OCA\TownSquare\Db\PostMapper;
use OCA\TownSquare\Exception\ForbiddenException;
use OCA\TownSquare\Exception\NotFoundException;
use OCA\TownSquare\Exception\ValidationException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IGroupManager;
use OCP\IUserManager;

class PostService {
	public const DEFAULT_PAGE_SIZE = 20;
	public const MAX_PAGE_SIZE = 50;

	/** @var array<string, string> */
	private array $displayNames = [];

	/** @var array<string, bool> */
	private array $existingAccounts = [];

	public function __construct(
		private PostMapper $postMapper,
		private MediaMapper $mediaMapper,
		private LikeMapper $likeMapper,
		private CommentMapper $commentMapper,
		private MediaService $media,
		private FollowService $follows,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private NotificationService $notifications,
		private UnreadService $unread,
	) {
	}

	/**
	 * @param list<mixed> $uploads the raw uploaded files of each form field that may hold photos or videos
	 * @return array<string, mixed>
	 * @throws ValidationException
	 */
	public function create(string $uid, string $body, mixed $uploads): array {
		$body = $this->cleanText($body);
		if (mb_strlen($body) > SettingsService::MAX_POST_LENGTH) {
			throw new ValidationException(sprintf('Posts can be at most %d characters long.', SettingsService::MAX_POST_LENGTH));
		}

		// Check, convert and clean every file before anything is written.
		$files = $this->media->prepareUploads(...$uploads);
		if ($body === '' && $files === []) {
			throw new ValidationException('A post needs some text, a photo or a video.');
		}

		$post = new Post();
		$post->setUserId($uid);
		$post->setBody($body);
		$post->setCreatedAt(time());
		$post = $this->postMapper->insert($post);

		try {
			foreach ($files as $position => $file) {
				$this->media->store($uid, $post->getId(), null, $position, $file);
			}
		} catch (\Throwable $e) {
			// Do not leave a half-finished post behind.
			$this->removePosts($uid, [$post->getId()]);
			throw $e;
		} finally {
			$this->media->discard($files);
		}

		$this->notifications->newPost($uid, $post->getId());

		return $this->hydrate([$post], $uid)[0];
	}

	/**
	 * @return array<string, mixed>
	 * @throws NotFoundException
	 */
	public function get(int $id, string $viewer): array {
		$hydrated = $this->hydrate([$this->find($id)], $viewer);
		if ($hydrated === []) {
			// The author's account is gone and only leftovers remain.
			throw new NotFoundException('Post not found');
		}
		return $hydrated[0];
	}

	/**
	 * @return array{posts: list<array<string, mixed>>, next: int|null}
	 */
	public function feed(string $viewer, ?int $before, int $limit): array {
		$limit = $this->clampLimit($limit);
		$posts = $this->postMapper->findFeed($viewer, $before, $limit + 1);
		return $this->page($posts, $limit, $viewer);
	}

	/**
	 * @return array{posts: list<array<string, mixed>>, next: int|null}
	 */
	public function byUser(string $author, string $viewer, ?int $before, int $limit): array {
		$limit = $this->clampLimit($limit);
		$posts = $this->postMapper->findByUser($author, $before, $limit + 1);
		return $this->page($posts, $limit, $viewer);
	}

	public function countByUser(string $uid): int {
		return $this->postMapper->countByUser($uid);
	}

	/**
	 * @throws NotFoundException
	 * @throws ForbiddenException
	 */
	public function delete(int $id, string $actor): void {
		$post = $this->find($id);
		if ($post->getUserId() !== $actor && !$this->groupManager->isAdmin($actor)) {
			throw new ForbiddenException('You can only delete your own posts.');
		}
		$this->removePosts($post->getUserId(), [$post->getId()]);
	}

	/**
	 * Remove everything a deleted account leaves behind. The files go with the user's home.
	 */
	public function purgeUser(string $uid): void {
		$ids = $this->postMapper->findIdsByUser($uid);
		if ($ids !== []) {
			// Photos that other people put on comments live in their own files, which stay around.
			$this->media->deleteFiles($this->mediaMapper->findEverythingOnPosts($ids), $uid);
			$this->mediaMapper->deleteByPostIds($ids);
			$this->likeMapper->deleteByPostIds($ids);
			$this->commentMapper->deleteByPostIds($ids);
			$this->postMapper->deleteByIds($ids);
			foreach ($ids as $id) {
				$this->notifications->postDeleted($id);
			}
		}
		$this->likeMapper->deleteForUser($uid);
		// The files of this person's own comments go with their home folder; only the records are removed.
		$this->mediaMapper->deleteOnCommentsBy($uid);
		$this->commentMapper->deleteForUser($uid);
		$this->follows->purgeUser($uid);
	}

	/**
	 * @throws NotFoundException
	 */
	public function find(int $id): Post {
		try {
			return $this->postMapper->find($id);
		} catch (DoesNotExistException) {
			throw new NotFoundException('Post not found');
		}
	}

	/** Whether the account still exists, remembered for the rest of the request. */
	public function accountExists(string $uid): bool {
		return $this->existingAccounts[$uid] ??= $this->userManager->userExists($uid);
	}

	public function displayName(string $uid): string {
		if (!isset($this->displayNames[$uid])) {
			$this->displayNames[$uid] = $this->userManager->getDisplayName($uid) ?? $uid;
		}
		return $this->displayNames[$uid];
	}

	/**
	 * @param Post[] $posts
	 * @return list<array<string, mixed>>
	 */
	public function hydrate(array $posts, string $viewer): array {
		// Leftovers of a deleted account (for example when its deletion was interrupted by a
		// failing app) are not shown. `occ townsquare:cleanup-orphans` removes them for good.
		$posts = array_values(array_filter($posts, fn (Post $p) => $this->accountExists($p->getUserId())));
		if ($posts === []) {
			return [];
		}

		$ids = array_map(fn (Post $p) => $p->getId(), $posts);
		$media = $this->mediaMapper->findByPostIds($ids);
		$likes = $this->likeMapper->countsForPosts($ids);
		$liked = $this->likeMapper->likedByUser($ids, $viewer);
		$comments = $this->commentMapper->countsForPosts($ids);
		$isAdmin = $this->groupManager->isAdmin($viewer);

		// For the viewer's own posts: how many comments from other people they have not seen yet.
		$ownIds = array_map(fn (Post $p) => $p->getId(), array_filter($posts, fn (Post $p) => $p->getUserId() === $viewer));
		$newComments = $ownIds === [] ? [] : $this->commentMapper->newCountsForPosts($ownIds, $viewer, $this->unread->seenCommentId($viewer));

		$result = [];
		foreach ($posts as $post) {
			$id = $post->getId();
			$result[] = [
				'id' => $id,
				'author' => [
					'uid' => $post->getUserId(),
					'displayName' => $this->displayName($post->getUserId()),
				],
				'body' => $post->getBody() ?? '',
				'createdAt' => $post->getCreatedAt(),
				'media' => array_map(fn (Media $m) => $this->media->describe($m), $media[$id] ?? []),
				'likeCount' => $likes[$id] ?? 0,
				'commentCount' => $comments[$id] ?? 0,
				'newComments' => $newComments[$id] ?? 0,
				'likedByMe' => isset($liked[$id]),
				'canDelete' => $isAdmin || $post->getUserId() === $viewer,
			];
		}
		return $result;
	}

	/**
	 * @param Post[] $posts one more than $limit when there is another page
	 * @return array{posts: list<array<string, mixed>>, next: int|null}
	 */
	private function page(array $posts, int $limit, string $viewer): array {
		$hasMore = count($posts) > $limit;
		if ($hasMore) {
			$posts = array_slice($posts, 0, $limit);
		}
		$next = $hasMore ? $posts[count($posts) - 1]->getId() : null;
		return ['posts' => $this->hydrate($posts, $viewer), 'next' => $next];
	}

	/**
	 * @param int[] $ids posts that all belong to $ownerUid
	 */
	private function removePosts(string $ownerUid, array $ids): void {
		// The post's own files and those of comments on it, each in its owner's folder.
		$this->media->deleteFiles($this->mediaMapper->findEverythingOnPosts($ids), $ownerUid);
		$this->mediaMapper->deleteByPostIds($ids);
		$this->likeMapper->deleteByPostIds($ids);
		$this->commentMapper->deleteByPostIds($ids);
		$this->postMapper->deleteByIds($ids);
		foreach ($ids as $id) {
			$this->notifications->postDeleted($id);
		}
	}

	private function clampLimit(int $limit): int {
		if ($limit < 1) {
			return self::DEFAULT_PAGE_SIZE;
		}
		return min($limit, self::MAX_PAGE_SIZE);
	}

	private function cleanText(string $text): string {
		// Normalise line endings and trim; keep paragraph breaks.
		$text = str_replace(["\r\n", "\r"], "\n", $text);
		$text = (string)preg_replace('/\n{3,}/', "\n\n", $text);
		return trim($text);
	}
}
