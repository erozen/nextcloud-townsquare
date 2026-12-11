<?php

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Checks who gets a notification, with a stand-in for the Notifications app (so it does not
 * need that app installed). Run from the command line against the test instance:
 *
 *   cd /path/to/nextcloud && php /path/to/townsquare/tests/notification_probe.php /path/to/nextcloud
 *
 * Needs the accounts alice, bob, carol and dave. Leaves nothing behind.
 */

use OCA\TownSquare\Notification\Notifier;
use OCA\TownSquare\Service\FollowService;
use OCA\TownSquare\Service\InteractionService;
use OCA\TownSquare\Service\NotificationPreferences;
use OCA\TownSquare\Service\PostService;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\IApp;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Server;

$root = $argv[1] ?? null;
if ($root === null || !is_file("$root/lib/base.php")) {
	fwrite(STDERR, "Usage: php tests/notification_probe.php /path/to/nextcloud\n");
	exit(2);
}
define('OC_CONSOLE', 1);
chdir($root);
require_once "$root/lib/base.php";
\OC_App::loadApps();

final class RecordingApp implements IApp {
	/** @var list<INotification> */
	public static array $sent = [];
	public static array $processed = [];

	public function notify(INotification $notification): void {
		self::$sent[] = $notification;
	}

	public function markProcessed(INotification $notification): void {
		self::$processed[] = $notification->getObjectType() . ':' . $notification->getObjectId();
	}

	public function getCount(INotification $notification): int {
		return 0;
	}
}

$failures = 0;
function check(bool $ok, string $what): void {
	global $failures;
	echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
	if (!$ok) {
		$failures++;
	}
}
/** @return list<string> */
function recipients(string $subject): array {
	$out = [];
	foreach (RecordingApp::$sent as $n) {
		if ($n->getSubject() === $subject) {
			$out[] = $n->getUser();
		}
	}
	sort($out);
	return $out;
}

Server::get(IManager::class)->registerApp(RecordingApp::class);
$posts = Server::get(PostService::class);
$follows = Server::get(FollowService::class);
$interactions = Server::get(InteractionService::class);
$prefs = Server::get(NotificationPreferences::class);
$notifier = Server::get(Notifier::class);

// bob and carol follow alice; dave does not.
$follows->follow('bob', 'alice');
$follows->follow('carol', 'alice');
$postId = 0;
try {
	echo "== new posts\n";
	RecordingApp::$sent = [];
	$post = $posts->create('alice', 'probe post', []);
	$postId = $post['id'];
	check(recipients('new_post') === ['bob', 'carol'], 'followers are notified, other people and the author are not');

	$prefs->save('carol', false, null);
	RecordingApp::$sent = [];
	$other = $posts->create('alice', 'second probe post', []);
	check(recipients('new_post') === ['bob'], 'a follower who switched post notifications off is skipped');
	$posts->delete($other['id'], 'alice');

	echo "== comments\n";
	RecordingApp::$sent = [];
	$interactions->addComment($postId, 'bob', 'nice');
	check(recipients('new_comment') === ['alice'], 'the author is notified of a comment');
	check(RecordingApp::$sent[0]->getObjectId() === (string)$postId && RecordingApp::$sent[0]->getSubjectParameters() === ['actor' => 'bob'], 'it points at the post and names the commenter');

	RecordingApp::$sent = [];
	$interactions->addComment($postId, 'alice', 'thanks');
	check(recipients('new_comment') === [], 'nobody is notified of their own comment on their own post');

	$prefs->save('alice', null, false);
	RecordingApp::$sent = [];
	$interactions->addComment($postId, 'bob', 'again');
	check(recipients('new_comment') === [], 'comment notifications can be switched off');
	check($prefs->all('alice') === ['notifyPosts' => true, 'notifyComments' => false], 'switching one off leaves the other on');

	echo "== likes and follows do not notify\n";
	RecordingApp::$sent = [];
	$interactions->like($postId, 'bob');
	$follows->follow('dave', 'alice');
	check(RecordingApp::$sent === [], 'neither a like nor a new follower sends anything');
	$follows->unfollow('dave', 'alice');

	echo "== text and links\n";
	$prefs->save('alice', null, true);
	RecordingApp::$sent = [];
	$interactions->addComment($postId, 'bob', 'text check');
	$prepared = $notifier->prepare(RecordingApp::$sent[0], 'en');
	check(strtolower($prepared->getParsedSubject()) === 'bob commented on your post', 'comment text: ' . $prepared->getParsedSubject());
	check(str_ends_with($prepared->getLink(), '/index.php/apps/townsquare/#/post/' . $postId), 'link opens the post: ' . $prepared->getLink());
	RecordingApp::$sent = [];
	$prefs->save('carol', true, null);
	$third = $posts->create('alice', 'third probe post', []);
	$text = $notifier->prepare(RecordingApp::$sent[0], 'en')->getParsedSubject();
	check(strtolower($text) === 'alice posted something new', 'new post text: ' . $text);
	$posts->delete($third['id'], 'alice');

	echo "== deleting a post\n";
	RecordingApp::$processed = [];
	RecordingApp::$sent = [];
	$interactions->addComment($postId, 'bob', 'last');
	$kept = RecordingApp::$sent[0];
	$deletedId = $postId;
	$posts->delete($postId, 'alice');
	$postId = 0;
	check(in_array('post:' . $deletedId, RecordingApp::$processed, true), 'its notifications are withdrawn');
	try {
		$notifier->prepare($kept, 'en');
		check(false, 'a notification for a deleted post is dropped');
	} catch (AlreadyProcessedException) {
		check(true, 'a notification for a deleted post is dropped');
	}
} finally {
	if ($postId) {
		$posts->delete($postId, 'alice');
	}
	$follows->unfollow('bob', 'alice');
	$follows->unfollow('carol', 'alice');
	foreach (['alice', 'carol'] as $uid) {
		$prefs->save($uid, true, true);
	}
}

echo "\n" . ($failures === 0 ? 'all passed' : "$failures failed") . "\n";
exit($failures === 0 ? 0 : 1);
