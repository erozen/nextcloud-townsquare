<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getFollowerId()
 * @method void setFollowerId(string $followerId)
 * @method string getFolloweeId()
 * @method void setFolloweeId(string $followeeId)
 * @method int getSource()
 * @method void setSource(int $source)
 * @method int getHidden()
 * @method void setHidden(int $hidden)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Follow extends Entity {
	public const SOURCE_MANUAL = 0;
	public const SOURCE_GROUP = 1;

	protected ?string $followerId = null;
	protected ?string $followeeId = null;
	protected ?int $source = null;
	protected ?int $hidden = null;
	protected ?int $createdAt = null;

	public function __construct() {
		$this->addType('source', 'integer');
		$this->addType('hidden', 'integer');
		$this->addType('createdAt', 'integer');
	}
}
