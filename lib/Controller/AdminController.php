<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Controller;

use OCA\TownSquare\Service\FollowService;
use OCA\TownSquare\Service\MediaTools;
use OCA\TownSquare\Service\SettingsService;
use OCP\AppFramework\Http\DataResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Admin-only endpoints. There is deliberately no #[NoAdminRequired] here, so
 * Nextcloud rejects everyone who is not an administrator.
 */
class AdminController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private SettingsService $settings,
		private FollowService $follows,
		private MediaTools $tools,
		private IGroupManager $groupManager,
	) {
		parent::__construct($request, $logger);
	}

	public function getSettings(): DataResponse {
		return $this->respond(function () {
			$settings = $this->settings->getAll();
			// Send display names too, so the picker can show the selected groups.
			$settings['groups'] = array_map(
				fn (string $gid) => ['id' => $gid, 'displayName' => $this->groupManager->get($gid)?->getDisplayName() ?? $gid],
				$settings['autoFollowGroups'],
			);
			$settings['capabilities'] = $this->capabilities();
			return $settings;
		});
	}

	/**
	 * @param string[] $autoFollowGroups
	 */
	public function setSettings(
		array $autoFollowGroups = [],
		int $maxImagesPerPost = SettingsService::DEFAULT_MAX_IMAGES,
		int $maxImageMb = SettingsService::DEFAULT_MAX_IMAGE_MB,
		int $maxVideoMb = SettingsService::DEFAULT_MAX_VIDEO_MB,
		int $maxVideoSeconds = SettingsService::DEFAULT_MAX_VIDEO_SECONDS,
	): DataResponse {
		return $this->respond(function () use ($autoFollowGroups, $maxImagesPerPost, $maxImageMb, $maxVideoMb, $maxVideoSeconds) {
			$this->settings->save($autoFollowGroups, $maxImagesPerPost, $maxImageMb, $maxVideoMb, $maxVideoSeconds);
			// Apply a changed group list immediately rather than waiting for the next join.
			$created = $this->follows->syncAllGroups();
			return $this->settings->getAll() + ['followsCreated' => $created, 'capabilities' => $this->capabilities()];
		});
	}

	/**
	 * What this server can do with media, and the PHP limits that apply to uploads, for the settings page.
	 *
	 * @return array<string, mixed>
	 */
	private function capabilities(): array {
		$found = $this->tools->capabilities();
		return [
			'heic' => $found['heic'],
			'video' => ['ok' => $found['video']['ok'], 'version' => $found['video']['version']],
			'gd' => $found['gd'],
			'php' => [
				'uploadMaxFilesize' => (string)ini_get('upload_max_filesize'),
				'postMaxSize' => (string)ini_get('post_max_size'),
				'memoryLimit' => (string)ini_get('memory_limit'),
			],
		];
	}

	public function searchGroups(string $search = ''): DataResponse {
		return $this->respond(function () use ($search) {
			$groups = [];
			foreach ($this->groupManager->search($search, 25) as $group) {
				$groups[] = ['id' => $group->getGID(), 'displayName' => $group->getDisplayName()];
			}
			return $groups;
		});
	}

	public function sync(): DataResponse {
		return $this->respond(fn () => ['followsCreated' => $this->follows->syncAllGroups()]);
	}
}
