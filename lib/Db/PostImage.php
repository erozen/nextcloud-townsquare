<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getPostId()
 * @method void setPostId(int $postId)
 * @method int getFileId()
 * @method void setFileId(int $fileId)
 * @method string getMime()
 * @method void setMime(string $mime)
 * @method int getWidth()
 * @method void setWidth(int $width)
 * @method int getHeight()
 * @method void setHeight(int $height)
 * @method int getPosition()
 * @method void setPosition(int $position)
 */
class PostImage extends Entity {
	protected ?int $postId = null;
	protected ?int $fileId = null;
	protected ?string $mime = null;
	protected ?int $width = null;
	protected ?int $height = null;
	protected ?int $position = null;

	public function __construct() {
		$this->addType('postId', 'integer');
		$this->addType('fileId', 'integer');
		$this->addType('width', 'integer');
		$this->addType('height', 'integer');
		$this->addType('position', 'integer');
	}
}
