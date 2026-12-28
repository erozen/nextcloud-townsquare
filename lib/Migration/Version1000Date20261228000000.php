<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Videos and media on comments: the images table becomes a table of media of any kind.
 * Existing rows are photos of posts and keep working unchanged.
 */
class Version1000Date20261228000000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('townsquare_images');

		if (!$table->hasColumn('comment_id')) {
			// Set when the media belongs to a comment. The post id then names the post it was written on.
			$table->addColumn('comment_id', Types::BIGINT, ['notnull' => false]);
			$table->addIndex(['comment_id'], 'ts_images_comment_idx');
		}
		if (!$table->hasColumn('user_id')) {
			// Whose files hold the file. For a comment that is the commenter, not the post's author.
			$table->addColumn('user_id', Types::STRING, ['notnull' => false, 'length' => 64]);
		}
		if (!$table->hasColumn('kind')) {
			$table->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 8, 'default' => 'image']);
		}
		if (!$table->hasColumn('poster_file_id')) {
			$table->addColumn('poster_file_id', Types::BIGINT, ['notnull' => false]);
		}
		if (!$table->hasColumn('duration_ms')) {
			$table->addColumn('duration_ms', Types::INTEGER, ['notnull' => true, 'default' => 0]);
		}
		if (!$table->hasColumn('animated')) {
			$table->addColumn('animated', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		}

		return $schema;
	}

	/**
	 * Photos stored before this version belong to the author of their post.
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('i.id', 'p.user_id')
			->from('townsquare_images', 'i')
			->innerJoin('i', 'townsquare_posts', 'p', $qb->expr()->eq('i.post_id', 'p.id'))
			->where($qb->expr()->isNull('i.user_id'));
		$result = $qb->executeQuery();
		$owners = $result->fetchAll();
		$result->closeCursor();

		foreach ($owners as $row) {
			$update = $this->db->getQueryBuilder();
			$update->update('townsquare_images')
				->set('user_id', $update->createNamedParameter($row['user_id']))
				->where($update->expr()->eq('id', $update->createNamedParameter((int)$row['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
			$update->executeStatement();
		}
	}
}
