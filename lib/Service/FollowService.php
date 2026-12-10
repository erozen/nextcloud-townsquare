<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TownSquare\Service;

use OCA\TownSquare\Db\Follow;
use OCA\TownSquare\Db\FollowMapper;
use OCA\TownSquare\Db\GroupFollow;
use OCA\TownSquare\Db\GroupFollowMapper;
use OCA\TownSquare\Exception\NotFoundException;
use OCA\TownSquare\Exception\ValidationException;
use OCP\DB\Exception as DbException;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUserManager;

class FollowService {
	public function __construct(
		private FollowMapper $mapper,
		private GroupFollowMapper $groupFollows,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private SettingsService $settings,
	) {
	}

	/**
	 * @throws ValidationException
	 * @throws NotFoundException
	 */
	public function follow(string $follower, string $followee): void {
		if ($follower === $followee) {
			throw new ValidationException('You cannot follow yourself.');
		}
		if (!$this->userManager->userExists($followee)) {
			throw new NotFoundException('User not found');
		}

		$existing = $this->mapper->findPair($follower, $followee);
		if ($existing !== null) {
			// Re-follow someone the person had previously opted out of.
			if ($existing->getHidden() === 1) {
				$existing->setHidden(0);
				$this->mapper->update($existing);
			}
			return;
		}

		$this->insert($follower, $followee, Follow::SOURCE_MANUAL);
	}

	public function unfollow(string $follower, string $followee): void {
		$existing = $this->mapper->findPair($follower, $followee);
		if ($existing === null || $existing->getHidden() === 1) {
			return;
		}

		if ($existing->getSource() === Follow::SOURCE_GROUP) {
			// Keep the row so the next group sync does not quietly follow them again.
			$existing->setHidden(1);
			$this->mapper->update($existing);
		} else {
			$this->mapper->delete($existing);
		}
	}

	/** @return string[] */
	public function followingIds(string $uid): array {
		return $this->mapper->followingIds($uid);
	}

	/** @return string[] */
	public function followerIds(string $uid): array {
		return $this->mapper->followerIds($uid);
	}

	public function purgeUser(string $uid): void {
		$this->mapper->deleteForUser($uid);
		$this->groupFollows->deleteForUser($uid);
	}

	/**
	 * The groups this person belongs to, and whether they follow each one.
	 *
	 * Only the person's own groups are listed, so the names of other groups are not exposed.
	 * A group an admin has set up for auto-follow counts as followed until the person opts out.
	 *
	 * @return list<array{id: string, displayName: string, members: int, following: bool, auto: bool}>
	 */
	public function groupsFor(string $uid): array {
		$user = $this->userManager->get($uid);
		if ($user === null) {
			return [];
		}
		$auto = $this->settings->getAutoFollowGroups();
		$choices = $this->groupFollows->forUser($uid);

		$groups = [];
		foreach ($this->groupManager->getUserGroups($user) as $group) {
			$gid = $group->getGID();
			$groups[] = [
				'id' => $gid,
				'displayName' => $group->getDisplayName(),
				'members' => (int)$group->count(),
				'following' => $this->followsGroup($gid, $choices, $auto),
				'auto' => in_array($gid, $auto, true),
			];
		}
		usort($groups, fn (array $a, array $b) => strcasecmp($a['displayName'], $b['displayName']));
		return $groups;
	}

	/**
	 * Follow everyone in a group (now and whenever someone joins), or stop doing that.
	 *
	 * Stopping removes the follows that came from groups. People the person followed by hand
	 * stay followed, and so does anyone who is also in another group the person follows.
	 *
	 * @throws NotFoundException
	 */
	public function setGroupFollow(string $uid, string $gid, bool $follow): void {
		$group = $this->groupManager->get($gid);
		$user = $this->userManager->get($uid);
		// A person can only manage groups they belong to, which also keeps other groups' names private.
		if ($group === null || $user === null || !$this->groupManager->isInGroup($uid, $gid)) {
			throw new NotFoundException('Group not found');
		}

		$entry = $this->groupFollows->find($uid, $gid);
		if ($entry === null) {
			$entry = new GroupFollow();
			$entry->setUserId($uid);
			$entry->setGroupId($gid);
			$entry->setCreatedAt(time());
			$entry->setFollowing($follow ? 1 : 0);
			$this->groupFollows->insert($entry);
		} else {
			$entry->setFollowing($follow ? 1 : 0);
			$this->groupFollows->update($entry);
		}

		$members = $this->enabledMemberIds($group);
		if ($follow) {
			foreach ($members as $member) {
				if ($member !== $uid) {
					$this->followFromGroup($uid, $member);
				}
			}
			return;
		}

		// People who are in another group this person still follows stay followed.
		$keep = [];
		$auto = $this->settings->getAutoFollowGroups();
		$choices = $this->groupFollows->forUser($uid);
		foreach ($this->groupManager->getUserGroups($user) as $other) {
			if ($other->getGID() !== $gid && $this->followsGroup($other->getGID(), $choices, $auto)) {
				foreach ($this->enabledMemberIds($other) as $member) {
					$keep[$member] = true;
				}
			}
		}
		foreach ($members as $member) {
			if ($member === $uid || isset($keep[$member])) {
				continue;
			}
			$pair = $this->mapper->findPair($uid, $member);
			if ($pair !== null && $pair->getSource() === Follow::SOURCE_GROUP && $pair->getHidden() === 0) {
				$pair->setHidden(1);
				$this->mapper->update($pair);
			}
		}
	}

