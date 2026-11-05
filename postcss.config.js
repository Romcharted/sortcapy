/**
 * PostCSS pipeline for the admin app (picked up by `@wordpress/scripts`).
 *
 * 1. Tailwind CSS v4 generates the theme variables and utilities.
 * 2. tools/postcss-scope.js confines everything to #sortcapy-root.
 */
module.exports = {
	plugins: [
		require( '@tailwindcss/postcss' ),
		require( './tools/postcss-scope' )( { scope: '#sortcapy-root' } ),
	],
};
