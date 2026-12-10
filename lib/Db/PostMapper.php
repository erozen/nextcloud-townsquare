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
 * @template-extends QBMapper<Post>
 */
class PostMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'townsquare_posts', Post::class);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function find(int $id): Post {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * Posts by the viewer and by everyone they follow, newest first.
	 *
	 * @return Post[]
	 */
	public function findFeed(string $viewerUid, ?int $before, int $limit): array {
		$qb = $this->db->getQueryBuilder();

		$followed = $this->db->getQueryBuilder();
		$followed->select('followee_id')
			->from('townsquare_follows')
			->where($followed->expr()->eq('follower_id', $qb->createNamedParameter($viewerUid)))
			->andWhere($followed->expr()->eq('hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));

		$qb->select('p.*')
			->from($this->getTableName(), 'p')
			->where($qb->expr()->orX(
				$qb->expr()->eq('p.user_id', $qb->createNamedParameter($viewerUid)),
				$qb->expr()->in('p.user_id', $qb->createFunction($followed->getSQL())),
			))
			->orderBy('p.id', 'DESC')
			->setMaxResults($limit);

		if ($before !== null) {
			$qb->andWhere($qb->expr()->lt('p.id', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)));
		}

		return $this->findEntities($qb);
	}

	/**
	 * Posts in the viewer's feed from other people that are newer than $sinceId.
	 */
	public function countFeedSince(string $viewerUid, int $sinceId): int {
		$qb = $this->db->getQueryBuilder();

		$followed = $this->db->getQueryBuilder();
		$followed->select('followee_id')
			->from('townsquare_follows')
			->where($followed->expr()->eq('follower_id', $qb->createNamedParameter($viewerUid)))
			->andWhere($followed->expr()->eq('hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));

		$qb->select($qb->func()->count('*'))
			->from($this->getTableName(), 'p')
			->where($qb->expr()->gt('p.id', $qb->createNamedParameter($sinceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('p.user_id', $qb->createFunction($followed->getSQL())))
			->andWhere($qb->expr()->neq('p.user_id', $qb->createNamedParameter($viewerUid)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/** The highest post id, or 0 when there are none. */
	public function maxId(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->max('id'))->from($this->getTableName());
		$result = $qb->executeQuery();
		$max = (int)$result->fetchOne();
		$result->closeCursor();
		return $max;
	}

	/**
	 * @return Post[]
	 */
	public function findByUser(string $uid, ?int $before, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->orderBy('id', 'DESC')
			->setMaxResults($limit);

		if ($before !== null) {
			$qb->andWhere($qb->expr()->lt('id', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)));
		}

		return $this->findEntities($qb);
	}

	public function countByUser(string $uid): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'cnt'))
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * @return int[]
	 */
	public function findIdsByUser(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		$result = $qb->executeQuery();
		$ids = array_map('intval', $result->fetchAll(\PDO::FETCH_COLUMN));
		$result->closeCursor();
		return $ids;
	}

	/**
	 * @param int[] $ids
	 */
	public function deleteByIds(array $ids): void {
		foreach (array_chunk($ids, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($this->getTableName())
				->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$qb->executeStatement();
		}
	}
}