	/**
	 * Someone has joined a group: everybody who follows that group follows them too.
	 */
	public function memberJoined(IGroup $group, string $joiner): void {
		$gid = $group->getGID();
		$auto = in_array($gid, $this->settings->getAutoFollowGroups(), true);
		if ($auto) {
			$this->syncGroup($group);
		}
		foreach ($this->groupFollows->forGroup($gid) as $uid => $following) {
			if ($following && $uid !== $joiner && $this->groupManager->isInGroup($uid, $gid)) {
				$this->followFromGroup($uid, $joiner);
			}
		}
	}

	/** A deleted group leaves nothing behind. */
	public function groupDeleted(string $gid): void {
		$this->groupFollows->deleteForGroup($gid);
	}

	/**
	 * @param array<string, bool> $choices
	 * @param string[] $auto
	 */
	private function followsGroup(string $gid, array $choices, array $auto): bool {
		return $choices[$gid] ?? in_array($gid, $auto, true);
	}

	/** Follow from a group action. Brings back a follow the person had removed from a group. */
	private function followFromGroup(string $follower, string $followee): void {
		$existing = $this->mapper->findPair($follower, $followee);
		if ($existing === null) {
			$this->insert($follower, $followee, Follow::SOURCE_GROUP);
		} elseif ($existing->getHidden() === 1) {
			$existing->setHidden(0);
			$this->mapper->update($existing);
		}
	}

	/** @return string[] */
	private function enabledMemberIds(IGroup $group): array {
		$ids = [];
		foreach ($group->searchUsers('') as $user) {
			if ($user->isEnabled()) {
				$ids[] = $user->getUID();
			}
		}
		return $ids;
	}

	/**
	 * Make every member of every configured group follow every other member.
	 * Follows a person has removed themselves are left alone.
	 *
	 * @return int number of follows created
	 */
	public function syncAllGroups(): int {
		$created = 0;
		foreach ($this->settings->getAutoFollowGroups() as $gid) {
			$group = $this->groupManager->get($gid);
			if ($group !== null) {
				$created += $this->syncGroup($group);
			}
		}
		return $created;
	}

	/**
	 * @return int number of follows created
	 */
	public function syncGroup(IGroup $group): int {
		$uids = [];
		foreach ($group->searchUsers('') as $user) {
			if ($user->isEnabled()) {
				$uids[] = $user->getUID();
			}
		}
		if (count($uids) < 2) {
			return 0;
		}

		$existing = $this->mapper->existingPairs($uids);
		$optedOut = array_filter($this->groupFollows->forGroup($group->getGID()), fn (bool $following) => !$following);
		$created = 0;
		foreach ($uids as $follower) {
			if (isset($optedOut[$follower])) {
				continue; // chose not to follow this group
			}
			foreach ($uids as $followee) {
				if ($follower === $followee || isset($existing[$follower . "\0" . $followee])) {
					continue;
				}
				if ($this->insert($follower, $followee, Follow::SOURCE_GROUP)) {
					$created++;
				}
			}
		}
		return $created;
	}

	/**
	 * @return bool false if the pair already existed (a concurrent request won the race)
	 */
	private function insert(string $follower, string $followee, int $source): bool {
		$follow = new Follow();
		$follow->setFollowerId($follower);
		$follow->setFolloweeId($followee);
		$follow->setSource($source);
		$follow->setHidden(0);
		$follow->setCreatedAt(time());
		try {
			$this->mapper->insert($follow);
			return true;
		} catch (DbException $e) {
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return false;
			}
			throw $e;
		}
	}
}
