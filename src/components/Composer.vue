<!--
  - SPDX-FileCopyrightText: 2026 Town Square contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup>
import { t, n } from '@nextcloud/l10n'
import { showError } from '@nextcloud/dialogs'
import { computed, onBeforeUnmount, ref } from 'vue'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import CloseIcon from 'vue-material-design-icons/Close.vue'
import ImageIcon from 'vue-material-design-icons/ImagePlusOutline.vue'
import { createPost, errorMessage } from '../api.js'
import { config, currentUser } from '../state.js'

const emit = defineEmits(['posted'])

const text = ref('')
/** @type {import('vue').Ref<{file: File, preview: string}[]>} */
const attachments = ref([])
const sending = ref(false)
const progress = ref(0)
const picker = ref(null)

const canPost = computed(() => !sending.value && (text.value.trim() !== '' || attachments.value.length > 0))
const remaining = computed(() => config.maxPostLength - text.value.length)

/** Why the last picked files were not added. Shown in the form so it does not vanish like a pop-up. */
const problem = ref('')

const TYPES = { jpg: 'image/jpeg', jpeg: 'image/jpeg', jpe: 'image/jpeg', jfif: 'image/jpeg', png: 'image/png', webp: 'image/webp', gif: 'image/gif' }

/**
 * Some phone browsers hand over a photo with no type at all, or with a variant such as
 * "image/jpg" or "image/pjpeg". The file name's ending settles those cases.
 *
 * @param {File} file the picked file
 * @return {string|null} the image type, or null when it is not one we accept
 */
function imageType(file) {
	const declared = (file.type || '').toLowerCase()
	if (/^image\/(jpeg|png|webp|gif)$/.test(declared)) {
		return declared
	}
	if (declared === '' || declared === 'application/octet-stream' || /^image\/(jpg|pjpeg)$/.test(declared)) {
		return TYPES[(file.name.split('.').pop() || '').toLowerCase()] ?? null
	}
	return null
}

function addFiles(event) {
	const input = event.target
	const chosen = Array.from(input.files ?? [])
	const refused = []

	for (const file of chosen) {
		const type = imageType(file)
		if (attachments.value.length >= config.maxImagesPerPost) {
			refused.push(n('townsquare', 'You can add up to %n image.', 'You can add up to %n images.', config.maxImagesPerPost))
			break
		}
		if (type === null) {
			refused.push(/\.(heic|heif)$/i.test(file.name) || /heic|heif/i.test(file.type)
				? t('townsquare', '{name} is a HEIC photo, which is not supported. Choose a JPEG, or set the camera to "Most compatible".', { name: file.name })
				: t('townsquare', '{name} is not a JPEG, PNG, WebP or GIF image.', { name: file.name }))
			continue
		}
		if (file.size > config.maxImageMb * 1024 * 1024) {
			refused.push(t('townsquare', '{name} is larger than {size} MB.', { name: file.name, size: config.maxImageMb }))
			continue
		}
		// Re-wrap files that arrived without a proper type so the upload carries one.
		const accepted = file.type === type ? file : new File([file], file.name, { type, lastModified: file.lastModified })
		attachments.value.push({ file: accepted, preview: URL.createObjectURL(accepted), broken: false })
	}

	problem.value = refused.join(' ')
	// Pick the same file again later. Cleared after this turn of the event loop: some mobile
	// browsers invalidate the picked files the moment the field is emptied.
	setTimeout(() => { input.value = '' }, 0)
}

function removeAttachment(index) {
	URL.revokeObjectURL(attachments.value[index].preview)
	attachments.value.splice(index, 1)
}

function clear() {
	attachments.value.forEach((attachment) => URL.revokeObjectURL(attachment.preview))
	attachments.value = []
	text.value = ''
	progress.value = 0
	problem.value = ''
}

async function submit() {
	if (!canPost.value) {
		return
	}
	sending.value = true
	progress.value = 0
	try {
		const post = await createPost(text.value, attachments.value.map((a) => a.file), (fraction) => {
			progress.value = fraction
		})
		clear()
		emit('posted', post)
	} catch (error) {
		// Keep the text and pictures so nothing has to be retyped.
		showError(errorMessage(error))
	} finally {
		sending.value = false
	}
}

