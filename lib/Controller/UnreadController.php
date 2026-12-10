<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Controller;

use OCA\TownSquare\Service\UnreadService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class UnreadController extends ApiController {
	private string $userId;

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private UnreadService $unread,
		?string $userId,
	) {
		parent::__construct($request, $logger);
		$this->userId = $userId ?? '';
	}

	/**
	 * What is new for the signed-in person, and how far they have read.
	 */
	#[NoAdminRequired]
	public function counts(): DataResponse {
		return $this->respond(fn () => $this->unread->counts($this->userId) + [
			'latestPostId' => $this->unread->latestPostId(),
			'latestCommentId' => $this->unread->latestCommentId(),
		]);
	}

	/**
	 * Mark posts up to an id as read, and optionally comments on the person's own posts.
	 */
	#[NoAdminRequired]
	public function markRead(?int $posts = null, ?int $comments = null): DataResponse {
		return $this->respond(function () use ($posts, $comments) {
			if ($posts !== null) {
				$this->unread->markPostsRead($this->userId, $posts);
			}
			if ($comments !== null) {
				$this->unread->markCommentsRead($this->userId, $comments);
			}
			return $this->unread->counts($this->userId);
		});
	}
}
