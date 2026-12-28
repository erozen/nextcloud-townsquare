<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Controller;

use OCA\TownSquare\AppInfo\Application;
use OCA\TownSquare\Service\MediaTools;
use OCA\TownSquare\Service\NotificationPreferences;
use OCA\TownSquare\Service\PostService;
use OCA\TownSquare\Service\SettingsService;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Util;

class PageController extends Controller {
	/** Nextcloud's default blue, used for the phone's title bar and the splash screen. */
	private const THEME_COLOR = '#00679e';

	public function __construct(
		IRequest $request,
		private IInitialState $initialState,
		private PostService $posts,
		private SettingsService $settings,
		private MediaTools $tools,
		private NotificationPreferences $preferences,
		private IURLGenerator $urlGenerator,
		private IAppManager $appManager,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	public function index(): TemplateResponse {
		$this->initialState->provideInitialState('user', [
			'uid' => $this->userId,
			'displayName' => $this->posts->displayName((string)$this->userId),
		]);
		$this->initialState->provideInitialState('preferences', $this->preferences->all((string)$this->userId));
		$capabilities = $this->tools->capabilities();
		$this->initialState->provideInitialState('config', [
			'maxImagesPerPost' => $this->settings->getMaxImagesPerPost(),
			'maxImageMb' => (int)($this->settings->getMaxImageBytes() / 1024 / 1024),
			'maxVideoMb' => (int)($this->settings->getMaxVideoBytes() / 1024 / 1024),
			'maxVideoSeconds' => $this->settings->getMaxVideoSeconds(),
			// Whether this server can convert HEIC photos and handle videos. The picker hides what it cannot do.
			'canConvertHeic' => $capabilities['heic']['ok'],
			'canPostVideo' => $capabilities['video']['ok'],
			'maxPostLength' => SettingsService::MAX_POST_LENGTH,
			'maxCommentLength' => SettingsService::MAX_COMMENT_LENGTH,
		]);

		// Lets a phone install the page as an app with its own icon, full screen.
		Util::addHeader('link', ['rel' => 'manifest', 'href' => $this->urlGenerator->linkToRoute('townsquare.page.manifest')]);
		Util::addHeader('link', ['rel' => 'apple-touch-icon', 'href' => $this->icon('apple-touch-icon.png')]);
		// The tab icon. Nextcloud puts its own on every page; the front end removes that one.
		Util::addHeader('link', ['rel' => 'icon', 'type' => 'image/svg+xml', 'href' => $this->icon('favicon.svg')]);
		Util::addHeader('link', ['rel' => 'icon', 'type' => 'image/png', 'sizes' => '32x32', 'href' => $this->icon('favicon-32.png')]);
		Util::addHeader('link', ['rel' => 'icon', 'type' => 'image/png', 'sizes' => '48x48', 'href' => $this->icon('favicon-48.png')]);
		Util::addHeader('meta', ['name' => 'theme-color', 'content' => self::THEME_COLOR]);
		Util::addHeader('meta', ['name' => 'mobile-web-app-capable', 'content' => 'yes']);
		Util::addHeader('meta', ['name' => 'apple-mobile-web-app-capable', 'content' => 'yes']);
		Util::addHeader('meta', ['name' => 'apple-mobile-web-app-title', 'content' => 'Town Square']);

		Util::addScript(Application::APP_ID, Application::APP_ID . '-main');
		return new TemplateResponse(Application::APP_ID, 'index');
	}

	/**
	 * The description a browser reads to offer "install". It has to be readable without being
	 * signed in, because browsers fetch it without cookies, and it holds nothing private.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	public function manifest(): JSONResponse {
		$start = $this->urlGenerator->linkToRoute('townsquare.page.index');
		$response = new JSONResponse([
			'name' => 'Town Square',
			'short_name' => 'Town Square',
			'description' => 'A small, private social feed for the people on this Nextcloud.',
			'id' => $start,
			'start_url' => $start,
			'scope' => $start,
			'display' => 'standalone',
			'orientation' => 'portrait-primary',
			'background_color' => self::THEME_COLOR,
			'theme_color' => self::THEME_COLOR,
			'icons' => [
				['src' => $this->icon('icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
				['src' => $this->icon('icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
				['src' => $this->icon('icon-maskable-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
			],
		]);
		$response->addHeader('Content-Type', 'application/manifest+json');
		$response->cacheFor(3600);
		return $response;
	}

	/**
	 * The address of one of the app's images. The version on the end makes browsers and phones fetch a
	 * changed icon after an upgrade instead of keeping the old one they stored under the same address.
	 */
	private function icon(string $file): string {
		$url = $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, $file));
		return $url . '?v=' . rawurlencode($this->appManager->getAppVersion(Application::APP_ID));
	}
}
