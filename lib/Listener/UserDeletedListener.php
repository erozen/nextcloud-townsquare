<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Listener;

use OCA\TownSquare\Service\PostService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * Removes everything a deleted account leaves behind in Town Square.
 *
 * Two things matter here, both learned from a real failure where another app's handler
 * threw while an account was being deleted:
 *
 *  - This listener is registered with a high priority so it runs before other apps' handlers.
 *    A broken handler elsewhere then cannot stop this cleanup from happening.
 *  - Errors are caught and logged instead of thrown. A problem in Town Square must never
 *    stop the other apps' handlers from running or leave the deletion half done. If cleanup
 *    does fail, `occ townsquare:cleanup-orphans` repairs it later.
 *
 * @template-implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private PostService $posts,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof UserDeletedEvent)) {
			return;
		}

		$uid = $event->getUser()->getUID();
		try {
			$this->posts->purgeUser($uid);
		} catch (\Throwable $e) {
			$this->logger->error(
				'Town Square could not remove the content of deleted user ' . $uid
				. '. Run "occ townsquare:cleanup-orphans" to finish the job.',
				['exception' => $e],
			);
		}
	}
}
