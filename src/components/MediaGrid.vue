<!--
  - SPDX-FileCopyrightText: 2026 Town Square contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcModal from '@nextcloud/vue/components/NcModal'
import { mediaUrl, posterUrl } from '../api.js'

const props = defineProps({
	/** @type {import('vue').PropType<{id: number, kind: string, width: number, height: number, animated: boolean, duration: number}[]>} */
	media: { type: Array, required: true },
	/** Smaller, for comments. */
	compact: { type: Boolean, default: false },
})

// Videos play in place; photos open in the viewer. A post has at most one video.
const videos = computed(() => props.media.filter((item) => item.kind === 'video'))
const images = computed(() => props.media.filter((item) => item.kind !== 'video'))

/** The shape of a video's frame, within limits, so the page does not jump when it loads. */
function videoRatio(video) {
	if (!video.width || !video.height) {
		return '16 / 9'
	}
	return String(Math.min(Math.max(video.width / video.height, 0.6), 2))
}

const opened = ref(null)

const layout = computed(() => {
	if (images.value.length === 1) {
		return 'single'
	}
	return images.value.length === 3 ? 'three' : 'grid'
})

// A single picture keeps its own proportions (within limits) so tall photos are not cut off.
const singleRatio = computed(() => {
	const [image] = images.value
	if (!image || !image.width || !image.height) {
		return '4 / 3'
	}
	const ratio = Math.min(Math.max(image.width / image.height, 0.6), 2)
	return String(ratio)
})

const current = computed(() => (opened.value === null ? null : images.value[opened.value]))

function openAt(index) {
	opened.value = index
}

function close() {
	opened.value = null
}

function previous() {
	opened.value = (opened.value - 1 + images.value.length) % images.value.length
}

function next() {
	opened.value = (opened.value + 1) % images.value.length
}
</script>

<template>
	<div class="ts-media" :class="{ 'ts-media--compact': compact }">
		<video
			v-for="video in videos"
			:key="video.id"
			class="ts-media__video"
			:style="{ aspectRatio: videoRatio(video) }"
			:src="mediaUrl(video.id)"
			:poster="video.poster ? posterUrl(video.id) : undefined"
			:aria-label="t('townsquare', 'Video')"
			controls
			playsinline
			preload="none" />

		<div v-if="images.length" class="ts-images" :class="`ts-images--${layout}`" :style="layout === 'single' ? { aspectRatio: singleRatio } : null">
		<button
			v-for="(image, index) in images"
			:key="image.id"
			type="button"
			class="ts-images__item"
			:aria-label="t('townsquare', 'View image {index} of {count}', { index: index + 1, count: images.length })"
			@click="openAt(index)">
			<img
				:src="mediaUrl(image.id, layout === 'single' ? 1200 : 600)"
				:width="image.width"
				:height="image.height"
				alt=""
				loading="lazy">
		</button>

		<NcModal
			v-if="current"
			size="full"
			:has-previous="images.length > 1"
			:has-next="images.length > 1"
			:close-on-click-outside="true"
			@previous="previous"
			@next="next"
			@close="close">
			<div class="ts-lightbox">
				<img :src="mediaUrl(current.id)" :alt="t('townsquare', 'Full size image')">
			</div>
		</NcModal>
		</div>
	</div>
</template>

<style scoped lang="scss">
.ts-media {
	margin-top: 8px;

	&__video {
		display: block;
		width: 100%;
		max-height: 560px;
		margin-bottom: 4px;
		border-radius: var(--border-radius-large);
		background: #000;
	}

	&--compact &__video {
		max-width: 360px;
	}

	&--compact .ts-images {
		max-width: 360px;
	}
}

.ts-images {
	display: grid;
	gap: 4px;
	border-radius: var(--border-radius-large);
	overflow: hidden;

	&--single {
		grid-template-columns: 1fr;
		max-height: 560px;
	}

	&--grid {
		grid-template-columns: 1fr 1fr;
		grid-auto-rows: 1fr;
	}

	&--three {
		grid-template-columns: 1fr 1fr;

		.ts-images__item:first-child {
			grid-column: span 2;
			aspect-ratio: 2 / 1;
		}
	}

	&__item {
		display: block;
		padding: 0;
		margin: 0;
		border: 0;
		background: var(--color-background-dark);
		cursor: zoom-in;
		overflow: hidden;
		min-height: 0;
		aspect-ratio: 1;

		img {
			display: block;
			width: 100%;
			height: 100%;
			object-fit: cover;
		}
	}

	&--single &__item {
		aspect-ratio: auto;
	}
}

.ts-lightbox {
	display: flex;
	align-items: center;
	justify-content: center;
	width: 100%;
	height: 100%;

	img {
		max-width: 100%;
		max-height: 100%;
		object-fit: contain;
	}
}
</style>
