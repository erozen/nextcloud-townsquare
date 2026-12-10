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
 * @template-extends QBMapper<Comment>
 */
class CommentMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'townsquare_comments', Comment::class);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function find(int $id): Comment {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * Oldest first, so a thread reads top to bottom.
	 *
	 * @return Comment[]
	 */
	public function findByPost(int $postId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('post_id', $qb->createNamedParameter($postId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Comments by other people on $uid's posts that are newer than $sinceId.
	 */
	public function countOnPostsOf(string $uid, int $sinceId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from($this->getTableName(), 'c')
			->innerJoin('c', 'townsquare_posts', 'p', $qb->expr()->eq('c.post_id', 'p.id'))
			->where($qb->expr()->eq('p.user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->neq('c.user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->gt('c.id', $qb->createNamedParameter($sinceId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * How many comments by other people are newer than $sinceId, per post.
	 *
	 * @param int[] $postIds
	 * @return array<int, int>
	 */
	public function newCountsForPosts(array $postIds, string $exceptUid, int $sinceId): array {
		$counts = [];
		foreach (array_chunk($postIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('post_id')
				->selectAlias($qb->func()->count('*'), 'cnt')
				->from($this->getTableName())
				->where($qb->expr()->in('post_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->neq('user_id', $qb->createNamedParameter($exceptUid)))
				->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($sinceId, IQueryBuilder::PARAM_INT)))
				->groupBy('post_id');
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$counts[(int)$row['post_id']] = (int)$row['cnt'];
			}
			$result->closeCursor();
		}
		return $counts;
	}

	/** The highest comment id, or 0 when there are none. */
	public function maxId(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->max('id'))->from($this->getTableName());
		$result = $qb->executeQuery();
		$max = (int)$result->fetchOne();
		$result->closeCursor();
		return $max;
	}

	/**
	 * @param int[] $postIds
	 * @return array<int, int> comment count per post id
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
