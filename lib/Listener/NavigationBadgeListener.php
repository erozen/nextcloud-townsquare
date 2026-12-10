<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Listener;

use OCA\TownSquare\AppInfo\Application;
use OCA\TownSquare\Service\UnreadService;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\INavigationManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Puts the unread dot on Town Square's icon in Nextcloud's top bar, on every page of
 * Nextcloud, so new things are visible even while someone is in Files or Talk.
 *
 * @template-implements IEventListener<BeforeTemplateRenderedEvent>
 */
class NavigationBadgeListener implements IEventListener {
	public function __construct(
		private IUserSession $session,
		private UnreadService $unread,
		private INavigationManager $navigation,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof BeforeTemplateRenderedEvent)) {
			return;
		}
		$user = $this->session->getUser();
		if ($user === null || !$event->isLoggedIn()) {
			return;
		}
		try {
			$counts = $this->unread->counts($user->getUID());
			$this->navigation->setUnreadCounter(Application::APP_ID, $counts['posts'] + $counts['comments']);
		} catch (\Throwable $e) {
			// A badge is never worth breaking a page for.
			$this->logger->warning('Town Square could not count unread items: ' . $e->getMessage(), ['exception' => $e]);
		}
	}
}
