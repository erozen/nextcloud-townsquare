<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

return [
	'routes' => [
		// Single page app shell
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
		['name' => 'page#manifest', 'url' => '/manifest.webmanifest', 'verb' => 'GET'],

		// Feed and posts
		['name' => 'post#feed', 'url' => '/api/feed', 'verb' => 'GET'],
		['name' => 'post#create', 'url' => '/api/posts', 'verb' => 'POST'],
		['name' => 'post#show', 'url' => '/api/posts/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\d+']],
		['name' => 'post#destroy', 'url' => '/api/posts/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\d+']],

		// Likes
		['name' => 'post#like', 'url' => '/api/posts/{id}/like', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
		['name' => 'post#unlike', 'url' => '/api/posts/{id}/like', 'verb' => 'DELETE', 'requirements' => ['id' => '\d+']],

		// Comments
		['name' => 'post#comments', 'url' => '/api/posts/{id}/comments', 'verb' => 'GET', 'requirements' => ['id' => '\d+']],
		['name' => 'post#addComment', 'url' => '/api/posts/{id}/comments', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
		['name' => 'post#deleteComment', 'url' => '/api/comments/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\d+']],

		// People and following
		['name' => 'user#people', 'url' => '/api/people', 'verb' => 'GET'],
		['name' => 'user#show', 'url' => '/api/users/{uid}', 'verb' => 'GET'],
		['name' => 'user#posts', 'url' => '/api/users/{uid}/posts', 'verb' => 'GET'],
		['name' => 'user#followers', 'url' => '/api/users/{uid}/followers', 'verb' => 'GET'],
		['name' => 'user#following', 'url' => '/api/users/{uid}/following', 'verb' => 'GET'],
		['name' => 'user#follow', 'url' => '/api/users/{uid}/follow', 'verb' => 'POST'],
		['name' => 'user#unfollow', 'url' => '/api/users/{uid}/follow', 'verb' => 'DELETE'],

		// Personal settings
		['name' => 'user#preferences', 'url' => '/api/preferences', 'verb' => 'GET'],
		['name' => 'user#setPreferences', 'url' => '/api/preferences', 'verb' => 'PUT'],

		// What is new
		['name' => 'unread#counts', 'url' => '/api/unread', 'verb' => 'GET'],
		['name' => 'unread#markRead', 'url' => '/api/unread/read', 'verb' => 'POST'],

		// Groups
		['name' => 'group#index', 'url' => '/api/groups', 'verb' => 'GET'],
		['name' => 'group#follow', 'url' => '/api/groups/follow', 'verb' => 'PUT'],

		// Photos, animations and videos. /api/images/{id} is the old address and keeps working.
		['name' => 'media#show', 'url' => '/api/media/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\d+']],
		['name' => 'media#showLegacy', 'url' => '/api/images/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\d+']],

		// Admin
		['name' => 'admin#getSettings', 'url' => '/api/admin/settings', 'verb' => 'GET'],
		['name' => 'admin#setSettings', 'url' => '/api/admin/settings', 'verb' => 'PUT'],
		['name' => 'admin#searchGroups', 'url' => '/api/admin/groups', 'verb' => 'GET'],
		['name' => 'admin#sync', 'url' => '/api/admin/sync', 'verb' => 'POST'],
	],
];
