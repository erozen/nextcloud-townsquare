// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Run with: node tests/links.test.mjs
import assert from 'node:assert/strict'
import { splitLinks } from '../src/links.js'

const hrefs = (text) => splitLinks(text).filter((p) => p.href).map((p) => p.href)
const shown = (text) => splitLinks(text).filter((p) => p.href).map((p) => p.text)

assert.deepEqual(hrefs('see https://example.com/a.'), ['https://example.com/a'])
assert.deepEqual(hrefs('Read https://example.com/page?a=1&b=2, ok'), ['https://example.com/page?a=1&b=2'])
assert.deepEqual(shown('(https://example.org/x).'), ['https://example.org/x'])
assert.deepEqual(hrefs('https://en.wikipedia.org/wiki/Foo_(bar)'), ['https://en.wikipedia.org/wiki/Foo_(bar)'])
assert.deepEqual(hrefs('(see https://en.wikipedia.org/wiki/Foo_(bar))'), ['https://en.wikipedia.org/wiki/Foo_(bar)'])
assert.deepEqual(hrefs('go to www.example.net!'), ['https://www.example.net/'])
assert.deepEqual(hrefs('"https://example.com/q?x=1"'), ['https://example.com/q?x=1'])
assert.deepEqual(hrefs('https://example.com/a#section-2'), ['https://example.com/a#section-2'])
assert.deepEqual(hrefs('http://192.168.1.5:8080/x'), ['http://192.168.1.5:8080/x'])
assert.deepEqual(hrefs('a\nhttps://one.com\nhttps://two.com'), ['https://one.com/', 'https://two.com/'])
// Never a link
assert.deepEqual(hrefs('javascript:alert(1)'), [])
assert.deepEqual(hrefs('data:text/html,<b>x</b>'), [])
assert.deepEqual(hrefs('https://user:pass@example.com/'), [])
assert.deepEqual(hrefs('ftp://example.com/file'), [])
assert.deepEqual(hrefs('https://localhost/x'), [])
assert.deepEqual(hrefs('no links, just v1.0 and e.g. this.'), [])
// Nothing is lost: the pieces put back together are the original text
for (const t of ['a https://x.com/a, b (www.y.org) c', '(https://z.com)', 'plain', 'https://x.com/a.b.']) {
	assert.equal(splitLinks(t).map((p) => p.text).join(''), t)
}
console.log('links: all passed')