onBeforeUnmount(() => attachments.value.forEach((attachment) => URL.revokeObjectURL(attachment.preview)))
</script>

<template>
	<form class="ts-composer" @submit.prevent="submit">
		<NcAvatar :user="currentUser.uid" :display-name="currentUser.displayName" :size="44" :disable-menu="true" :hide-status="true" />

		<div class="ts-composer__main">
			<NcTextArea
				v-model="text"
				:label="t('townsquare', 'What is on your mind?')"
				:rows="2"
				:maxlength="config.maxPostLength"
				:disabled="sending"
				resize="vertical"
				@keydown.ctrl.enter="submit"
				@keydown.meta.enter="submit" />

			<ul v-if="attachments.length" class="ts-composer__previews">
				<li v-for="(attachment, index) in attachments" :key="attachment.preview">
					<img v-if="!attachment.broken" :src="attachment.preview" :alt="attachment.file.name" @error="attachment.broken = true">
					<span v-else class="ts-composer__filename">{{ attachment.file.name }}</span>
					<NcButton
						class="ts-composer__remove"
						variant="secondary"
						size="small"
						:aria-label="t('townsquare', 'Remove image')"
						:disabled="sending"
						@click="removeAttachment(index)">
						<template #icon>
							<CloseIcon :size="16" />
						</template>
					</NcButton>
				</li>
			</ul>

			<p v-if="problem" class="ts-composer__problem" role="alert">
				{{ problem }}
			</p>

			<div class="ts-composer__actions">
				<input
					ref="picker"
					class="ts-composer__file"
					type="file"
					accept="image/*,.jpg,.jpeg,.png,.webp,.gif"
					multiple
					tabindex="-1"
					@change="addFiles">
				<NcButton
					variant="tertiary"
					:disabled="sending || attachments.length >= config.maxImagesPerPost"
					@click="picker.click()">
					<template #icon>
						<ImageIcon :size="20" />
					</template>
					{{ t('townsquare', 'Add images') }}
				</NcButton>

				<span v-if="remaining < 200" class="ts-composer__remaining" :class="{ 'ts-composer__remaining--low': remaining < 20 }">
					{{ remaining }}
				</span>

				<NcButton type="submit" variant="primary" :disabled="!canPost">
					<template v-if="sending" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ sending && attachments.length ? Math.round(progress * 100) + '%' : t('townsquare', 'Post') }}
				</NcButton>
			</div>
		</div>
	</form>
</template>

<style scoped lang="scss">
.ts-composer {
	display: flex;
	gap: 12px;
	padding: 16px;
	border-bottom: 1px solid var(--color-border);

	&__main {
		flex: 1;
		min-width: 0;
	}

	// Hidden without display:none, which some mobile browsers do not open the picker for.
	&__file {
		position: absolute;
		width: 1px;
		height: 1px;
		opacity: 0;
		overflow: hidden;
		pointer-events: none;
	}

	&__problem {
		margin: 4px 0 0;
		color: var(--color-error-text);
		font-size: 0.9em;
	}

	&__filename {
		display: flex;
		align-items: center;
		justify-content: center;
		width: 100%;
		height: 100%;
		padding: 4px;
		overflow: hidden;
		border-radius: var(--border-radius-large);
		background: var(--color-background-dark);
		font-size: 0.8em;
		word-break: break-all;
		text-align: center;
	}

	&__previews {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(96px, 1fr));
		gap: 8px;
		margin: 8px 0;
		padding: 0;
		list-style: none;

		li {
			position: relative;
			aspect-ratio: 1;
		}

		img {
			display: block;
			width: 100%;
			height: 100%;
			object-fit: cover;
			border-radius: var(--border-radius-large);
		}
	}

	&__remove {
		position: absolute !important;
		top: 4px;
		right: 4px;
	}

	&__actions {
		display: flex;
		align-items: center;
		justify-content: flex-end;
		gap: 8px;
		margin-top: 8px;

		> :first-child {
			margin-right: auto;
		}
	}

	&__remaining {
		color: var(--color-text-maxcontrast);

		&--low {
			color: var(--color-error-text);
		}
	}
}
</style>
