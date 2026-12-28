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
 * @template-extends QBMapper<Media>
 */
class MediaMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'townsquare_images', Media::class);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function find(int $id): Media {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * The media of the posts themselves, not of their comments.
	 *
	 * @param int[] $postIds
	 * @return array<int, Media[]> grouped by post id, in display order
	 */
	public function findByPostIds(array $postIds): array {
		$grouped = [];
		foreach (array_chunk($postIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->in('post_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->isNull('comment_id'))
				->orderBy('position', 'ASC')
				->addOrderBy('id', 'ASC');
			foreach ($this->findEntities($qb) as $media) {
				$grouped[$media->getPostId()][] = $media;
			}
		}
		return $grouped;
	}

	/**
	 * @param int[] $commentIds
	 * @return array<int, Media[]> grouped by comment id, in display order
	 */
	public function findByCommentIds(array $commentIds): array {
		$grouped = [];
		foreach (array_chunk($commentIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->in('comment_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->orderBy('position', 'ASC')
				->addOrderBy('id', 'ASC');
			foreach ($this->findEntities($qb) as $media) {
				$grouped[(int)$media->getCommentId()][] = $media;
			}
		}
		return $grouped;
	}

	/**
	 * Everything attached to these posts, including the media of the comments written on them.
	 *
	 * @param int[] $postIds
	 * @return Media[]
	 */
	public function findEverythingOnPosts(array $postIds): array {
		$all = [];
		foreach (array_chunk($postIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->in('post_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			array_push($all, ...$this->findEntities($qb));
		}
		return $all;
	}

	/**
	 * @return Media[] the media attached to the comments written by $uid
	 */
	public function findOnCommentsBy(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->isNotNull('comment_id'))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		return $this->findEntities($qb);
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

	/**
	 * Forget the media of the comments written by $uid (their files go with the account).
	 */
	public function deleteOnCommentsBy(string $uid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->isNotNull('comment_id'))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		$qb->executeStatement();
	}
}
