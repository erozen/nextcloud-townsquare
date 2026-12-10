<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Controller;

use OCA\TownSquare\Service\FollowService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class GroupController extends ApiController {
	private string $userId;

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private FollowService $follows,
		?string $userId,
	) {
		parent::__construct($request, $logger);
		$this->userId = $userId ?? '';
	}

	/**
	 * The groups the signed-in person belongs to and whether they follow each of them.
	 */
	#[NoAdminRequired]
	public function index(): DataResponse {
		return $this->respond(fn () => $this->follows->groupsFor($this->userId));
	}

	/**
	 * Follow everyone in a group, or stop. Example body: {"group": "family", "follow": true}
	 */
	#[NoAdminRequired]
	public function follow(string $group, bool $follow): DataResponse {
		return $this->respond(function () use ($group, $follow) {
			$this->follows->setGroupFollow($this->userId, $group, $follow);
			return $this->follows->groupsFor($this->userId);
		});
	}
}
