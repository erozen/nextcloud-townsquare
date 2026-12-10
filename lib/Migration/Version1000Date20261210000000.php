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

/**
 * Who follows (or has opted out of following) which group.
 */
class Version1000Date20261210000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('townsquare_group_follows')) {
			$table = $schema->createTable('townsquare_group_follows');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('group_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			// 1 = follows everyone in the group (and anyone who joins), 0 = opted out
			$table->addColumn('following', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['user_id', 'group_id'], 'ts_gfollows_pair_idx');
			$table->addIndex(['group_id'], 'ts_gfollows_group_idx');
		}

		return $schema;
	}
}
