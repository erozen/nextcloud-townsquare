// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Clicks through the app in a phone-sized browser, the way a person would. The API test cannot
 * catch a button that looks fine but does nothing, so this exists for that.
 *
 *   npm i --no-save playwright && npx playwright install chromium
 *   TS_BASE=http://127.0.0.1:8080 TS_USER=alice TS_PASSWORD=... node tests/ui_smoke.cjs
 *
 * Needs an account that has at least one post of its own (run tests/api_smoke.py first, or post something).
 */
const { chromium, devices } = require('playwright')

const base = process.env.TS_BASE || 'http://127.0.0.1:8080'
const user = process.env.TS_USER || 'alice'
const password = process.env.TS_PASSWORD || 'Test-pass-12345-x'

// A valid 2x2 PNG.
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAFklEQVR4nGP4z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==', 'base64')

let failures = 0
function check(ok, what) {
	console.log(`  ${ok ? 'ok  ' : 'FAIL'} ${what}`)
	if (!ok) {
		failures++
	}
}

;(async () => {
	const browser = await chromium.launch()
	const page = await (await browser.newContext({ ...devices['Pixel 7'] })).newPage()
	const hash = () => page.url().split('#')[1]

	await page.goto(`${base}/index.php/login`)
	await page.fill('input[name=user]', user)
	await page.fill('input[name=password]', password)
	await page.click('button[type=submit]')
	await page.waitForURL(/apps\//, { timeout: 30000 })
	await page.goto(`${base}/index.php/apps/townsquare/`)
	await page.waitForSelector('.ts-post')

	console.log('== icons')
	const links = await page.evaluate(() => [...document.querySelectorAll('link[rel~="icon"], link[rel^="apple-touch-icon"], link[rel="mask-icon"]')].map((l) => l.rel + ' ' + l.getAttribute('href')))
	check(links.length > 0 && links.every((l) => l.includes('/apps/townsquare/img/')), `the tab and home-screen icons are Town Square's own, none of Nextcloud's (${links.length})`)
	check(links.filter((l) => l.startsWith('apple-touch-icon')).length === 1, 'and there is exactly one home-screen icon for iOS to pick')

	console.log('== navigation')
	await page.locator('.ts-post__name').first().click()
	await page.waitForTimeout(500)
	check(/^\/u\//.test(hash()), `the author's name opens their profile (${hash()})`)
	await page.goBack()
	await page.waitForSelector('.ts-post')
	await page.locator('.ts-post__time').first().click()
	await page.waitForTimeout(500)
	check(/^\/post\/\d+$/.test(hash()), `the time opens the post (${hash()})`)
	await page.goBack()
	await page.waitForSelector('.ts-post')

	console.log('== commenting')
	await page.locator('.ts-post__footer a').filter({ hasText: /Comment/ }).first().click()
	await page.waitForTimeout(1500)
	check(/^\/post\/\d+\?comment=1$/.test(hash()), `the Comment button opens the post (${hash()})`)
	check(await page.evaluate(() => document.activeElement?.tagName) === 'TEXTAREA', 'and puts the cursor in the comment box')
	await page.keyboard.type('ui smoke comment')
	await page.getByRole('button', { name: 'Comment', exact: true }).click()
	await page.waitForTimeout(1000)
	check(await page.locator('.ts-comment').count() >= 1, 'a comment can be added to a post')

	console.log('== picking images')
	await page.goto(`${base}/index.php/apps/townsquare/`)
	await page.waitForSelector('.ts-composer')
	const input = page.locator('.ts-composer__file')
	const previews = () => page.locator('.ts-composer__previews li').count()
	await input.setInputFiles({ name: 'a.png', mimeType: 'image/png', buffer: PNG })
	check(await previews() === 1, 'a normal picture appears in the draft')
	await input.setInputFiles({ name: 'IMG_0001.jpg', mimeType: '', buffer: PNG })
	check(await previews() === 2, 'so does one the phone gave no type for (named .jpg)')
	await input.setInputFiles({ name: 'IMG_0002.jpeg', mimeType: 'image/jpg', buffer: PNG })
	check(await previews() === 3, 'and one typed "image/jpg"')
	await input.setInputFiles({ name: 'IMG_0003.HEIC', mimeType: 'image/heic', buffer: PNG })
	check(await previews() === 3 && (await page.locator('.ts-composer__problem').innerText()).includes('HEIC'), 'a HEIC photo is refused with a message that stays on screen')

	await browser.close()
	console.log(failures === 0 ? '\nall passed' : `\n${failures} failed`)
	process.exit(failures === 0 ? 0 : 1)
})()
