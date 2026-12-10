<!--
  - SPDX-FileCopyrightText: 2026 Town Square contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup>
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { onMounted, reactive } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationSettings from '@nextcloud/vue/components/NcAppNavigationSettings'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcContent from '@nextcloud/vue/components/NcContent'
import AccountGroupIcon from 'vue-material-design-icons/AccountGroupOutline.vue'
import AccountIcon from 'vue-material-design-icons/AccountOutline.vue'
import HomeIcon from 'vue-material-design-icons/HomeOutline.vue'
import { errorMessage, savePreferences } from './api.js'
import { currentUser, preferences } from './state.js'
import { startUnreadUpdates, unread } from './unread.js'

onMounted(startUnreadUpdates)

const prefs = reactive({ ...preferences })

/**
 * Save one switch. If the server refuses, put the switch back so it shows the truth.
 *
 * @param {'notifyPosts'|'notifyComments'} key which setting
 * @param {boolean} value the new value
 */
async function setPreference(key, value) {
	const previous = prefs[key]
	prefs[key] = value
	try {
		Object.assign(prefs, await savePreferences({ [key]: value }))
	} catch (error) {
		prefs[key] = previous
		showError(errorMessage(error))
	}
}
</script>

<template>
	<NcContent app-name="townsquare">
		<NcAppNavigation :aria-label="t('townsquare', 'Town Square')">
			<template #list>
				<NcAppNavigationItem
					:name="t('townsquare', 'Home')"
					:to="{ name: 'feed' }"
					:counter-number="unread.posts"
					counter-type="highlighted"
					exact>
					<template #icon>
						<HomeIcon :size="20" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem
					:name="t('townsquare', 'People')"
					:to="{ name: 'people' }">
					<template #icon>
						<AccountGroupIcon :size="20" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem
					:name="t('townsquare', 'My profile')"
					:to="{ name: 'profile', params: { uid: currentUser.uid } }"
					:counter-number="unread.comments"
					counter-type="highlighted">
					<template #icon>
						<AccountIcon :size="20" />
					</template>
				</NcAppNavigationItem>
			</template>
			<template #footer>
				<NcAppNavigationSettings :name="t('townsquare', 'Notifications')">
					<NcCheckboxRadioSwitch
						type="switch"
						:model-value="prefs.notifyPosts"
						@update:model-value="setPreference('notifyPosts', $event)">
						{{ t('townsquare', 'New posts from people I follow') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						type="switch"
						:model-value="prefs.notifyComments"
						@update:model-value="setPreference('notifyComments', $event)">
						{{ t('townsquare', 'Comments on my posts') }}
					</NcCheckboxRadioSwitch>
				</NcAppNavigationSettings>
			</template>
		</NcAppNavigation>

		<NcAppContent>
			<RouterView :key="$route.fullPath" />
		</NcAppContent>
	</NcContent>
</template>
