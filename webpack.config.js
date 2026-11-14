/**
 * Extends the `@wordpress/scripts` webpack config:
 * - entries are the TypeScript admin app (assets/src/index.tsx) and the
 *   panel of the block editor (assets/src/editor/index.tsx, lot 20.4);
 * - `@/` resolves to assets/src (same alias as tsconfig.json and components.json).
 *
 * React, ReactDOM and the `@wordpress/*` packages stay externals provided by
 * WordPress (dependency extraction), so React is never bundled.
 */
const path = require( 'path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

module.exports = {
	...defaultConfig,
	entry: {
		index: path.resolve( __dirname, 'assets/src/index.tsx' ),
		editor: path.resolve( __dirname, 'assets/src/editor/index.tsx' ),
	},
	resolve: {
		...defaultConfig.resolve,
		alias: {
			...( defaultConfig.resolve?.alias ?? {} ),
			'@': path.resolve( __dirname, 'assets/src' ),
		},
	},
};
