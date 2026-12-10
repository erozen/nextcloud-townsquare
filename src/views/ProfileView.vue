<!--
  - SPDX-FileCopyrightText: 2026 Town Square contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup>
import { t } from '@nextcloud/l10n'
import { showError } from '@nextcloud/dialogs'
import { onMounted, ref } from 'vue'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { errorMessage, followUser, getProfile, getUserPosts, unfollowUser } from '../api.js'
import PostList from '../components/PostList.vue'
import { currentUser } from '../state.js'
import { markCommentsRead, refreshUnread, unread, whenVisible } from '../unread.js'

const props = defineProps({
	uid: { type: String, required: true },
})

/**
 * Opening your own profile is how you catch up on comments: each post shows how many are new,
 * and they count as read once the page has been shown.
 */
async function onPostsLoaded() {
	if (props.uid !== currentUser.uid) {
		return
	}
	await refreshUnread()
	whenVisible(() => markCommentsRead(unread.latestCommentId))
}

const profile = ref(null)
const loading = ref(true)
const failed = ref('')
const busy = ref(false)

onMounted(async () => {
	try {
		profile.value = await getProfile(props.uid)
	} catch (error) {
		failed.value = errorMessage(error)
	} finally {
		loading.value = false
	}
})

async function toggleFollow() {
	busy.value = true
	try {
		if (profile.value.following) {
			await unfollowUser(props.uid)
			profile.value.following = false
			profile.value.followerCount--
		} else {
			await followUser(props.uid)
			profile.value.following = true
			profile.value.followerCount++
		}
	} catch (error) {
		showError(errorMessage(error))
	} finally {
		busy.value = false
	}
}
</script>

<template>
	<div class="ts-page">
		<NcLoadingIcon v-if="loading" :size="40" class="ts-page__loading" />
		<NcEmptyContent v-else-if="failed" :name="t('townsquare', 'Profile not found')" :description="failed" />

		<template v-else>
			<header class="ts-profile">
				<NcAvatar :user="profile.uid" :display-name="profile.displayName" :size="80" :disable-menu="true" :hide-status="true" />
				<div class="ts-profile__info">
					<h2>{{ profile.displayName }}</h2>
					<p class="ts-profile__meta">
						@{{ profile.uid }}
						<span v-if="profile.followsYou && !profile.isMe" class="ts-profile__badge">
							{{ t('townsquare', 'Follows you') }}
						</span>
					</p>
					<ul class="ts-profile__counts">
						<li><strong>{{ profile.postCount }}</strong> {{ t('townsquare', 'posts') }}</li>
						<li><strong>{{ profile.followerCount }}</strong> {{ t('townsquare', 'followers') }}</li>
						<li><strong>{{ profile.followingCount }}</strong> {{ t('townsquare', 'following') }}</li>
					</ul>
				</div>
				<NcButton
					v-if="!profile.isMe"
					:variant="profile.following ? 'secondary' : 'primary'"
					:disabled="busy"
					@click="toggleFollow">
					{{ profile.following ? t('townsquare', 'Unfollow') : t('townsquare', 'Follow') }}
				</NcButton>
			</header>

			<PostList :loader="(before) => getUserPosts(uid, before)" @loaded="onPostsLoaded">
				<template #empty>
					<NcEmptyContent :name="t('townsquare', 'No posts yet')" />
				</template>
			</PostList>
		</template>
	</div>
</template>

<style scoped lang="scss">
.ts-profile {
	display: flex;
	align-items: center;
	gap: 16px;
	padding: 24px 16px;
	border-bottom: 1px solid var(--color-border);

	&__info {
		flex: 1;
		min-width: 0;

		h2 {
			margin: 0;
			overflow-wrap: anywhere;
		}
	}

	&__meta {
		margin: 2px 0 8px;
		color: var(--color-text-maxcontrast);
	}

	&__badge {
		margin-left: 8px;
		padding: 1px 8px;
		border-radius: var(--border-radius-pill);
		background: var(--color-background-dark);
		font-size: 0.85em;
	}

	&__counts {
		display: flex;
		flex-wrap: wrap;
		gap: 4px 16px;
		margin: 0;
		padding: 0;
		list-style: none;
	}
}
</style>
