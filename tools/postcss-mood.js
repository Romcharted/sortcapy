/**
 * Development-only PostCSS plugin for the lot 2 mood boards.
 *
 * When SORTCAPY_MOOD is set (by `npm run mood -- <name>`), the
 * `@import "./tokens.css"` of the admin stylesheet is redirected to
 * `./moods/<name>.css`. Without the variable it does nothing, so
 * `npm run build` always ships the default tokens.
 *
 * @param {{ mood?: string }} options Mood name; defaults to SORTCAPY_MOOD.
 * @return {import('postcss').Plugin} PostCSS plugin.
 */
module.exports = ( options = {} ) => {
	const mood = options.mood ?? process.env.SORTCAPY_MOOD ?? '';
	if ( mood !== '' && ! /^[a-z0-9-]+$/.test( mood ) ) {
		throw new Error( `Invalid mood name: ${ mood }` );
	}
	return {
		postcssPlugin: 'sortcapy-mood',
		// `Once`, not an AtRule visitor: Tailwind resolves the imports in its
		// own `Once` hook, which runs before any visitor.
		Once( root ) {
			if ( mood === '' ) {
				return;
			}
			root.walkAtRules( 'import', ( rule ) => {
				if ( /^["']\.\/tokens\.css["']$/.test( rule.params.trim() ) ) {
					rule.params = `"./moods/${ mood }.css"`;
				}
			} );
		},
	};
};
module.exports.postcss = true;
