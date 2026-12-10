<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

use OCA\TownSquare\Db\Comment;
use OCA\TownSquare\Db\CommentMapper;
use OCA\TownSquare\Db\Like;
use OCA\TownSquare\Db\LikeMapper;
use OCA\TownSquare\Exception\ForbiddenException;
use OCA\TownSquare\Exception\NotFoundException;
use OCA\TownSquare\Exception\ValidationException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\IGroupManager;

/**
 * Likes and comments. Anyone who can see a post can like and comment on it.
 */
class InteractionService {
	public function __construct(
		private LikeMapper $likes,
		private CommentMapper $comments,
		private PostService $posts,
		private IGroupManager $groupManager,
		private NotificationService $notifications,
	) {
	}

	/**
	 * @return array{likeCount: int, likedByMe: bool}
	 * @throws NotFoundException
	 */
	public function like(int $postId, string $uid): array {
		$post = $this->posts->find($postId);

		$like = new Like();
		$like->setPostId($postId);
		$like->setUserId($uid);
		$like->setCreatedAt(time());
		try {
			$this->likes->insert($like);
		} catch (DbException $e) {
			// Liking twice is not an error, the unique index just says "already done".
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
		}

		return ['likeCount' => $this->likes->countForPost($postId), 'likedByMe' => true];
	}

	/**
	 * @return array{likeCount: int, likedByMe: bool}
	 * @throws NotFoundException
	 */
	public function unlike(int $postId, string $uid): array {
		$this->posts->find($postId);

		$like = $this->likes->findPair($postId, $uid);
		if ($like !== null) {
			$this->likes->delete($like);
		}

		return ['likeCount' => $this->likes->countForPost($postId), 'likedByMe' => false];
	}

	/**
	 * @return list<array<string, mixed>>
	 * @throws NotFoundException
	 */
	public function comments(int $postId, string $viewer): array {
		$post = $this->posts->find($postId);
		$isAdmin = $this->groupManager->isAdmin($viewer);

		// Comments left behind by a deleted account are hidden, see PostService::hydrate().
		$visible = array_filter(
			$this->comments->findByPost($postId),
			fn (Comment $c) => $this->posts->accountExists($c->getUserId()),
		);

		return array_values(array_map(
			fn (Comment $c) => $this->format($c, $viewer, $post->getUserId(), $isAdmin),
			$visible,
		));
	}

	/**
	 * @return array<string, mixed>
	 * @throws NotFoundException
	 * @throws ValidationException
	 */
	public function addComment(int $postId, string $uid, string $body): array {
		$post = $this->posts->find($postId);

		$body = trim(str_replace(["\r\n", "\r"], "\n", $body));
		if ($body === '') {
			throw new ValidationException('A comment cannot be empty.');
		}
		if (mb_strlen($body) > SettingsService::MAX_COMMENT_LENGTH) {
			throw new ValidationException(sprintf('Comments can be at most %d characters long.', SettingsService::MAX_COMMENT_LENGTH));
		}

		$comment = new Comment();
		$comment->setPostId($postId);
		$comment->setUserId($uid);
		$comment->setBody($body);
		$comment->setCreatedAt(time());
		$comment = $this->comments->insert($comment);

		$this->notifications->newComment($uid, $post->getUserId(), $postId);

		return $this->format($comment, $uid, $post->getUserId(), $this->groupManager->isAdmin($uid));
	}

	/**
	 * Comment authors, the author of the post, and admins may remove a comment.
	 *
	 * @throws NotFoundException
	 * @throws ForbiddenException
	 */
	public function deleteComment(int $id, string $actor): void {
		try {
			$comment = $this->comments->find($id);
		} catch (DoesNotExistException) {
			throw new NotFoundException('Comment not found');
		}

		$postAuthor = null;
		try {
			$postAuthor = $this->posts->find($comment->getPostId())->getUserId();
		} catch (NotFoundException) {
			// orphaned comment, only the owner or an admin can clean it up
		}

		$allowed = $comment->getUserId() === $actor
			|| $postAuthor === $actor
			|| $this->groupManager->isAdmin($actor);
		if (!$allowed) {
			throw new ForbiddenException('You cannot delete this comment.');
		}

		$this->comments->delete($comment);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function format(Comment $comment, string $viewer, string $postAuthor, bool $isAdmin): array {
		return [
			'id' => $comment->getId(),
			'postId' => $comment->getPostId(),
			'author' => [
				'uid' => $comment->getUserId(),
				'displayName' => $this->posts->displayName($comment->getUserId()),
			],
			'body' => $comment->getBody() ?? '',
			'createdAt' => $comment->getCreatedAt(),
			'canDelete' => $isAdmin || $comment->getUserId() === $viewer || $postAuthor === $viewer,
		];
	}
}
