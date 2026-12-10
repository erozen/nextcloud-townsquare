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
 * @template-extends QBMapper<PostImage>
 */
class PostImageMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'townsquare_images', PostImage::class);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function find(int $id): PostImage {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * @param int[] $postIds
	 * @return array<int, PostImage[]> images grouped by post id, in display order
	 */
	public function findByPostIds(array $postIds): array {
		$grouped = [];
		foreach (array_chunk($postIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->in('post_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->orderBy('position', 'ASC')
				->addOrderBy('id', 'ASC');
			foreach ($this->findEntities($qb) as $image) {
				$grouped[$image->getPostId()][] = $image;
			}
		}
		return $grouped;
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
}
