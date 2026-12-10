<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getGroupId()
 * @method void setGroupId(string $groupId)
 * @method int getFollowing()
 * @method void setFollowing(int $following)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class GroupFollow extends Entity {
	protected ?string $userId = null;
	protected ?string $groupId = null;
	protected ?int $following = null;
	protected ?int $createdAt = null;

	public function __construct() {
		$this->addType('following', 'integer');
		$this->addType('createdAt', 'integer');
	}
}
