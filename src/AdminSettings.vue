<!--
  - SPDX-FileCopyrightText: 2026 Town Square contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup>
import { t, n } from '@nextcloud/l10n'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { errorMessage, getAdminSettings, saveAdminSettings, searchGroups, syncGroups } from './api.js'

const loading = ref(true)
const saving = ref(false)
const syncing = ref(false)
const failed = ref('')

/** Groups chosen for auto-follow, as { id, displayName } objects. */
const selectedGroups = ref([])
const groupOptions = ref([])
const maxImagesPerPost = ref('10')
const maxImageMb = ref('50')
const maxVideoMb = ref('300')
const maxVideoSeconds = ref('30')
/** What this server can do with media, as reported by the server. */
const capabilities = ref(null)

onMounted(async () => {
	try {
		const settings = await getAdminSettings()
		selectedGroups.value = settings.groups
		maxImagesPerPost.value = String(settings.maxImagesPerPost)
		maxImageMb.value = String(settings.maxImageMb)
		maxVideoMb.value = String(settings.maxVideoMb)
		maxVideoSeconds.value = String(settings.maxVideoSeconds)
		capabilities.value = settings.capabilities
		await findGroups('')
	} catch (error) {
		failed.value = errorMessage(error)
	} finally {
		loading.value = false
	}
})

async function findGroups(query) {
	try {
		groupOptions.value = await searchGroups(query)
	} catch (error) {
		showError(errorMessage(error))
	}
}

async function save() {
	saving.value = true
	try {
		const result = await saveAdminSettings({
			autoFollowGroups: selectedGroups.value.map((group) => group.id),
			maxImagesPerPost: parseInt(maxImagesPerPost.value, 10),
			maxImageMb: parseInt(maxImageMb.value, 10),
			maxVideoMb: parseInt(maxVideoMb.value, 10),
			maxVideoSeconds: parseInt(maxVideoSeconds.value, 10),
		})
		showSuccess(result.followsCreated
			? n('townsquare', 'Saved. %n new follow was created.', 'Saved. %n new follows were created.', result.followsCreated)
			: t('townsquare', 'Saved'))
	} catch (error) {
		showError(errorMessage(error))
	} finally {
		saving.value = false
	}
}

async function syncNow() {
	syncing.value = true
	try {
		const { followsCreated } = await syncGroups()
		showSuccess(n('townsquare', '%n new follow was created.', '%n new follows were created.', followsCreated))
	} catch (error) {
		showError(errorMessage(error))
	} finally {
		syncing.value = false
	}
}
</script>

<template>
	<NcSettingsSection
		:name="t('townsquare', 'Town Square')"
		:description="t('townsquare', 'A small social feed for the people on this server.')">
		<NcLoadingIcon v-if="loading" :size="32" />
		<NcNoteCard v-else-if="failed" type="error">
			{{ failed }}
		</NcNoteCard>

		<form v-else class="ts-admin" @submit.prevent="save">
			<h3>{{ t('townsquare', 'Auto-follow groups') }}</h3>
			<p class="ts-admin__hint">
				{{ t('townsquare', 'Members of these groups automatically follow each other, including people who join later. Anyone can still unfollow, and that choice is kept.') }}
			</p>
			<NcSelect
				v-model="selectedGroups"
				class="ts-admin__groups"
				:input-label="t('townsquare', 'Groups')"
				:options="groupOptions"
				label="displayName"
				track-by="id"
				:multiple="true"
				:filterable="false"
				@search="findGroups" />

			<h3>{{ t('townsquare', 'Photos and videos') }}</h3>
			<div class="ts-admin__row">
				<NcTextField
					v-model="maxImagesPerPost"
					type="number"
					min="1"
					max="20"
					:label="t('townsquare', 'Most attachments in one post or comment')" />
				<NcTextField
					v-model="maxImageMb"
					type="number"
					min="1"
					max="200"
					:label="t('townsquare', 'Largest photo upload (MB)')" />
			</div>
			<div class="ts-admin__row">
				<NcTextField
					v-model="maxVideoMb"
					type="number"
					min="5"
					max="2000"
					:label="t('townsquare', 'Largest video upload (MB)')" />
				<NcTextField
					v-model="maxVideoSeconds"
					type="number"
					min="5"
					max="120"
					:label="t('townsquare', 'Longest video (seconds)')" />
			</div>
			<p class="ts-admin__hint">
				{{ t('townsquare', 'Photos are shrunk and converted to JPEG after upload, so the limit above is for what is sent, not what is stored. Videos are converted to MP4 (H.264). Everything is stored in a "Town Square" folder in the author\'s own files and counts towards their quota.') }}
			</p>

			<div v-if="capabilities" class="ts-admin__status">
				<NcNoteCard :type="capabilities.heic.ok ? 'success' : 'warning'">
					{{ capabilities.heic.ok
						? t('townsquare', 'HEIC and AVIF photos can be converted (using {tool}).', { tool: capabilities.heic.via })
						: t('townsquare', 'HEIC and AVIF photos cannot be converted on this server, so they are not offered. Install the PHP Imagick extension with HEIF support, ImageMagick, or libheif-examples (heif-convert).') }}
				</NcNoteCard>
				<NcNoteCard :type="capabilities.video.ok ? 'success' : 'warning'">
					{{ capabilities.video.ok
						? t('townsquare', 'Videos can be processed ({version}).', { version: capabilities.video.version || 'ffmpeg' })
						: t('townsquare', 'Videos are switched off: ffmpeg and ffprobe (with H.264 support) were not found on this server.') }}
				</NcNoteCard>
				<NcNoteCard type="info">
					{{ t('townsquare', 'PHP currently allows uploads of {file} and requests of {post}. Larger files are refused by PHP before Town Square sees them, so raise upload_max_filesize and post_max_size to at least your video limit.', { file: capabilities.php.uploadMaxFilesize, post: capabilities.php.postMaxSize }) }}
				</NcNoteCard>
			</div>

			<div class="ts-admin__buttons">
				<NcButton type="submit" variant="primary" :disabled="saving">
					<template v-if="saving" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ t('townsquare', 'Save') }}
				</NcButton>
				<NcButton variant="secondary" :disabled="syncing" @click="syncNow">
					<template v-if="syncing" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ t('townsquare', 'Apply auto-follow now') }}
				</NcButton>
			</div>
		</form>
	</NcSettingsSection>
</template>

<style scoped lang="scss">
.ts-admin {
	max-width: 600px;

	h3 {
		margin: 24px 0 4px;
	}

	&__hint {
		margin: 0 0 8px;
		color: var(--color-text-maxcontrast);
	}

	&__groups {
		width: 100%;
	}

	&__status {
		margin-top: 12px;
	}

	&__row {
		margin-bottom: 12px;

		display: flex;
		flex-wrap: wrap;
		gap: 12px;

		> * {
			flex: 1 1 200px;
		}
	}

	&__buttons {
		display: flex;
		flex-wrap: wrap;
		gap: 8px;
		margin-top: 24px;
	}
}
</style>
