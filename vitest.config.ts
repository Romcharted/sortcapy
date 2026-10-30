import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

// Used by `wp-scripts test-unit-js` (Vitest). @wordpress/scripts ships no
// preset: the DOM environment, alias and setup are declared here.
export default defineConfig( {
	resolve: {
		alias: {
			'@': fileURLToPath( new URL( './assets/src', import.meta.url ) ),
		},
	},
	oxc: {
		jsx: { runtime: 'automatic' },
	},
	test: {
		environment: 'jsdom',
		include: [ 'assets/src/**/*.test.{ts,tsx}', 'tools/**/*.test.ts' ],
		setupFiles: [ './assets/src/test/setup.ts' ],
		css: false,
		restoreMocks: true,
	},
} );
