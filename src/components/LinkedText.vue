<!--
  - SPDX-FileCopyrightText: 2026 Town Square contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Shows plain text with web addresses turned into links. Written out here instead of relying on a
  library's guess because the details matter: a link at the end of a sentence must not swallow the
  full stop, "(see https://x.org)" must not swallow the bracket, and only http and https may ever
  become links (never javascript: or data:). Everything else is shown as text, never as HTML.
-->

<script setup>
import { computed } from 'vue'
import { splitLinks } from '../links.js'

const props = defineProps({
	text: { type: String, required: true },
})

const parts = computed(() => splitLinks(props.text))
</script>

<template>
	<span class="ts-linked"><template v-for="(part, index) in parts" :key="index"><a v-if="part.href" :href="part.href" target="_blank" rel="noopener noreferrer nofollow">{{ part.text }}</a><template v-else>{{ part.text }}</template></template></span>
</template>

<style scoped lang="scss">
.ts-linked {
	white-space: pre-wrap;
	overflow-wrap: anywhere;
}

a {
	color: var(--color-primary-element);
	text-decoration: underline;
}
</style>
