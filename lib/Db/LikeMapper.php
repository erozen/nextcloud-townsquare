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
 * @template-extends QBMapper<Like>
 */
class LikeMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'townsquare_likes', Like::class);
	}

	public function findPair(int $postId, string $userId): ?Like {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('post_id', $qb->createNamedParameter($postId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function countForPost(int $postId): int {
		return $this->countsForPosts([$postId])[$postId] ?? 0;
	}

	/**
	 * @param int[] $postIds
	 * @return array<int, int> like count per post id
	 */
	public function countsForPosts(array $postIds): array {
		$counts = [];
		foreach (array_chunk($postIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('post_id')
				->selectAlias($qb->func()->count('*'), 'cnt')
				->from($this->getTableName())
				->where($qb->expr()->in('post_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->groupBy('post_id');
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$counts[(int)$row['post_id']] = (int)$row['cnt'];
			}
			$result->closeCursor();
		}
		return $counts;
	}

	/**
	 * @param int[] $postIds
	 * @return array<int, true> post ids the user has liked
	 */
	public function likedByUser(array $postIds, string $userId): array {
		$liked = [];
		foreach (array_chunk($postIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('post_id')
				->from($this->getTableName())
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->andWhere($qb->expr()->in('post_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$liked[(int)$row['post_id']] = true;
			}
			$result->closeCursor();
		}
		return $liked;
	}

	/**
	 * @param int[] $postIds
	 */
	public function deleteByPostIds(array $postIds): void {
		foreach (array_chunk($postIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($this->getTableName())
				->where($qb->expr()->in('post_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$qb->executeStatement();
		}
	}

	public function deleteForUser(string $uid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		$qb->executeStatement();
	}
}
