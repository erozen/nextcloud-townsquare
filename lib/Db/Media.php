<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One photo, animation or video attached to a post or to a comment. The file itself lives in
 * the author's own Nextcloud files; this row says where it belongs and how to show it.
 *
 * (The table is still called townsquare_images, from before videos and comment media existed.)
 *
 * @method int getPostId()
 * @method void setPostId(int $postId)
 * @method int|null getCommentId()
 * @method void setCommentId(?int $commentId)
 * @method string|null getUserId()
 * @method void setUserId(?string $userId)
 * @method int getFileId()
 * @method void setFileId(int $fileId)
 * @method string getKind()
 * @method void setKind(string $kind)
 * @method string getMime()
 * @method void setMime(string $mime)
 * @method int getWidth()
 * @method void setWidth(int $width)
 * @method int getHeight()
 * @method void setHeight(int $height)
 * @method int getPosition()
 * @method void setPosition(int $position)
 * @method int|null getPosterFileId()
 * @method void setPosterFileId(?int $posterFileId)
 * @method int getDurationMs()
 * @method void setDurationMs(int $durationMs)
 * @method int getAnimated()
 * @method void setAnimated(int $animated)
 */
class Media extends Entity {
	public const KIND_IMAGE = 'image';
	public const KIND_VIDEO = 'video';

	/** The post the media belongs to, or the post a comment was written on. */
	protected ?int $postId = null;
	/** Set when the media belongs to a comment rather than to the post itself. */
	protected ?int $commentId = null;
	/** The account whose files hold the file: the author of the post or comment. */
	protected ?string $userId = null;
	protected ?int $fileId = null;
	protected ?string $kind = self::KIND_IMAGE;
	protected ?string $mime = null;
	protected ?int $width = null;
	protected ?int $height = null;
	protected ?int $position = null;
	/** Video only: the file id of the still picture shown before it plays. */
	protected ?int $posterFileId = null;
	protected ?int $durationMs = 0;
	/** 1 for an animated GIF, WebP or PNG. Such files are never resized, which would freeze them. */
	protected ?int $animated = 0;

	public function __construct() {
		$this->addType('postId', 'integer');
		$this->addType('commentId', 'integer');
		$this->addType('fileId', 'integer');
		$this->addType('width', 'integer');
		$this->addType('height', 'integer');
		$this->addType('position', 'integer');
		$this->addType('posterFileId', 'integer');
		$this->addType('durationMs', 'integer');
		$this->addType('animated', 'integer');
	}

	public function isVideo(): bool {
		return $this->kind === self::KIND_VIDEO;
	}
}
