// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Clicks through the app in a phone-sized browser, the way a person would. The API test cannot
 * catch a button that looks fine but does nothing, so this exists for that.
 *
 *   npm i --no-save playwright && npx playwright install chromium
 *   TS_BASE=http://127.0.0.1:8080 TS_USER=alice TS_PASSWORD=... node tests/ui_smoke.cjs
 *
 * Posts what it needs if the account has no posts yet. For the video check it uses /tmp/ts-ui.mp4 and
 * for the animation /tmp/ts-ui.gif (the file names are looked up in the temp folder); make them with
 * ffmpeg and Pillow, or the matching steps are skipped / fail with a clear message.
 * TS_CHROME: path of an installed Chrome when Playwright cannot download its own.
 */
const { chromium, devices } = require('playwright')
const { execFileSync } = require('child_process')
const fs = require('fs')
const os = require('os')
const path = require('path')

const base = process.env.TS_BASE || 'http://127.0.0.1:8080'
const user = process.env.TS_USER || 'alice'
const password = process.env.TS_PASSWORD || 'Test-pass-12345-x'

// A valid 2x2 PNG, built here so its checksums are right.
const zlib = require('zlib')
function pngBytes() {
	const chunk = (type, data) => {
		const body = Buffer.concat([Buffer.from(type), data])
		const out = Buffer.alloc(body.length + 8)
		out.writeUInt32BE(data.length, 0)
		body.copy(out, 4)
		out.writeUInt32BE(zlib.crc32(body), body.length + 4)
		return out
	}
	const header = Buffer.alloc(13)
	header.writeUInt32BE(2, 0)
	header.writeUInt32BE(2, 4)
	header[8] = 8
	header[9] = 2
	const rows = Buffer.concat([0, 1].map(() => Buffer.from([0, 200, 30, 30, 30, 200, 30])))
	return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', header), chunk('IDAT', zlib.deflateSync(rows)), chunk('IEND', Buffer.alloc(0))])
}
const PNG = pngBytes()

let failures = 0
function check(ok, what) {
	console.log(`  ${ok ? 'ok  ' : 'FAIL'} ${what}`)
	if (!ok) {
		failures++
	}
}

