<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Controller;

use OCA\TownSquare\Service\InteractionService;
use OCA\TownSquare\Service\PostService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class PostController extends ApiController {
	/** The signed-in user. Never empty inside an action: Nextcloud answers 401 before one runs. */
	private string $userId;

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PostService $posts,
		private InteractionService $interactions,
		// Null when nobody is logged in. The controller is built before Nextcloud's login check
		// runs, so a non-nullable type here turned every logged-out request into a 500 error.
		?string $userId,
	) {
		parent::__construct($request, $logger);
		$this->userId = $userId ?? '';
	}

	/**
	 * Chronological feed: your own posts plus the people you follow, newest first.
	 * Page through it by passing the "next" value of the previous page as $before.
	 */
	#[NoAdminRequired]
	public function feed(?int $before = null, int $limit = PostService::DEFAULT_PAGE_SIZE): DataResponse {
		return $this->respond(fn () => $this->posts->feed($this->userId, $before, $limit));
	}

	/**
	 * Multipart form: "body" (text) and "media[]" (photos and videos). "images[]" is accepted as well.
	 */
	#[NoAdminRequired]
	public function create(string $body = ''): DataResponse {
		return $this->respond(fn () => $this->posts->create(
			$this->userId,
			$body,
			[$this->request->getUploadedFile('media'), $this->request->getUploadedFile('images')],
		));
	}

	#[NoAdminRequired]
	public function show(int $id): DataResponse {
		return $this->respond(fn () => $this->posts->get($id, $this->userId));
	}

	#[NoAdminRequired]
	public function destroy(int $id): DataResponse {
		return $this->respond(function () use ($id) {
			$this->posts->delete($id, $this->userId);
			return ['success' => true];
		});
	}

	#[NoAdminRequired]
	public function like(int $id): DataResponse {
		return $this->respond(fn () => $this->interactions->like($id, $this->userId));
	}

	#[NoAdminRequired]
	public function unlike(int $id): DataResponse {
		return $this->respond(fn () => $this->interactions->unlike($id, $this->userId));
	}

	#[NoAdminRequired]
	public function comments(int $id): DataResponse {
		return $this->respond(fn () => $this->interactions->comments($id, $this->userId));
	}

	#[NoAdminRequired]
	public function addComment(int $id, string $body = ''): DataResponse {
		return $this->respond(fn () => $this->interactions->addComment(
			$id,
			$this->userId,
			$body,
			[$this->request->getUploadedFile('media'), $this->request->getUploadedFile('images')],
		));
	}

	#[NoAdminRequired]
	public function deleteComment(int $id): DataResponse {
		return $this->respond(function () use ($id) {
			$this->interactions->deleteComment($id, $this->userId);
			return ['success' => true];
		});
	}
}
