// SPDX-FileCopyrightText: 2026 Town Square contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { createAppConfig } from '@nextcloud/vite-config'

export default createAppConfig({
	main: 'src/main.js',
	adminSettings: 'src/adminSettings.js',
}, {
	// Everything is inlined into the JS bundles, so PHP only has to load the scripts.
	inlineCSS: { relativeCSSInjection: true },
})
