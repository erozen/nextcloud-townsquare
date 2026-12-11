<!--
  - SPDX-FileCopyrightText: 2026 Town Square contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup>
import { t } from '@nextcloud/l10n'
import { onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import ArrowLeftIcon from 'vue-material-design-icons/ArrowLeft.vue'
import { errorMessage, getPost } from '../api.js'
import CommentList from '../components/CommentList.vue'
import PostCard from '../components/PostCard.vue'

const props = defineProps({
	id: { type: String, required: true },
})

const router = useRouter()
const route = useRoute()
const post = ref(null)
const loading = ref(true)
const failed = ref('')

onMounted(async () => {
	try {
		post.value = await getPost(props.id)
	} catch (error) {
		failed.value = errorMessage(error)
	} finally {
		loading.value = false
	}
})

function back() {
	// Go back to wherever the person came from, or home when they opened the link directly.
	if (window.history.length > 1) {
		router.back()
	} else {
		router.push({ name: 'feed' })
	}
}

function updateCount(count) {
	post.value = { ...post.value, commentCount: count }
}
</script>

<template>
	<div class="ts-page">
		<header class="ts-page__header">
			<NcButton variant="tertiary" :aria-label="t('townsquare', 'Back')" @click="back">
				<template #icon>
					<ArrowLeftIcon :size="20" />
				</template>
			</NcButton>
			<h2>{{ t('townsquare', 'Post') }}</h2>
		</header>

		<NcLoadingIcon v-if="loading" :size="40" class="ts-page__loading" />
		<NcEmptyContent
			v-else-if="failed"
			:name="t('townsquare', 'Post not found')"
			:description="failed">
			<template #action>
				<RouterLink v-slot="{ href, navigate }" :to="{ name: 'feed' }" custom>
					<NcButton variant="primary" :href="href" @click="navigate">
						{{ t('townsquare', 'Back to home') }}
					</NcButton>
				</RouterLink>
			</template>
		</NcEmptyContent>
		<template v-else>
			<PostCard :post="post" :detail="true" @deleted="router.push({ name: 'feed' })" />
			<CommentList :post-id="post.id" :focus="route.query.comment === '1'" @count="updateCount" />
		</template>
	</div>
</template>
