<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Listener;

use OCA\TownSquare\Service\FollowService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\UserAddedEvent;

/**
 * When someone joins a group, everybody who follows that group (including everyone in an
 * admin's auto-follow group who has not opted out) follows them straight away. When a group
 * is deleted, the choices people made about it are removed.
 *
 * @template-implements IEventListener<UserAddedEvent|GroupDeletedEvent>
 */
class GroupMembershipListener implements IEventListener {
	public function __construct(
		private FollowService $follows,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof GroupDeletedEvent) {
			$this->follows->groupDeleted($event->getGroup()->getGID());
			return;
		}
		if (!($event instanceof UserAddedEvent)) {
			return;
		}
		$this->follows->memberJoined($event->getGroup(), $event->getUser()->getUID());
	}
}
