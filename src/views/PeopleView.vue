<!--
  - SPDX-FileCopyrightText: 2026 Town Square contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup>
import { n, t } from '@nextcloud/l10n'
import { showError } from '@nextcloud/dialogs'
import { computed, onMounted, ref } from 'vue'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { errorMessage, followUser, getGroups, getPeople, setGroupFollow, unfollowUser } from '../api.js'

const people = ref([])
const groups = ref([])
const groupBusy = ref(new Set())
const loading = ref(true)
const failed = ref('')
const search = ref('')
const busy = ref(new Set())

onMounted(async () => {
	try {
		;[people.value, groups.value] = await Promise.all([getPeople(), getGroups()])
	} catch (error) {
		failed.value = errorMessage(error)
	} finally {
		loading.value = false
	}
})

const visible = computed(() => {
	const needle = search.value.trim().toLowerCase()
	if (!needle) {
		return people.value
	}
	return people.value.filter((p) => p.displayName.toLowerCase().includes(needle) || p.uid.toLowerCase().includes(needle))
})

/**
 * Follow or stop following everyone in a group. The people list is read again afterwards
 * because many follow buttons change at once.
 *
 * @param {{id: string, following: boolean}} group the group
 * @param {boolean} follow the new choice
 */
async function toggleGroup(group, follow) {
	groupBusy.value.add(group.id)
	try {
		groups.value = await setGroupFollow(group.id, follow)
		people.value = await getPeople()
	} catch (error) {
		showError(errorMessage(error))
	} finally {
		groupBusy.value.delete(group.id)
	}
}

async function toggle(person) {
	busy.value.add(person.uid)
	try {
		if (person.following) {
			await unfollowUser(person.uid)
			person.following = false
		} else {
			await followUser(person.uid)
			person.following = true
		}
	} catch (error) {
		showError(errorMessage(error))
	} finally {
		busy.value.delete(person.uid)
	}
}
</script>

<template>
	<div class="ts-page">
		<header class="ts-page__header">
			<h2>{{ t('townsquare', 'People') }}</h2>
		</header>

		<NcLoadingIcon v-if="loading" :size="40" class="ts-page__loading" />
		<NcNoteCard v-else-if="failed" type="error">
			{{ failed }}
		</NcNoteCard>

		<template v-else>
			<section v-if="groups.length" class="ts-people__groups" :aria-label="t('townsquare', 'Groups')">
				<h3>{{ t('townsquare', 'Groups') }}</h3>
				<p class="ts-people__hint">
					{{ t('townsquare', 'Follow a whole group at once. People who join it later are followed automatically. Turning it off stops following the people you only follow through the group.') }}
				</p>
				<ul class="ts-people__grouplist">
					<li v-for="group in groups" :key="group.id" class="ts-people__group">
						<NcCheckboxRadioSwitch
							type="switch"
							:model-value="group.following"
							:disabled="groupBusy.has(group.id)"
							@update:model-value="toggleGroup(group, $event)">
							<span class="ts-people__groupname">
								{{ group.displayName }}
								<span class="ts-people__sub">
									{{ n('townsquare', '%n member', '%n members', group.members) }}<template v-if="group.auto"> · {{ t('townsquare', 'Set up by your admin') }}</template>
								</span>
							</span>
						</NcCheckboxRadioSwitch>
					</li>
				</ul>
			</section>

			<div v-if="people.length" class="ts-people__search">
				<NcTextField v-model="search" :label="t('townsquare', 'Search people')" type="search" />
			</div>

			<ul v-if="visible.length" class="ts-people">
				<li v-for="person in visible" :key="person.uid" class="ts-people__item">
					<RouterLink :to="{ name: 'profile', params: { uid: person.uid } }" class="ts-people__link">
						<NcAvatar :user="person.uid" :display-name="person.displayName" :size="44" :disable-menu="true" :hide-status="true" />
						<span class="ts-people__names">
							<strong>{{ person.displayName }}</strong>
							<span class="ts-people__sub">
								@{{ person.uid }}<template v-if="person.followsYou"> · {{ t('townsquare', 'Follows you') }}</template>
							</span>
						</span>
					</RouterLink>
					<NcButton
						:variant="person.following ? 'secondary' : 'primary'"
						:disabled="busy.has(person.uid)"
						@click="toggle(person)">
						{{ person.following ? t('townsquare', 'Unfollow') : t('townsquare', 'Follow') }}
					</NcButton>
				</li>
			</ul>
			<NcEmptyContent
				v-else
				:name="people.length ? t('townsquare', 'No one matches your search') : t('townsquare', 'No other people yet')"
				:description="people.length ? '' : t('townsquare', 'When more accounts exist on this server they will show up here.')" />
		</template>
	</div>
</template>

<style scoped lang="scss">
.ts-people {
	margin: 0;
	padding: 0;
	list-style: none;

	&__search {
		padding: 8px 16px;
	}

	&__groups {
		padding: 12px 16px;
		border-bottom: 1px solid var(--color-border);

		h3 {
			margin: 0 0 4px;
		}
	}

	&__hint {
		margin: 0 0 8px;
		color: var(--color-text-maxcontrast);
		font-size: 0.9em;
	}

	&__grouplist {
		margin: 0;
		padding: 0;
		list-style: none;
	}

	&__groupname {
		display: inline-flex;
		flex-direction: column;
		line-height: 1.3;
	}

	&__item {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 12px;
		padding: 10px 16px;
		border-bottom: 1px solid var(--color-border);
	}

	&__link {
		display: flex;
		align-items: center;
		gap: 12px;
		min-width: 0;
		color: inherit;
		text-decoration: none;
	}

	&__names {
		display: flex;
		flex-direction: column;
		min-width: 0;
		line-height: 1.3;
		overflow-wrap: anywhere;
	}

	&__sub {
		color: var(--color-text-maxcontrast);
		font-size: 0.9em;
	}
}
</style>
