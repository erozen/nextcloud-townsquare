// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'

const url = (path) => generateUrl('/apps/townsquare' + path)
const body = (request) => request.then((response) => response.data)
const user = (uid) => encodeURIComponent(uid)

/**
 * Turn a failed request into a message that can be shown to the person.
 *
 * @param {Error} error the error thrown by axios
 * @return {string}
 */
export function errorMessage(error) {
	return error?.response?.data?.message || t('townsquare', 'Something went wrong. Please try again.')
}

/**
 * @param {string} uid user id
 * @param {number} [size] pixel size of the avatar
 * @return {string}
 */
export function avatarUrl(uid, size = 64) {
	return generateUrl('/avatar/{uid}/{size}', { uid, size })
}

/**
 * @param {number} id image id
 * @param {number} [width] when given, ask the server for a resized version
 * @return {string}
 */
export function imageUrl(id, width = 0) {
	return url('/api/images/' + id) + (width ? '?w=' + width : '')
}

// Feed and posts
export const getFeed = (before) => body(axios.get(url('/api/feed'), { params: before ? { before } : {} }))
export const getPost = (id) => body(axios.get(url('/api/posts/' + id)))
export const deletePost = (id) => body(axios.delete(url('/api/posts/' + id)))

/**
 * @param {string} text the post text
 * @param {File[]} files images to attach
 * @param {(fraction: number) => void} [onProgress] upload progress from 0 to 1
 */
export function createPost(text, files, onProgress) {
	const form = new FormData()
	form.append('body', text)
	files.forEach((file) => form.append('images[]', file))
	return body(axios.post(url('/api/posts'), form, {
		onUploadProgress: (event) => {
			if (onProgress && event.total) {
				onProgress(event.loaded / event.total)
			}
		},
	}))
}

// Likes and comments
export const likePost = (id) => body(axios.post(url('/api/posts/' + id + '/like')))
export const unlikePost = (id) => body(axios.delete(url('/api/posts/' + id + '/like')))
export const getComments = (id) => body(axios.get(url('/api/posts/' + id + '/comments')))
export const addComment = (id, text) => body(axios.post(url('/api/posts/' + id + '/comments'), { body: text }))
export const deleteComment = (id) => body(axios.delete(url('/api/comments/' + id)))

// People
export const getPeople = () => body(axios.get(url('/api/people')))
export const getProfile = (uid) => body(axios.get(url('/api/users/' + user(uid))))
export const getUserPosts = (uid, before) => body(axios.get(url('/api/users/' + user(uid) + '/posts'), { params: before ? { before } : {} }))
export const followUser = (uid) => body(axios.post(url('/api/users/' + user(uid) + '/follow')))
export const unfollowUser = (uid) => body(axios.delete(url('/api/users/' + user(uid) + '/follow')))

// What is new
export const getUnread = () => body(axios.get(url('/api/unread')))
export const markRead = (upTo) => body(axios.post(url('/api/unread/read'), upTo))

// Groups
export const getGroups = () => body(axios.get(url('/api/groups')))
export const setGroupFollow = (group, follow) => body(axios.put(url('/api/groups/follow'), { group, follow }))

// Personal settings
export const getPreferences = () => body(axios.get(url('/api/preferences')))
export const savePreferences = (preferences) => body(axios.put(url('/api/preferences'), preferences))

// Admin
export const getAdminSettings = () => body(axios.get(url('/api/admin/settings')))
export const saveAdminSettings = (settings) => body(axios.put(url('/api/admin/settings'), settings))
export const searchGroups = (search) => body(axios.get(url('/api/admin/groups'), { params: { search } }))
export const syncGroups = () => body(axios.post(url('/api/admin/sync')))
