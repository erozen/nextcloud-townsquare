// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { loadState } from '@nextcloud/initial-state'

/** The signed-in user: { uid, displayName }. */
export const currentUser = loadState('townsquare', 'user')

/** Which notifications the signed-in user wants: { notifyPosts, notifyComments }. */
export const preferences = loadState('townsquare', 'preferences')

/** Limits set by the server: { maxImagesPerPost, maxImageMb, maxVideoMb, maxVideoSeconds, canConvertHeic, canPostVideo, maxPostLength, maxCommentLength }. */
export const config = loadState('townsquare', 'config')
