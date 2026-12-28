<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Controller;

use OCA\TownSquare\AppInfo\Application;
use OCA\TownSquare\Db\MediaMapper;
use OCA\TownSquare\Db\PostMapper;
use OCA\TownSquare\Exception\NotFoundException;
use OCA\TownSquare\Http\RangeResponse;
use OCA\TownSquare\Service\MediaService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\FileDisplayResponse;
use OCP\AppFramework\Http\Response;
use OCP\IPreview;
use OCP\IRequest;

/**
 * Serves photos, animations and videos to any logged-in user. The files live in the author's
 * own folder, which other users cannot open directly, so they are read here on the server and
 * handed over with a fixed, safe content type.
 */
class MediaController extends Controller {
	private const MAX_PREVIEW = 2048;

	public function __construct(
		IRequest $request,
		private MediaMapper $mediaMapper,
		private PostMapper $postMapper,
		private MediaService $media,
		private IPreview $preview,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** The address used before videos existed. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function showLegacy(int $id, int $w = 0): Response {
		return $this->show($id, $w);
	}

	/**
	 * @param int $w when set, a resized version of a photo that fits in w x w pixels
	 * @param int $poster 1 to get a video's still picture instead of the video
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(int $id, int $w = 0, int $poster = 0): Response {
		try {
			$media = $this->mediaMapper->find($id);
			// Media of a post that is gone (or whose author's account is gone) cannot be opened.
			$post = $this->postMapper->find($media->getPostId());
			$owner = $post->getUserId();
			$file = $poster === 1 ? $this->media->getPoster($media, $owner) : $this->media->getFile($media, $owner);
		} catch (DoesNotExistException|NotFoundException) {
			return new DataResponse(['message' => 'Not found'], Http::STATUS_NOT_FOUND);
		}

		$headers = [
			'X-Content-Type-Options' => 'nosniff',
			'Content-Security-Policy' => "default-src 'none'; sandbox",
		];

		if ($media->isVideo() && $poster !== 1) {
			$response = new RangeResponse($file, $media->getMime(), $this->request->getHeader('Range') ?: null, $headers);
			$response->cacheFor(60 * 60 * 24 * 30, false, true);
			return $response;
		}

		$source = $file;
		$mime = $poster === 1 ? 'image/jpeg' : $media->getMime();
		// Animations are sent as they are: a resized preview of one is a single still frame.
		if ($w > 0 && $poster !== 1 && $media->getAnimated() === 0 && $mime !== 'image/gif') {
			$size = min($w, self::MAX_PREVIEW);
			try {
				$source = $this->preview->getPreview($file, $size, $size, false);
				$mime = $source->getMimeType();
			} catch (\Throwable) {
				// No preview available: fall back to the original.
				$source = $file;
			}
		}

		$response = new FileDisplayResponse($source, Http::STATUS_OK, $headers + ['Content-Type' => $mime]);
		// A media id never changes its content, so browsers may keep it for a long time.
		$response->cacheFor(60 * 60 * 24 * 30, false, true);
		return $response;
	}
}
