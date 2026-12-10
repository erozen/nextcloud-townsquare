<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<GroupFollow>
 */
class GroupFollowMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'townsquare_group_follows', GroupFollow::class);
	}

	public function find(string $uid, string $gid): ?GroupFollow {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('group_id', $qb->createNamedParameter($gid)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * This person's choice for each group they have made one for.
	 *
	 * @return array<string, bool> group id => follows it
	 */
	public function forUser(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('group_id', 'following')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		$result = $qb->executeQuery();
		$choices = [];
		while ($row = $result->fetch()) {
			$choices[(string)$row['group_id']] = (int)$row['following'] === 1;
		}
		$result->closeCursor();
		return $choices;
	}

	/**
	 * Everyone who has made a choice for a group.
	 *
	 * @return array<string, bool> user id => follows it
	 */
	public function forGroup(string $gid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('user_id', 'following')
			->from($this->getTableName())
			->where($qb->expr()->eq('group_id', $qb->createNamedParameter($gid)));
		$result = $qb->executeQuery();
		$choices = [];
		while ($row = $result->fetch()) {
			$choices[(string)$row['user_id']] = (int)$row['following'] === 1;
		}
		$result->closeCursor();
		return $choices;
	}

	public function deleteForUser(string $uid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		$qb->executeStatement();
	}

	public function deleteForGroup(string $gid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('group_id', $qb->createNamedParameter($gid, IQueryBuilder::PARAM_STR)));
		$qb->executeStatement();
	}
}