;(async () => {
	// TS_CHROME: path of an installed Chrome, for machines where Playwright cannot download its own.
	const browser = await chromium.launch(process.env.TS_CHROME ? { executablePath: process.env.TS_CHROME } : {})
	const page = await (await browser.newContext({ ...devices['Pixel 7'] })).newPage()
	const hash = () => page.url().split('#')[1]

	await page.goto(`${base}/index.php/login`)
	await page.fill('input[name=user]', user)
	await page.fill('input[name=password]', password)
	await page.click('button[type=submit]')
	await page.waitForURL(/apps\//, { timeout: 30000 })
	await page.goto(`${base}/index.php/apps/townsquare/`)
	await page.waitForSelector('.ts-composer')
	if (await page.locator('.ts-post').count() === 0) {
		// A fresh server: write the post the next checks need.
		await page.locator('.ts-composer textarea').fill('first post')
		await page.getByRole('button', { name: 'Post', exact: true }).click()
	}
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

	console.log('== picking photos and videos')
	await page.goto(`${base}/index.php/apps/townsquare/`)
	await page.waitForSelector('.ts-composer')
	const input = page.locator('.ts-composer .ts-picker__file')
	const previews = () => page.locator('.ts-composer .ts-picker__previews li').count()
	const warning = () => page.locator('.ts-composer .ts-picker__warning').innerText().catch(() => '')
	await input.setInputFiles({ name: 'a.png', mimeType: 'image/png', buffer: PNG })
	check(await previews() === 1, 'a normal picture appears in the draft')
	await input.setInputFiles({ name: 'IMG_0001.jpg', mimeType: '', buffer: PNG })
	check(await previews() === 2, 'so does one the phone gave no type for (named .jpg)')
	await input.setInputFiles({ name: 'IMG_0002.jpeg', mimeType: 'image/jpg', buffer: PNG })
	check(await previews() === 3, 'and one typed "image/jpg"')
	await input.setInputFiles({ name: 'IMG_0003.HEIC', mimeType: 'image/heic', buffer: PNG })
	check(await previews() === 4 && (await page.locator('.ts-composer .ts-picker__chip').innerText()).includes('Converted to JPEG'), 'a HEIC photo is accepted and says it will be converted')
	await page.locator('.ts-composer .ts-picker__remove').nth(3).click()
	check(await previews() === 3, 'a picked file can be removed again')

	console.log('== files that cannot be attached')
	await input.setInputFiles({ name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from('hello') })
	let text = await warning()
	check(await previews() === 3, 'an unsupported file is not added')
	check(text.includes('notes.txt') && text.includes('was not attached'), `the message names the file and says it was not attached`)
	check(/If you post now, it will not be included/.test(text), 'and that it will not be in the post if you post now')
	await page.locator('.ts-composer textarea').fill('typing does not make the warning vanish')
	check((await warning()).includes('notes.txt'), 'the warning stays while you carry on writing')
	const huge = path.join(os.tmpdir(), 'huge.jpg')
	fs.writeFileSync(huge, Buffer.alloc(51 * 1024 * 1024))
	await input.setInputFiles(huge)
	check((await warning()).includes('larger than 50 MB') && await previews() === 3, 'a photo over the limit is refused with the size in the message')
	await page.getByRole('button', { name: 'Dismiss' }).click()
	check((await warning()) === '', 'the warning can be dismissed')

	console.log('== posting with links, photos and an animation')
	const gif = fs.readFileSync(path.join(os.tmpdir(), 'ts-ui.gif'))
	await input.setInputFiles({ name: 'loop.gif', mimeType: 'image/gif', buffer: gif })
	check(await previews() === 4, 'an animated GIF can be added')
	await page.locator('.ts-composer textarea').fill('Read https://example.com/page?a=1&b=2, and (https://example.org/x). Also www.example.net.')
	await page.getByRole('button', { name: 'Post', exact: true }).click()
	await page.waitForFunction(() => document.querySelector('.ts-post__body')?.innerText.includes('Read '), null, { timeout: 60000 })
	const post = page.locator('.ts-post').first()
	const anchors = await post.locator('.ts-post__body a').evaluateAll((list) => list.map((a) => ({ href: a.getAttribute('href'), target: a.target, rel: a.rel, text: a.textContent })))
	check(anchors.some((a) => a.href === 'https://example.com/page?a=1&b=2'), `a link with a query string works and drops the trailing comma (${JSON.stringify(anchors.map((a) => a.href))})`)
	check(anchors.some((a) => a.href === 'https://example.org/x'), 'a link in brackets works and drops the bracket and full stop')
	check(anchors.some((a) => a.href === 'https://www.example.net/'), 'an address starting with www. is linked too')
	check(anchors.length >= 2 && anchors.every((a) => a.target === '_blank' && /noopener/.test(a.rel)), 'links open in a new tab without handing it the page')
	check(await post.locator('.ts-images img').count() === 4, 'the post shows its four pictures')
	await post.locator('.ts-images').scrollIntoViewIfNeeded()
	await page.waitForTimeout(2000)
	const sizes = await post.locator('.ts-images img').evaluateAll((list) => list.map((i) => `${i.currentSrc.split('/').slice(-1)[0]}:${i.complete}:${i.naturalWidth}`))
	check(sizes.length === 4 && sizes.every((x) => !x.endsWith(':0') && x.includes(':true:')), `and they all load (${sizes.join(' ')})`)

	console.log('== a post that the server refuses')
	await input.setInputFiles({ name: 'broken.jpg', mimeType: 'image/jpeg', buffer: Buffer.from('this is not really a jpeg') })
	await page.locator('.ts-composer textarea').fill('this one will bounce')
	await page.getByRole('button', { name: 'Post', exact: true }).click()
	await page.waitForSelector('.ts-composer .notecard--error, .ts-composer .notecard.error, .ts-composer [class*=notecard]')
	const failure = await page.locator('.ts-composer [class*=notecard]').first().innerText()
	check(failure.includes('Your post was not sent') && failure.includes('broken.jpg'), `the message says the post was not sent and names the file (${failure.replace(/\n+/g, ' ')})`)
	check(await previews() === 1 && await page.locator('.ts-composer textarea').inputValue() === 'this one will bounce', 'the text and the attachment are kept')
	await page.locator('.ts-composer .ts-picker__remove').first().click()
	await page.locator('.ts-composer textarea').fill('')

	console.log('== video')
	const mp4 = path.join(os.tmpdir(), 'ts-ui.mp4')
	if (fs.existsSync(mp4)) {
		await input.setInputFiles({ name: 'clip.mp4', mimeType: 'video/mp4', buffer: fs.readFileSync(mp4) })
		check(await previews() === 1, 'a short video can be added')
		await page.locator('.ts-composer textarea').fill('video post')
		await page.getByRole('button', { name: /Post|Processing|%/ }).last().click()
		await page.waitForFunction(() => document.querySelector('.ts-post video'), null, { timeout: 120000 })
		const video = page.locator('.ts-post video').first()
		check(await video.getAttribute('poster') !== null && await video.getAttribute('controls') !== null, 'the video appears in the feed with controls and a poster')
		const answer = await page.evaluate(async (src) => {
			const r = await fetch(src, { headers: { Range: 'bytes=0-99' } })
			return [r.status, (await r.arrayBuffer()).byteLength]
		}, await video.getAttribute('src'))
		check(answer[0] === 206 && answer[1] === 100, 'the browser can fetch it piece by piece')
		await video.evaluate((v) => { v.preload = 'metadata'; v.load() })
		await page.waitForTimeout(1500)
		const info = await video.evaluate((v) => ({ d: v.duration, e: v.error && v.error.code }))
		console.log(`  info video element: duration=${info.d} error=${info.e}`)
	} else {
		console.log('  (no clip prepared: skipping)')
	}

	console.log('== media in comments')
	await page.goto(`${base}/index.php/apps/townsquare/`)
	await page.waitForSelector('.ts-post')
	await page.locator('.ts-post__footer a').filter({ hasText: /Comment/ }).first().click()
	await page.waitForSelector('.ts-comments__form')
	const cinput = page.locator('.ts-comments .ts-picker__file')
	await cinput.setInputFiles({ name: 'reply.gif', mimeType: 'image/gif', buffer: gif })
	check(await page.locator('.ts-comments .ts-picker__previews li').count() === 1, 'the comment box has the same picker')
	await cinput.setInputFiles({ name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from('x') })
	check((await page.locator('.ts-comments .ts-picker__warning').innerText()).includes('If you post now, it will not be included'), 'and the same clear warning')
	const had = await page.locator('.ts-comment').count()
	await page.getByRole('button', { name: 'Comment', exact: true }).click()
	await page.waitForFunction((n) => document.querySelectorAll('.ts-comment').length > n, had, { timeout: 30000 })
	check(await page.locator('.ts-comment').last().locator('img').count() >= 1, 'a comment with only a picture is posted and shows the picture')
	const loaded = await page.locator('.ts-comment').last().locator('img').first().evaluate((i) => new Promise((r) => (i.complete ? r(i.naturalWidth > 0) : (i.onload = () => r(true), i.onerror = () => r(false)))))
	check(loaded, 'and it loads')

	await browser.close()
	console.log(failures === 0 ? '\nall passed' : `\n${failures} failed`)
	process.exit(failures === 0 ? 0 : 1)
})()
