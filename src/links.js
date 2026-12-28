// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

const CANDIDATE = /(?:https?:\/\/|www\.)[^\s<>"]+/gi

/** Punctuation that ends a sentence rather than an address. */
const TRAILING = /[.,;:!?'*_~]$/

const PAIRS = { ')': '(', ']': '[', '}': '{' }

/**
 * Cut the end of a match that belongs to the sentence around the address, not to the address:
 * full stops and commas, and a closing bracket that has no opening bracket inside the address.
 *
 * @param {string} candidate what the pattern matched
 * @return {string} the address
 */
function trim(candidate) {
	let url = candidate
	for (;;) {
		const last = url.slice(-1)
		if (TRAILING.test(url)) {
			url = url.slice(0, -1)
		} else if (last in PAIRS && count(url, last) > count(url, PAIRS[last])) {
			url = url.slice(0, -1)
		} else {
			return url
		}
	}
}

function count(text, character) {
	return text.split(character).length - 1
}

/**
 * @param {string} candidate an address as typed
 * @return {string|null} an http(s) address that is safe to link to, or null
 */
function safeHref(candidate) {
	const full = /^www\./i.test(candidate) ? 'https://' + candidate : candidate
	try {
		const url = new URL(full)
		if ((url.protocol !== 'http:' && url.protocol !== 'https:') || !url.hostname.includes('.') || url.username || url.password) {
			return null
		}
		return url.href
	} catch {
		return null
	}
}

/**
 * Split text into plain pieces and web addresses.
 *
 * @param {string} text the text
 * @return {{text: string, href?: string}[]}
 */
export function splitLinks(text) {
	const parts = []
	let last = 0
	for (const match of text.matchAll(CANDIDATE)) {
		const typed = trim(match[0])
		const href = safeHref(typed)
		if (href === null) {
			continue
		}
		if (match.index > last) {
			parts.push({ text: text.slice(last, match.index) })
		}
		parts.push({ text: typed, href })
		last = match.index + typed.length
	}
	if (last < text.length) {
		parts.push({ text: text.slice(last) })
	}
	return parts
}
