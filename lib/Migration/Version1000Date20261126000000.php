<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1000Date20261126000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('townsquare_posts')) {
			$table = $schema->createTable('townsquare_posts');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('body', Types::TEXT, ['notnull' => false]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['user_id', 'id'], 'ts_posts_user_idx');
		}

		if (!$schema->hasTable('townsquare_images')) {
			$table = $schema->createTable('townsquare_images');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$table->addColumn('post_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('mime', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('width', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$table->addColumn('height', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$table->addColumn('position', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['post_id'], 'ts_images_post_idx');
		}

		if (!$schema->hasTable('townsquare_follows')) {
			$table = $schema->createTable('townsquare_follows');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$table->addColumn('follower_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('followee_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			// 0 = followed manually, 1 = created by group auto-follow
			$table->addColumn('source', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			// 1 = the follower opted out of an auto-follow; keeps sync from re-adding it
			$table->addColumn('hidden', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['follower_id', 'followee_id'], 'ts_follows_pair_idx');
			$table->addIndex(['followee_id'], 'ts_follows_followee_idx');
		}

		if (!$schema->hasTable('townsquare_likes')) {
			$table = $schema->createTable('townsquare_likes');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$table->addColumn('post_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['post_id', 'user_id'], 'ts_likes_pair_idx');
			$table->addIndex(['user_id'], 'ts_likes_user_idx');
		}

		if (!$schema->hasTable('townsquare_comments')) {
			$table = $schema->createTable('townsquare_comments');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$table->addColumn('post_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('body', Types::TEXT, ['notnull' => false]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['post_id', 'id'], 'ts_comments_post_idx');
			$table->addIndex(['user_id'], 'ts_comments_user_idx');
		}

		return $schema;
	}
}
