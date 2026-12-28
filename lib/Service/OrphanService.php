<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

use OCP\IDBConnection;
use OCP\IUserManager;

/**
 * Finds content that belongs to accounts that no longer exist.
 *
 * Normally this cannot happen, because deleting an account removes its content. It can after
 * an interrupted deletion. Removal is only ever started by an administrator, never in the
 * background: if a user backend such as LDAP is briefly unreachable its accounts look
 * missing, and an automatic purge would then delete real people's posts.
 */
class OrphanService {
	/** Every table and column in which an account id is stored. */
	private const COLUMNS = [
		['townsquare_posts', 'user_id'],
		['townsquare_comments', 'user_id'],
		['townsquare_likes', 'user_id'],
		['townsquare_images', 'user_id'],
		['townsquare_follows', 'follower_id'],
		['townsquare_follows', 'followee_id'],
	];

	public function __construct(
		private IDBConnection $db,
		private IUserManager $userManager,
		private PostService $posts,
	) {
	}

	/**
	 * Every account id Town Square holds data for.
	 *
	 * @return string[]
	 */
	public function knownAccounts(): array {
		$ids = [];
		foreach (self::COLUMNS as [$table, $column]) {
			$qb = $this->db->getQueryBuilder();
			$qb->selectDistinct($column)->from($table)->where($qb->expr()->isNotNull($column));
			$result = $qb->executeQuery();
			foreach ($result->fetchAll(\PDO::FETCH_COLUMN) as $id) {
				$ids[(string)$id] = true;
			}
			$result->closeCursor();
		}
		return array_map('strval', array_keys($ids));
	}

	/**
	 * @param string[] $known result of knownAccounts()
	 * @return string[] ids that no longer exist as accounts
	 */
	public function findOrphans(array $known): array {
		return array_values(array_filter($known, fn (string $uid) => !$this->userManager->userExists($uid)));
	}

	public function purge(string $uid): void {
		$this->posts->purgeUser($uid);
	}
}
