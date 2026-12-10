// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { reactive, watchEffect } from 'vue'
import { getUnread, markRead } from './api.js'

/**
 * What is new for the signed-in person. Shared by the sidebar, the feed and the profile page.
 *
 * posts: new posts from people they follow, comments: new comments on their own posts.
 * seen*: how far they have read. latest*: the newest ids that exist.
 */
export const unread = reactive({
	posts: 0,
	comments: 0,
	seenPostId: 0,
	seenCommentId: 0,
	latestPostId: 0,
	latestCommentId: 0,
})

const POLL_MS = 60_000

function apply(data) {
	Object.assign(unread, data)
}

/** Ask the server again. Never throws: a missed update is not worth an error message. */
export async function refreshUnread() {
	try {
		apply(await getUnread())
	} catch {
		// keep what we have
	}
}

/**
 * @param {number} upTo mark posts up to this id as read
 */
export async function markPostsRead(upTo) {
	if (!upTo || upTo <= unread.seenPostId) {
		return
	}
	try {
		apply(await markRead({ posts: upTo }))
	} catch {
		// try again on the next refresh
	}
}

/**
 * @param {number} upTo mark comments on the person's own posts up to this id as read
 */
export async function markCommentsRead(upTo) {
	if (!upTo || upTo <= unread.seenCommentId) {
		return
	}
	try {
		apply(await markRead({ comments: upTo }))
	} catch {
		// try again on the next refresh
	}
}

/**
 * Run something once the page is actually on screen, so a post is not counted as read
 * while the app sits in a background tab.
 *
 * @param {() => void} action what to do
 */
export function whenVisible(action) {
	if (document.visibilityState === 'visible') {
		action()
		return
	}
	const handler = () => {
		if (document.visibilityState === 'visible') {
			document.removeEventListener('visibilitychange', handler)
			action()
		}
	}
	document.addEventListener('visibilitychange', handler)
}

/**
 * Keep the counts fresh while the page is open, and show the total on the home screen icon
 * when the app is installed (browsers that support it ignore this otherwise).
 */
export function startUnreadUpdates() {
	refreshUnread()
	setInterval(() => {
		if (document.visibilityState === 'visible') {
			refreshUnread()
		}
	}, POLL_MS)
	document.addEventListener('visibilitychange', () => {
		if (document.visibilityState === 'visible') {
			refreshUnread()
		}
	})

	watchEffect(() => {
		const total = unread.posts + unread.comments
		try {
			if (total > 0) {
				navigator.setAppBadge?.(total)?.catch(() => {})
			} else {
				navigator.clearAppBadge?.()?.catch(() => {})
			}
		} catch {
			// not supported here
		}
	})
}
