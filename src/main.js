// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { createApp } from 'vue'
import { createRouter, createWebHashHistory } from 'vue-router'
import App from './App.vue'
import './styles.scss'
import FeedView from './views/FeedView.vue'
import PeopleView from './views/PeopleView.vue'
import PostView from './views/PostView.vue'
import ProfileView from './views/ProfileView.vue'

// Hash routing keeps every link inside the one server route Nextcloud gives the app,
// (for example #/post/12 and #/u/alice).
const router = createRouter({
	history: createWebHashHistory(),
	routes: [
		{ path: '/', name: 'feed', component: FeedView },
		{ path: '/people', name: 'people', component: PeopleView },
		{ path: '/u/:uid', name: 'profile', component: ProfileView, props: true },
		{ path: '/post/:id(\\d+)', name: 'post', component: PostView, props: true },
		{ path: '/:pathMatch(.*)*', redirect: '/' },
	],
})

createApp(App).use(router).mount('#townsquare')

// Nextcloud puts its own tab icon and home-screen icons on every page. Town Square's own (added by the
// server, from /apps/townsquare/img) replace them, so the tab and "Add to Home Screen" show Town Square.
const ours = (link) => (link.getAttribute('href') || '').includes('/apps/townsquare/img/')
if ([...document.querySelectorAll('link[rel~="icon"], link[rel="apple-touch-icon"]')].some(ours)) {
	document.querySelectorAll('link[rel~="icon"], link[rel^="apple-touch-icon"], link[rel="mask-icon"]').forEach((link) => {
		if (!ours(link)) {
			link.remove()
		}
	})
}

// Nextcloud adds its own web app manifest to every page, with a single icon size, and browsers
// use the first one they find. Town Square's own manifest (192 and 512 pixel icons, a maskable
// icon) is what makes the phone's "install" offer work, so it is the only one left.
const own = document.querySelector('link[rel="manifest"][href*="townsquare/manifest.webmanifest"]')
if (own) {
	document.querySelectorAll('link[rel="manifest"]').forEach((link) => {
		if (link !== own) {
			link.remove()
		}
	})
}
