<!--
  - SPDX-FileCopyrightText: 2026 Town Square contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup>
import { n, t } from '@nextcloud/l10n'
import { showError } from '@nextcloud/dialogs'
import { reactive, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcRichText from '@nextcloud/vue/components/NcRichText'
import CommentIcon from 'vue-material-design-icons/CommentOutline.vue'
import DeleteIcon from 'vue-material-design-icons/DeleteOutline.vue'
import HeartIcon from 'vue-material-design-icons/Heart.vue'
import HeartOutlineIcon from 'vue-material-design-icons/HeartOutline.vue'
import { deletePost, errorMessage, likePost, unlikePost } from '../api.js'
import ImageGrid from './ImageGrid.vue'

const props = defineProps({
	/** The post as returned by the API. */
	post: { type: Object, required: true },
	/** On the post's own page the comment link is not needed. */
	detail: { type: Boolean, default: false },
})

const emit = defineEmits(['deleted'])

// Likes update immediately; the server's answer then replaces the guess.
const state = reactive({
	likeCount: props.post.likeCount,
	likedByMe: props.post.likedByMe,
	commentCount: props.post.commentCount,
})
watch(() => props.post, (post) => {
	state.likeCount = post.likeCount
	state.likedByMe = post.likedByMe
	state.commentCount = post.commentCount
})

const liking = ref(false)
const confirmDelete = ref(false)

async function toggleLike() {
	if (liking.value) {
		return
	}
	liking.value = true
	const wasLiked = state.likedByMe
	state.likedByMe = !wasLiked
	state.likeCount += wasLiked ? -1 : 1
	try {
		const result = wasLiked ? await unlikePost(props.post.id) : await likePost(props.post.id)
		state.likeCount = result.likeCount
		state.likedByMe = result.likedByMe
	} catch (error) {
		state.likedByMe = wasLiked
		state.likeCount += wasLiked ? 1 : -1
		showError(errorMessage(error))
	} finally {
		liking.value = false
	}
}

async function remove() {
	try {
		await deletePost(props.post.id)
		emit('deleted', props.post.id)
	} catch (error) {
		showError(errorMessage(error))
	}
}

const deleteButtons = [
	{ label: t('townsquare', 'Cancel'), callback: () => {} },
	{ label: t('townsquare', 'Delete'), type: 'error', callback: remove },
]
</script>

<template>
	<article class="ts-post">
		<header class="ts-post__header">
			<!-- Separate links: a link inside a link is invalid HTML and made the name and the time hard to tell apart. -->
			<div class="ts-post__author">
				<RouterLink :to="{ name: 'profile', params: { uid: post.author.uid } }" :aria-label="post.author.displayName">
					<NcAvatar :user="post.author.uid" :display-name="post.author.displayName" :size="44" :disable-menu="true" :hide-status="true" />
				</RouterLink>
				<span class="ts-post__names">
					<RouterLink :to="{ name: 'profile', params: { uid: post.author.uid } }" class="ts-post__name">
						<strong>{{ post.author.displayName }}</strong>
					</RouterLink>
					<RouterLink :to="{ name: 'post', params: { id: post.id } }" class="ts-post__time">
						<NcDateTime :timestamp="post.createdAt * 1000" relative-time="short" />
					</RouterLink>
				</span>
			</div>

			<NcActions v-if="post.canDelete" :force-menu="true">
				<NcActionButton @click="confirmDelete = true">
					<template #icon>
						<DeleteIcon :size="20" />
					</template>
					{{ t('townsquare', 'Delete post') }}
				</NcActionButton>
			</NcActions>
		</header>

		<div v-if="post.body" class="ts-post__body">
			<NcRichText :text="post.body" :autolink="true" :use-markdown="false" />
		</div>

		<ImageGrid v-if="post.images.length" :images="post.images" />

		<footer class="ts-post__footer">
			<NcButton
				variant="tertiary"
				:aria-pressed="state.likedByMe"
				:aria-label="state.likedByMe ? t('townsquare', 'Remove like') : t('townsquare', 'Like')"
				@click="toggleLike">
				<template #icon>
					<HeartIcon v-if="state.likedByMe" :size="20" class="ts-post__liked" />
					<HeartOutlineIcon v-else :size="20" />
				</template>
				{{ state.likeCount }}
			</NcButton>

			<!-- NcButton's own "to" does not find the router in this app and renders a dead button, so the link is made here. -->
			<RouterLink
				v-if="!detail"
				v-slot="{ href, navigate }"
				:to="{ name: 'post', params: { id: post.id }, query: { comment: '1' } }"
				custom>
				<NcButton
					variant="tertiary"
					:href="href"
					:aria-label="t('townsquare', 'Comments')"
					@click="navigate">
					<template #icon>
						<CommentIcon :size="20" />
					</template>
					{{ state.commentCount > 0 ? n('townsquare', '%n comment', '%n comments', state.commentCount) : t('townsquare', 'Comment') }}
					<span v-if="post.newComments" class="ts-post__new">
						{{ n('townsquare', '%n new', '%n new', post.newComments) }}
					</span>
				</NcButton>
			</RouterLink>
			<span v-else class="ts-post__count">
				<CommentIcon :size="20" />
				{{ state.commentCount }}
			</span>
		</footer>

		<NcDialog
			v-if="confirmDelete"
			:name="t('townsquare', 'Delete this post?')"
			:message="t('townsquare', 'This also removes its images, likes and comments. It cannot be undone.')"
			:buttons="deleteButtons"
			@closing="confirmDelete = false" />
	</article>
</template>

<style scoped lang="scss">
.ts-post {
	padding: 12px 16px;
	border-bottom: 1px solid var(--color-border);

	&__header {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 8px;
	}

	&__author {
		display: flex;
		align-items: center;
		gap: 10px;
		min-width: 0;
		color: inherit;
		text-decoration: none;
	}

	&__name {
		color: inherit;
		text-decoration: none;
	}

	&__names {
		display: flex;
		flex-direction: column;
		min-width: 0;
		line-height: 1.3;
	}

	&__time {
		color: var(--color-text-maxcontrast);
		font-size: 0.9em;
		text-decoration: none;

		&:hover {
			text-decoration: underline;
		}
	}

	&__body {
		margin-top: 8px;
		white-space: pre-wrap;
		overflow-wrap: anywhere;
	}

	&__footer {
		display: flex;
		align-items: center;
		gap: 4px;
		margin: 4px 0 0 -8px;
	}

	&__liked {
		color: var(--color-error);
	}

	&__new {
		margin-inline-start: 6px;
		padding: 0 8px;
		border-radius: var(--border-radius-pill);
		background: var(--color-primary-element);
		color: var(--color-primary-element-text);
		font-size: 0.85em;
		line-height: 1.6;
	}

	&__count {
		display: inline-flex;
		align-items: center;
		gap: 6px;
		padding: 0 12px;
		color: var(--color-text-maxcontrast);
	}
}
</style>
