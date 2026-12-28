<!--
  - SPDX-FileCopyrightText: 2026 Town Square contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup>
import { t } from '@nextcloud/l10n'
import { showError } from '@nextcloud/dialogs'
import { computed, nextTick, onMounted, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import DeleteIcon from 'vue-material-design-icons/DeleteOutline.vue'
import { addComment, deleteComment, errorMessage, getComments } from '../api.js'
import { config, currentUser } from '../state.js'
import LinkedText from './LinkedText.vue'
import MediaGrid from './MediaGrid.vue'
import MediaPicker from './MediaPicker.vue'

const props = defineProps({
	postId: { type: Number, required: true },
	/** Put the cursor in the comment box once the comments have loaded (the person tapped "Comment"). */
	focus: { type: Boolean, default: false },
})

/** Tells the post card the new number of comments. */
const emit = defineEmits(['count'])

const comments = ref([])
const loading = ref(true)
const failed = ref('')
const draft = ref('')
const sending = ref(false)
const box = ref(null)
const attachments = ref([])
const progress = ref(0)
/** Why the comment was not sent; stays on screen until the next try. */
const failure = ref('')
const canSend = computed(() => !sending.value && (draft.value.trim() !== '' || attachments.value.length > 0))
const processing = computed(() => sending.value && attachments.value.length > 0 && progress.value >= 1)

onMounted(async () => {
	try {
		comments.value = await getComments(props.postId)
	} catch (error) {
		failed.value = errorMessage(error)
	} finally {
		loading.value = false
	}
	if (props.focus && !failed.value) {
		await nextTick()
		box.value?.focus?.()
		box.value?.$el?.scrollIntoView?.({ block: 'center' })
	}
})

async function submit() {
	const text = draft.value.trim()
	if (!canSend.value) {
		return
	}
	sending.value = true
	progress.value = 0
	failure.value = ''
	try {
		comments.value.push(await addComment(props.postId, text, attachments.value.map((a) => a.file), (fraction) => {
			progress.value = fraction
		}))
		draft.value = ''
		attachments.value = []
		emit('count', comments.value.length)
	} catch (error) {
		// Keep the text and attachments so nothing has to be retyped or picked again.
		failure.value = errorMessage(error)
	} finally {
		sending.value = false
	}
}

async function remove(comment) {
	try {
		await deleteComment(comment.id)
		comments.value = comments.value.filter((c) => c.id !== comment.id)
		emit('count', comments.value.length)
	} catch (error) {
		showError(errorMessage(error))
	}
}
</script>

<template>
	<section class="ts-comments" :aria-label="t('townsquare', 'Comments')">
		<NcLoadingIcon v-if="loading" :size="32" />
		<NcNoteCard v-else-if="failed" type="error">
			{{ failed }}
		</NcNoteCard>

		<template v-else>
			<ul v-if="comments.length" class="ts-comments__list">
				<li v-for="comment in comments" :key="comment.id" class="ts-comment">
					<NcAvatar :user="comment.author.uid" :display-name="comment.author.displayName" :size="32" :disable-menu="true" :hide-status="true" />
					<div class="ts-comment__main">
						<div class="ts-comment__meta">
							<RouterLink :to="{ name: 'profile', params: { uid: comment.author.uid } }">
								<strong>{{ comment.author.displayName }}</strong>
							</RouterLink>
							<NcDateTime :timestamp="comment.createdAt * 1000" relative-time="short" />
						</div>
						<div class="ts-comment__body">
							<LinkedText v-if="comment.body" :text="comment.body" />
						</div>
						<MediaGrid v-if="comment.media?.length" :media="comment.media" :compact="true" />
					</div>
					<NcActions v-if="comment.canDelete" :force-menu="true">
						<NcActionButton @click="remove(comment)">
							<template #icon>
								<DeleteIcon :size="20" />
							</template>
							{{ t('townsquare', 'Delete comment') }}
						</NcActionButton>
					</NcActions>
				</li>
			</ul>
			<p v-else class="ts-comments__empty">
				{{ t('townsquare', 'No comments yet. Be the first.') }}
			</p>

			<form class="ts-comments__form" @submit.prevent="submit">
				<NcAvatar :user="currentUser.uid" :display-name="currentUser.displayName" :size="32" :disable-menu="true" :hide-status="true" />
				<div class="ts-comments__input">
					<NcTextArea
						ref="box"
						v-model="draft"
						:label="t('townsquare', 'Write a comment')"
						:rows="1"
						:maxlength="config.maxCommentLength"
						:disabled="sending"
						resize="vertical"
						@keydown.ctrl.enter="submit"
						@keydown.meta.enter="submit" />
					<NcNoteCard v-if="failure" type="error" class="ts-comments__failure">
						<p>{{ t('townsquare', 'Your comment was not sent.') }} {{ failure }}</p>
						<p>{{ t('townsquare', 'Your text and attachments are still here, so you can fix the problem and try again.') }}</p>
					</NcNoteCard>
					<div class="ts-comments__actions">
						<MediaPicker v-model="attachments" :disabled="sending" :compact="true" />
						<NcButton type="submit" variant="primary" :disabled="!canSend">
							<template v-if="sending" #icon>
								<NcLoadingIcon :size="20" />
							</template>
							{{ processing ? t('townsquare', 'Processing…') : sending && attachments.length ? Math.round(progress * 100) + '%' : t('townsquare', 'Comment') }}
						</NcButton>
					</div>
				</div>
			</form>
		</template>
	</section>
</template>

<style scoped lang="scss">
.ts-comments {
	padding: 8px 16px 24px;

	&__list {
		margin: 0;
		padding: 0;
		list-style: none;
	}

	&__empty {
		color: var(--color-text-maxcontrast);
		margin: 8px 0 16px;
	}

	&__form {
		display: flex;
		gap: 10px;
		margin-top: 12px;
	}

	&__input {
		display: flex;
		flex: 1;
		flex-direction: column;
		align-items: flex-end;
		gap: 8px;
		min-width: 0;

		> :first-child {
			width: 100%;
		}
	}

	&__failure {
		width: 100%;
		margin: 0 !important;
	}

	&__actions {
		display: flex;
		align-items: flex-end;
		justify-content: space-between;
		gap: 8px;
		width: 100%;

		> :first-child {
			flex: 1;
			min-width: 0;
		}
	}
}

.ts-comment {
	display: flex;
	gap: 10px;
	padding: 8px 0;

	&__main {
		flex: 1;
		min-width: 0;
	}

	&__meta {
		display: flex;
		align-items: baseline;
		gap: 8px;
		color: var(--color-text-maxcontrast);
		font-size: 0.9em;

		a {
			color: var(--color-main-text);
			text-decoration: none;
		}
	}

	&__body {
		white-space: pre-wrap;
		overflow-wrap: anywhere;
	}
}
</style>
