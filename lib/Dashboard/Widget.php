<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Dashboard;

use OCA\TownSquare\AppInfo\Application;
use OCA\TownSquare\Service\PostService;
use OCA\TownSquare\Service\UnreadService;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\IReloadableWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * The newest posts from the people you follow, on the Nextcloud dashboard.
 *
 * Only plain text is handed to the dashboard (it escapes it), and the list is the same one the
 * feed shows: the viewer's own feed, so the widget reveals nothing the app would not.
 */
class Widget implements IAPIWidgetV2, IIconWidget, IButtonWidget, IReloadableWidget {
	private const SNIPPET_LENGTH = 120;

	public function __construct(
		private IL10N $l,
		private IURLGenerator $urlGenerator,
		private PostService $posts,
		private UnreadService $unread,
		private LoggerInterface $logger,
	) {
	}

	public function getId(): string {
		return Application::APP_ID;
	}

	public function getTitle(): string {
		return $this->l->t('Town Square');
	}

	public function getOrder(): int {
		return 12;
	}

	public function getIconClass(): string {
		return 'icon-townsquare';
	}

	public function getIconUrl(): string {
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg'));
	}

	public function getUrl(): ?string {
		return $this->appUrl();
	}

	public function load(): void {
		// Everything is delivered through getItemsV2(), so there is nothing to load.
	}

	public function getReloadInterval(): int {
		return 120;
	}

	public function getWidgetButtons(string $userId): array {
		return [
			new WidgetButton(WidgetButton::TYPE_NEW, $this->appUrl(), $this->l->t('Write a post')),
			new WidgetButton(WidgetButton::TYPE_MORE, $this->appUrl(), $this->l->t('Open Town Square')),
		];
	}

	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
		try {
			$before = ($since !== null && ctype_digit($since)) ? (int)$since : null;
			$page = $this->posts->feed($userId, $before, max(1, min($limit, 20)));
			$seen = $this->unread->seenPostId($userId);
		} catch (\Throwable $e) {
			// An empty widget is better than a broken dashboard.
			$this->logger->warning('Town Square widget could not load: ' . $e->getMessage(), ['exception' => $e]);
			return new WidgetItems([], $this->l->t('Nothing to show right now'));
		}

		$items = [];
		foreach ($page['posts'] as $post) {
			$author = $post['author'];
			$new = $post['id'] > $seen && $author['uid'] !== $userId;
			$items[] = new WidgetItem(
				($new ? '● ' : '') . $author['displayName'],
				$this->snippet($post['body'], $post['media']),
				$this->appUrl() . '#/post/' . $post['id'],
				$this->urlGenerator->getAbsoluteURL($this->urlGenerator->linkToRoute('core.avatar.getAvatar', [
					'userId' => $author['uid'],
					'size' => 64,
				])),
				(string)$post['id'],
			);
		}

		return new WidgetItems($items, $this->l->t('Nothing new yet. Follow some people to fill your feed.'));
	}

	private function appUrl(): string {
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->linkToRoute('townsquare.page.index'));
	}

	/**
	 * One short line of plain text, with a note when the post has photos or a video.
	 *
	 * @param list<array{kind: string}> $media
	 */
	private function snippet(string $body, array $media): string {
		$text = trim((string)preg_replace('/\s+/u', ' ', $body));
		if (mb_strlen($text) > self::SNIPPET_LENGTH) {
			$text = rtrim(mb_substr($text, 0, self::SNIPPET_LENGTH - 1)) . '…';
		}

		$videos = count(array_filter($media, fn (array $m) => $m['kind'] === 'video'));
		$photos = count($media) - $videos;
		$notes = [];
		if ($photos > 0) {
			$notes[] = $this->l->n('%n photo', '%n photos', $photos);
		}
		if ($videos > 0) {
			$notes[] = $this->l->n('%n video', '%n videos', $videos);
		}
		if ($notes === []) {
			return $text;
		}
		$note = implode(', ', $notes);
		return $text === '' ? $note : $text . ' · ' . $note;
	}
}
