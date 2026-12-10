<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Controller;

use OCA\TownSquare\AppInfo\Application;
use OCA\TownSquare\Db\PostImageMapper;
use OCA\TownSquare\Db\PostMapper;
use OCA\TownSquare\Exception\NotFoundException;
use OCA\TownSquare\Service\ImageService;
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
 * Serves post images to any logged-in user. The files live in the author's own
 * folder, which other users cannot open directly, so they are read here on the
 * server and handed over with a fixed, safe content type.
 */
class ImageController extends Controller {
	private const MAX_PREVIEW = 2048;

	public function __construct(
		IRequest $request,
		private PostImageMapper $imageMapper,
		private PostMapper $postMapper,
		private ImageService $images,
		private IPreview $preview,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * @param int $w when set, a resized version that fits in w x w pixels
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(int $id, int $w = 0): Response {
		try {
			$image = $this->imageMapper->find($id);
			$post = $this->postMapper->find($image->getPostId());
			$file = $this->images->getFile($post->getUserId(), $image);
		} catch (DoesNotExistException|NotFoundException) {
			return new DataResponse(['message' => 'Image not found'], Http::STATUS_NOT_FOUND);
		}

		$headers = [
			'X-Content-Type-Options' => 'nosniff',
			'Content-Security-Policy' => "default-src 'none'; sandbox",
		];

		$source = $file;
		$mime = $image->getMime();
		if ($w > 0 && $mime !== 'image/gif') {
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
		// An image id never changes its content, so browsers may keep it for a long time.
		$response->cacheFor(60 * 60 * 24 * 30, false, true);
		return $response;
	}
}
