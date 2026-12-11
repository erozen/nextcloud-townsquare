<!--
  - SPDX-FileCopyrightText: 2026 Town Square contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup>
import { t } from '@nextcloud/l10n'
import { onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import AccountGroupIcon from 'vue-material-design-icons/AccountGroupOutline.vue'
import RefreshIcon from 'vue-material-design-icons/Refresh.vue'
import { getFeed } from '../api.js'
import Composer from '../components/Composer.vue'
import PostList from '../components/PostList.vue'
import { markPostsRead, refreshUnread, unread, whenVisible } from '../unread.js'

const list = ref(null)

// How far the person had read when they opened the feed. It stays fixed for this visit, so
// the "you have read everything below" line keeps its place while the unread count resets.
const readMarker = ref(0)
const ready = ref(false)

onMounted(async () => {
	await refreshUnread()
	readMarker.value = unread.seenPostId
	ready.value = true
})

/** The newest post on screen counts as read once the person can actually see it. */
function onLoaded({ posts }) {
	const newest = posts.reduce((max, post) => Math.max(max, post.id), 0)
	whenVisible(() => markPostsRead(newest))
}

function onPosted(post) {
	list.value?.prepend(post)
}
</script>

<template>
	<div class="ts-page">
		<header class="ts-page__header">
			<h2>{{ t('townsquare', 'Home') }}</h2>
			<NcButton variant="tertiary" :aria-label="t('townsquare', 'Refresh')" @click="list?.reload()">
				<template #icon>
					<RefreshIcon :size="20" />
				</template>
			</NcButton>
		</header>

		<Composer @posted="onPosted" />

		<PostList
			v-if="ready"
			ref="list"
			:loader="getFeed"
			:read-marker="readMarker"
			@loaded="onLoaded">
			<template #empty>
				<NcEmptyContent
					:name="t('townsquare', 'Nothing here yet')"
					:description="t('townsquare', 'Posts from you and the people you follow show up here, newest first. Follow some people to fill your feed.')">
					<template #icon>
						<AccountGroupIcon />
					</template>
					<template #action>
						<RouterLink v-slot="{ href, navigate }" :to="{ name: 'people' }" custom>
							<NcButton variant="primary" :href="href" @click="navigate">
								{{ t('townsquare', 'Find people') }}
							</NcButton>
						</RouterLink>
					</template>
				</NcEmptyContent>
			</template>
		</PostList>
	</div>
</template>
