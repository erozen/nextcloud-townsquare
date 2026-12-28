<!--
  - SPDX-FileCopyrightText: 2026 Town Square contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  The "add photos or a video" button, the previews of what has been picked, and the warning shown
  when a file could not be attached. Shared by the post form and the comment form.

  The parent owns the list (v-model) and empties it after sending.
-->

<script setup>
import { t, n } from '@nextcloud/l10n'
import { onBeforeUnmount, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import CloseIcon from 'vue-material-design-icons/Close.vue'
import ImageIcon from 'vue-material-design-icons/ImagePlusOutline.vue'
import PlayIcon from 'vue-material-design-icons/PlayCircleOutline.vue'
import { config } from '../state.js'

const props = defineProps({
	/** @type {import('vue').PropType<{file: File, kind: string, preview: string, broken: boolean, convert: boolean}[]>} */
	modelValue: { type: Array, required: true },
	disabled: { type: Boolean, default: false },
	/** Smaller previews, for the comment form. */
	compact: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])

const picker = ref(null)

/** Files that could not be attached, each as a full sentence. Stays until dismissed or the next pick. */
const refused = ref([])

const IMAGE_TYPES = { jpg: 'image/jpeg', jpeg: 'image/jpeg', jpe: 'image/jpeg', jfif: 'image/jpeg', png: 'image/png', webp: 'image/webp', gif: 'image/gif' }
const CONVERTED_TYPES = { heic: 'image/heic', heif: 'image/heif', avif: 'image/avif' }
const VIDEO_TYPES = { mp4: 'video/mp4', m4v: 'video/mp4', mov: 'video/quicktime', webm: 'video/webm', '3gp': 'video/3gpp' }

/**
 * Some phone browsers hand over a file with no type at all, or an odd one, so the ending of the
 * name settles it. The server looks at the file's real content anyway; this only decides whether
 * to offer it and which preview to show.
 *
 * @param {File} file the picked file
 * @return {{kind: 'image'|'video', type: string, convert: boolean}|null}
 */
function classify(file) {
	const declared = (file.type || '').toLowerCase()
	const ending = (file.name.split('.').pop() || '').toLowerCase()

	if (/^image\/(jpeg|png|webp|gif)$/.test(declared)) {
		return { kind: 'image', type: declared, convert: false }
	}
	if (/^image\/(heic|heif|heic-sequence|heif-sequence|avif)$/.test(declared) || ending in CONVERTED_TYPES) {
		return { kind: 'image', type: CONVERTED_TYPES[ending] ?? declared, convert: true }
	}
	if (/^video\/(mp4|quicktime|webm|3gpp)$/.test(declared)) {
		return { kind: 'video', type: declared, convert: false }
	}
	if (declared === '' || declared === 'application/octet-stream' || /^image\/(jpg|pjpeg)$/.test(declared)) {
		if (ending in IMAGE_TYPES) {
			return { kind: 'image', type: IMAGE_TYPES[ending], convert: false }
		}
		if (ending in VIDEO_TYPES) {
			return { kind: 'video', type: VIDEO_TYPES[ending], convert: false }
		}
	}
	return null
}

/**
 * The length of a video, read in the browser so a too-long clip is caught before it is uploaded.
 * Resolves to null where the browser cannot read the file (the server checks it again anyway).
 *
 * @param {string} source an object URL of the video
 * @return {Promise<number|null>} seconds
 */
function videoLength(source) {
	return new Promise((resolve) => {
		const video = document.createElement('video')
		const done = (value) => {
			video.removeAttribute('src')
			video.load()
			resolve(value)
		}
		const timer = setTimeout(() => done(null), 4000)
		video.preload = 'metadata'
		video.muted = true
		video.onloadedmetadata = () => {
			clearTimeout(timer)
			done(Number.isFinite(video.duration) ? video.duration : null)
		}
		video.onerror = () => {
			clearTimeout(timer)
			done(null)
		}
		video.src = source
	})
}

/**
 * @param {string} name the file's name
 * @param {string} reason why it was not attached
 * @return {string}
 */
function notAttached(name, reason) {
	return t('townsquare', '“{name}” was not attached: {reason}', { name, reason })
}

async function addFiles(event) {
	const input = event.target
	const chosen = Array.from(input.files ?? [])
	const problems = []
	const added = [...props.modelValue]

	for (const file of chosen) {
		const found = classify(file)

		if (added.length >= config.maxImagesPerPost) {
			problems.push(notAttached(file.name, n('townsquare', 'a post can have at most %n attachment.', 'a post can have at most %n attachments.', config.maxImagesPerPost)))
			continue
		}
		if (found === null) {
			problems.push(notAttached(file.name, t('townsquare', 'this is not a photo or video type that can be posted (JPEG, PNG, WebP, GIF, HEIC, MP4, MOV or WebM).')))
			continue
		}
		if (found.convert && !config.canConvertHeic) {
			problems.push(notAttached(file.name, t('townsquare', 'this server cannot convert HEIC or AVIF photos. Choose a JPEG, or set the camera to "Most compatible".')))
			continue
		}
		if (found.kind === 'video') {
			if (!config.canPostVideo) {
				problems.push(notAttached(file.name, t('townsquare', 'this server is not set up for videos.')))
				continue
			}
			if (added.some((a) => a.kind === 'video')) {
				problems.push(notAttached(file.name, t('townsquare', 'a post can have only one video.')))
				continue
			}
			if (file.size > config.maxVideoMb * 1024 * 1024) {
				problems.push(notAttached(file.name, t('townsquare', 'the video is larger than {size} MB.', { size: config.maxVideoMb })))
				continue
			}
		} else if (file.size > config.maxImageMb * 1024 * 1024) {
			problems.push(notAttached(file.name, t('townsquare', 'the photo is larger than {size} MB.', { size: config.maxImageMb })))
			continue
		}

		// Re-wrap files that arrived without a proper type so the upload carries one.
		const accepted = file.type === found.type ? file : new File([file], file.name, { type: found.type, lastModified: file.lastModified })
		const preview = URL.createObjectURL(accepted)

		if (found.kind === 'video') {
			const seconds = await videoLength(preview)
			if (seconds !== null && seconds > config.maxVideoSeconds + 0.5) {
				URL.revokeObjectURL(preview)
				problems.push(notAttached(file.name, t('townsquare', 'the video is {seconds} seconds long and the longest allowed is {max}.', { seconds: Math.round(seconds), max: config.maxVideoSeconds })))
				continue
			}
		}
		added.push({ file: accepted, kind: found.kind, preview, broken: false, convert: found.convert })
	}

	refused.value = problems
	emit('update:modelValue', added)
	// Pick the same file again later. Cleared after this turn of the event loop: some mobile
	// browsers invalidate the picked files the moment the field is emptied.
	setTimeout(() => { input.value = '' }, 0)
}

function remove(index) {
	const next = [...props.modelValue]
	next.splice(index, 1)
	emit('update:modelValue', next)
}

// Free the preview of anything that left the list, whoever removed it.
watch(() => props.modelValue, (now, before) => {
	for (const old of before ?? []) {
		if (!now.includes(old)) {
			URL.revokeObjectURL(old.preview)
		}
	}
})
onBeforeUnmount(() => props.modelValue.forEach((attachment) => URL.revokeObjectURL(attachment.preview)))
</script>

<template>
	<div class="ts-picker" :class="{ 'ts-picker--compact': compact }">
		<ul v-if="modelValue.length" class="ts-picker__previews">
			<li v-for="(attachment, index) in modelValue" :key="attachment.preview">
				<video v-if="attachment.kind === 'video' && !attachment.broken" :src="attachment.preview + '#t=0.1'" preload="metadata" muted playsinline @error="attachment.broken = true" />
				<img v-else-if="attachment.kind === 'image' && !attachment.broken && !attachment.convert" :src="attachment.preview" :alt="attachment.file.name" @error="attachment.broken = true">
				<span v-else class="ts-picker__chip">
					<PlayIcon v-if="attachment.kind === 'video'" :size="24" />
					<span class="ts-picker__name">{{ attachment.file.name }}</span>
					<small v-if="attachment.convert">{{ t('townsquare', 'Converted to JPEG when you post') }}</small>
				</span>
				<PlayIcon v-if="attachment.kind === 'video' && !attachment.broken" class="ts-picker__play" :size="28" />
				<NcButton
					class="ts-picker__remove"
					variant="secondary"
					size="small"
					:aria-label="t('townsquare', 'Remove {name}', { name: attachment.file.name })"
					:disabled="disabled"
					@click="remove(index)">
					<template #icon>
						<CloseIcon :size="16" />
					</template>
				</NcButton>
			</li>
		</ul>

		<NcNoteCard v-if="refused.length" type="warning" class="ts-picker__warning">
			<p v-for="line in refused" :key="line">
				{{ line }}
			</p>
			<p>
				<strong>{{ refused.length === 1
					? t('townsquare', 'It has not been attached. If you post now, it will not be included.')
					: t('townsquare', 'None of these have been attached. If you post now, they will not be included.') }}</strong>
			</p>
			<NcButton variant="tertiary" size="small" @click="refused = []">
				{{ t('townsquare', 'Dismiss') }}
			</NcButton>
		</NcNoteCard>

		<input
			ref="picker"
			class="ts-picker__file"
			type="file"
			accept="image/*,video/*,.jpg,.jpeg,.png,.webp,.gif,.heic,.heif,.avif,.mp4,.m4v,.mov,.webm,.3gp"
			multiple
			tabindex="-1"
			@change="addFiles">
		<NcButton
			variant="tertiary"
			:disabled="disabled || modelValue.length >= config.maxImagesPerPost"
			@click="picker.click()">
			<template #icon>
				<ImageIcon :size="20" />
			</template>
			{{ config.canPostVideo ? t('townsquare', 'Add photos or video') : t('townsquare', 'Add photos') }}
		</NcButton>
	</div>
</template>

<style scoped lang="scss">
.ts-picker {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 4px;

	// Hidden without display:none, which some mobile browsers do not open the picker for.
	&__file {
		position: absolute;
		width: 1px;
		height: 1px;
		opacity: 0;
		overflow: hidden;
		pointer-events: none;
	}

	&__previews {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(96px, 1fr));
		gap: 8px;
		width: 100%;
		margin: 8px 0;
		padding: 0;
		list-style: none;

		li {
			position: relative;
			aspect-ratio: 1;
		}

		img,
		video {
			display: block;
			width: 100%;
			height: 100%;
			object-fit: cover;
			border-radius: var(--border-radius-large);
		}
	}

	&--compact &__previews {
		grid-template-columns: repeat(auto-fill, minmax(64px, 1fr));
	}

	&__play {
		position: absolute;
		inset: 0;
		margin: auto;
		color: #fff;
		filter: drop-shadow(0 0 3px rgba(0, 0, 0, 0.7));
		pointer-events: none;
	}

	&__chip {
		display: flex;
		flex-direction: column;
		align-items: center;
		justify-content: center;
		gap: 2px;
		width: 100%;
		height: 100%;
		padding: 4px;
		overflow: hidden;
		border-radius: var(--border-radius-large);
		background: var(--color-background-dark);
		font-size: 0.8em;
		text-align: center;
	}

	&__name {
		max-width: 100%;
		overflow: hidden;
		word-break: break-all;
	}

	&__remove {
		position: absolute !important;
		top: 4px;
		right: 4px;
	}

	&__warning {
		width: 100%;
		margin: 4px 0 !important;

		p {
			margin: 0 0 4px;
		}
	}
}
</style>
