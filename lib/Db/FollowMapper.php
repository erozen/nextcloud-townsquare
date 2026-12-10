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
 * @template-extends QBMapper<Follow>
 */
class FollowMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'townsquare_follows', Follow::class);
	}

	public function findPair(string $followerId, string $followeeId): ?Follow {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('follower_id', $qb->createNamedParameter($followerId)))
			->andWhere($qb->expr()->eq('followee_id', $qb->createNamedParameter($followeeId)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Ids of the users $uid actively follows.
	 *
	 * @return string[]
	 */
	public function followingIds(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('followee_id')
			->from($this->getTableName())
			->where($qb->expr()->eq('follower_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$ids = array_map('strval', $result->fetchAll(\PDO::FETCH_COLUMN));
		$result->closeCursor();
		return $ids;
	}

	/**
	 * Ids of the users who actively follow $uid.
	 *
	 * @return string[]
	 */
	public function followerIds(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('follower_id')
			->from($this->getTableName())
			->where($qb->expr()->eq('followee_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$ids = array_map('strval', $result->fetchAll(\PDO::FETCH_COLUMN));
		$result->closeCursor();
		return $ids;
	}

	/**
	 * All pairs (including opted-out ones) among a set of users, as "follower\0followee" keys.
	 * Used by the group sync so it never recreates a follow the user removed.
	 *
	 * @param string[] $uids
	 * @return array<string, true>
	 */
	public function existingPairs(array $uids): array {
		$pairs = [];
		foreach (array_chunk($uids, 400) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('follower_id', 'followee_id')
				->from($this->getTableName())
				->where($qb->expr()->in('follower_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$pairs[$row['follower_id'] . "\0" . $row['followee_id']] = true;
			}
			$result->closeCursor();
		}
		return $pairs;
	}

	public function deleteForUser(string $uid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->orX(
				$qb->expr()->eq('follower_id', $qb->createNamedParameter($uid)),
				$qb->expr()->eq('followee_id', $qb->createNamedParameter($uid)),
			));
		$qb->executeStatement();
	}
}
