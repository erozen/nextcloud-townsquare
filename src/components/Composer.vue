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

function addFiles(event) {
	const chosen = Array.from(event.target.files ?? [])
	// Allow picking the same file again later.
	event.target.value = ''

	for (const file of chosen) {
		if (attachments.value.length >= config.maxImagesPerPost) {
			showError(n('townsquare', 'You can add up to %n image.', 'You can add up to %n images.', config.maxImagesPerPost))
			break
		}
		if (!/^image\/(jpeg|png|webp|gif)$/.test(file.type)) {
			showError(t('townsquare', '{name} is not a JPEG, PNG, WebP or GIF image.', { name: file.name }))
			continue
		}
		if (file.size > config.maxImageMb * 1024 * 1024) {
			showError(t('townsquare', '{name} is larger than {size} MB.', { name: file.name, size: config.maxImageMb }))
			continue
		}
		attachments.value.push({ file, preview: URL.createObjectURL(file) })
	}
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
					<img :src="attachment.preview" alt="">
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

			<div class="ts-composer__actions">
				<input
					ref="picker"
					class="ts-composer__file"
					type="file"
					accept="image/jpeg,image/png,image/webp,image/gif"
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

	&__file {
		display: none;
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
