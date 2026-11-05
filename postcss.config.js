/**
 * PostCSS pipeline for the admin app (picked up by `@wordpress/scripts`).
 *
 * 1. tools/postcss-mood.js swaps the tokens for a mood (development only,
 *    when SORTCAPY_MOOD is set by `npm run mood`).
 * 2. Tailwind CSS v4 generates the theme variables and utilities.
 * 3. tools/postcss-scope.js confines everything to #sortcapy-root.
 */
module.exports = {
	plugins: [
		require( './tools/postcss-mood' )(),
		require( '@tailwindcss/postcss' ),
		require( './tools/postcss-scope' )( { scope: '#sortcapy-root' } ),
	],
};
