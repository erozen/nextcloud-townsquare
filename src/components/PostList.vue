<!--
  - SPDX-FileCopyrightText: 2026 Town Square contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { errorMessage } from '../api.js'
import { currentUser } from '../state.js'
import PostCard from './PostCard.vue'

const props = defineProps({
	/** Fetches one page: (before?: number) => Promise<{ posts, next }>. */
	loader: { type: Function, required: true },
	/**
	 * Show a "you have read everything below" line above the first post with this id or lower,
	 * when there are posts from other people above it.
	 */
	readMarker: { type: Number, default: 0 },
})

const emit = defineEmits(['loaded'])

const posts = ref([])
const next = ref(null)
const loading = ref(false)
const loaded = ref(false)
const failed = ref('')

async function load(reset = false) {
	if (loading.value) {
		return
	}
	loading.value = true
	failed.value = ''
	try {
		const page = await props.loader(reset ? undefined : next.value ?? undefined)
		posts.value = reset ? page.posts : posts.value.concat(page.posts)
		next.value = page.next
		loaded.value = true
		emit('loaded', { posts: posts.value, reset })
	} catch (error) {
		failed.value = errorMessage(error)
	} finally {
		loading.value = false
	}
}

function prepend(post) {
	posts.value.unshift(post)
}

function remove(id) {
	posts.value = posts.value.filter((post) => post.id !== id)
}

/** Index of the first post that has been read, when there is something new above it. */
const markerIndex = computed(() => {
	if (!props.readMarker) {
		return -1
	}
	const index = posts.value.findIndex((post) => post.id <= props.readMarker)
	if (index <= 0) {
		return -1
	}
	return posts.value.slice(0, index).some((post) => post.author.uid !== currentUser.uid) ? index : -1
})

// Older posts load by themselves as the end of the list comes into view.
const sentinel = ref(null)
let observer = null

function watchEnd() {
	observer?.disconnect()
	if (sentinel.value && 'IntersectionObserver' in window) {
		observer = new IntersectionObserver((entries) => {
			if (entries.some((entry) => entry.isIntersecting) && next.value && !failed.value) {
				load(false)
			}
		}, { rootMargin: '600px 0px' })
		observer.observe(sentinel.value)
	}
}

onMounted(() => load(true))
onBeforeUnmount(() => observer?.disconnect())

// The element appears and disappears with the list. A page that is still short after loading
// (a tall screen) leaves the end in view, so the observer is renewed after every page.
watch([sentinel, () => posts.value.length], () => requestAnimationFrame(watchEnd), { flush: 'post' })

defineExpose({ prepend, reload: () => load(true) })
</script>

<template>
	<div class="ts-post-list">
		<NcLoadingIcon v-if="loading && !loaded" :size="40" class="ts-post-list__loading" />
		<NcNoteCard v-else-if="failed && !loaded" type="error">
			{{ failed }}
			<NcButton variant="secondary" @click="load(true)">
				{{ t('townsquare', 'Try again') }}
			</NcButton>
		</NcNoteCard>

		<template v-else>
			<template v-for="(post, index) in posts" :key="post.id">
				<div v-if="index === markerIndex" class="ts-post-list__marker" role="separator">
					<span>{{ t('townsquare', 'You have read everything below') }}</span>
				</div>
				<PostCard :post="post" @deleted="remove" />
			</template>

			<slot v-if="loaded && posts.length === 0" name="empty" />

			<div v-if="next" ref="sentinel" class="ts-post-list__more">
				<NcLoadingIcon v-if="loading" :size="28" />
				<NcButton v-else-if="failed" variant="secondary" @click="load(false)">
					{{ t('townsquare', 'Try again') }}
				</NcButton>
			</div>
			<p v-else-if="loaded && posts.length > 0" class="ts-post-list__end">
				{{ t('townsquare', 'That is everything') }}
			</p>
			<NcNoteCard v-if="failed" type="error">
				{{ failed }}
			</NcNoteCard>
		</template>
	</div>
</template>

<style scoped lang="scss">
.ts-post-list {
	&__loading {
		margin: 40px auto;
	}

	&__more {
		display: flex;
		justify-content: center;
		min-height: 60px;
		padding: 16px;
	}

	&__end {
		padding: 24px 16px;
		text-align: center;
		color: var(--color-text-maxcontrast);
	}

	&__marker {
		display: flex;
		align-items: center;
		gap: 12px;
		padding: 8px 16px;
		color: var(--color-primary-element);
		font-size: 0.9em;
		font-weight: bold;

		&::before,
		&::after {
			content: '';
			flex: 1;
			border-top: 2px solid var(--color-primary-element);
		}
	}
}
</style>
