/**
 * SPDX-FileCopyrightText: 2026 maliviu
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { createAppConfig } from '@nextcloud/vite-config'
import { join } from 'node:path'

export default createAppConfig({
	main: join(import.meta.dirname, 'src', 'main.js'),
	files: join(import.meta.dirname, 'src', 'files.js'),
	admin: join(import.meta.dirname, 'src', 'admin.js'),
}, {
	inlineCSS: true,
	thirdPartyLicense: false,
	extractLicenseInformation: false,
})
