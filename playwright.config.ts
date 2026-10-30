/**
 * E2E configuration: extends the one shipped with `@wordpress/scripts`
 * (global REST login, artifacts folder, Chromium) and targets the wp-env test
 * site on :8889.
 */
import { defineConfig } from '@playwright/test';

const baseConfig = require( '@wordpress/scripts/config/playwright.config.js' );

export default defineConfig( {
	...baseConfig,
	testDir: './tests/e2e',
	webServer: {
		...baseConfig.webServer,
		command: 'npm run env:start',
	},
} );
