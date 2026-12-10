<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Notification;

use OCA\TownSquare\AppInfo\Application;
use OCA\TownSquare\Exception\NotFoundException;
use OCA\TownSquare\Service\NotificationService;
use OCA\TownSquare\Service\PostService;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Turns the stored notification into text, a link and an icon for the bell.
 */
class Notifier implements INotifier {
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $urlGenerator,
		private IUserManager $userManager,
		private PostService $posts,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Town Square');
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException();
		}

		$subject = $notification->getSubject();
		if (!in_array($subject, [NotificationService::SUBJECT_POST, NotificationService::SUBJECT_COMMENT], true)) {
			throw new UnknownNotificationException();
		}

		$postId = (int)$notification->getObjectId();
		try {
			$this->posts->find($postId);
		} catch (NotFoundException) {
			// The post was deleted after the notification was sent.
			throw new AlreadyProcessedException();
		}

		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$actor = (string)($notification->getSubjectParameters()['actor'] ?? '');
		$actorName = $this->userManager->getDisplayName($actor) ?? $actor;

		$text = $subject === NotificationService::SUBJECT_POST
			? $l->t('{user} posted something new')
			: $l->t('{user} commented on your post');

		$notification->setRichSubject($text, [
			'user' => ['type' => 'user', 'id' => $actor, 'name' => $actorName],
		]);
		$notification->setParsedSubject(str_replace('{user}', $actorName, $text));
		// This runs inside the Notifications app's own request, where this app's routes may not
		// be loaded, so the address is built from the fixed app path instead of a route name.
		$notification->setLink($this->urlGenerator->getAbsoluteURL('/index.php/apps/' . Application::APP_ID . '/') . '#/post/' . $postId);
		try {
			$notification->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app.svg')));
		} catch (\Throwable) {
			// No icon is better than no notification.
		}
		return $notification;
	}
}
