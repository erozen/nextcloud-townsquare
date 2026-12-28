<!--
  - SPDX-FileCopyrightText: 2026 Town Square contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import { createPost, errorMessage } from '../api.js'
import { config, currentUser } from '../state.js'
import MediaPicker from './MediaPicker.vue'

const emit = defineEmits(['posted'])

const text = ref('')
/** @type {import('vue').Ref<{file: File, kind: string, preview: string}[]>} */
const attachments = ref([])
const sending = ref(false)
const progress = ref(0)
/** Why the post was not sent. Stays on screen (unlike a pop-up) until the next try. */
const failure = ref('')

const canPost = computed(() => !sending.value && (text.value.trim() !== '' || attachments.value.length > 0))
const remaining = computed(() => config.maxPostLength - text.value.length)
const hasVideo = computed(() => attachments.value.some((a) => a.kind === 'video'))
// Once the upload is finished the server is still working: it converts photos and re-encodes video.
const processing = computed(() => sending.value && attachments.value.length > 0 && progress.value >= 1)

function clear() {
	attachments.value = []
	text.value = ''
	progress.value = 0
	failure.value = ''
}

async function submit() {
	if (!canPost.value) {
		return
	}
	sending.value = true
	progress.value = 0
	failure.value = ''
	try {
		const post = await createPost(text.value, attachments.value.map((a) => a.file), (fraction) => {
			progress.value = fraction
		})
		clear()
		emit('posted', post)
	} catch (error) {
		// Keep the text and attachments so nothing has to be retyped or picked again.
		failure.value = errorMessage(error)
	} finally {
		sending.value = false
	}
}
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

			<NcNoteCard v-if="failure" type="error">
				<p>{{ t('townsquare', 'Your post was not sent.') }} {{ failure }}</p>
				<p>{{ t('townsquare', 'Your text and attachments are still here, so you can fix the problem and try again.') }}</p>
			</NcNoteCard>

			<p v-if="processing" class="ts-composer__note">
				{{ hasVideo ? t('townsquare', 'Uploaded. Preparing your video, which can take a minute…') : t('townsquare', 'Uploaded. Preparing your photos…') }}
			</p>

			<div class="ts-composer__actions">
				<MediaPicker v-model="attachments" :disabled="sending" />

				<span v-if="remaining < 200" class="ts-composer__remaining" :class="{ 'ts-composer__remaining--low': remaining < 20 }">
					{{ remaining }}
				</span>

				<NcButton type="submit" variant="primary" :disabled="!canPost">
					<template v-if="sending" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ processing ? t('townsquare', 'Processing…') : sending && attachments.length ? Math.round(progress * 100) + '%' : t('townsquare', 'Post') }}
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

	&__note {
		margin: 4px 0 0;
		color: var(--color-text-maxcontrast);
		font-size: 0.9em;
	}

	&__actions {
		display: flex;
		align-items: flex-end;
		justify-content: flex-end;
		gap: 8px;
		margin-top: 8px;

		> :first-child {
			margin-right: auto;
			flex: 1;
			min-width: 0;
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
