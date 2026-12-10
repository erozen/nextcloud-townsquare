<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getPostId()
 * @method void setPostId(int $postId)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getBody()
 * @method void setBody(string $body)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Comment extends Entity {
	protected ?int $postId = null;
	protected ?string $userId = null;
	protected ?string $body = null;
	protected ?int $createdAt = null;

	public function __construct() {
		$this->addType('postId', 'integer');
		$this->addType('createdAt', 'integer');
	}
}
