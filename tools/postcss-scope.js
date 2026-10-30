/**
 * PostCSS plugin that confines a stylesheet to one root element.
 *
 * Used after Tailwind CSS so that SortCapy's styles never leak into wp-admin
 * and wp-admin's styles do not win over them:
 *
 * - every top-level selector is prefixed with the scope (`.x` → `#root .x`);
 * - `:root`, `:host`, `html` and `body` become the scope itself, so CSS custom
 *   properties (the shadcn theme tokens, Tailwind's theme) live on the root;
 * - selectors that already target the scope are left untouched;
 * - `@keyframes` and `@property` are global by nature and left untouched;
 * - nested rules (`&:hover`) are relative to their parent and left untouched;
 * - `@layer` blocks are unwrapped (and `@layer a, b;` statements removed):
 *   unlayered CSS always beats layered CSS, whatever the specificity, and all
 *   of wp-admin's CSS is unlayered. Tailwind emits layers in cascade order
 *   (theme, base, components, utilities), so unwrapping keeps that order.
 *
 * @param {Object}  [options]
 * @param {string}  [options.scope='#sortcapy-root'] Selector of the root element.
 * @param {boolean} [options.unwrapLayers=true]      Remove `@layer` wrappers.
 * @return {import('postcss').Plugin} PostCSS plugin.
 */
function scope( options = {} ) {
	const root = options.scope || '#sortcapy-root';
	const unwrapLayers = options.unwrapLayers !== false;
	const rootAliases = /^(?::root|:host|html|body)$/;
	const escaped = root.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
	const alreadyScoped = new RegExp( `(^|[\\s>+~(,])${ escaped }(?![\\w-])` );

	const scopeSelector = ( selector ) => {
		const trimmed = selector.trim();
		if ( trimmed === '' || alreadyScoped.test( trimmed ) ) {
			return trimmed;
		}
		if ( rootAliases.test( trimmed ) ) {
			return root;
		}
		// `:root .x`, `html .x`, `body .x` → `#root .x`.
		const aliasPrefix = trimmed.match(
			/^(?::root|:host|html|body)(?=[\s>+~])/
		);
		if ( aliasPrefix ) {
			return root + trimmed.slice( aliasPrefix[ 0 ].length );
		}
		return `${ root } ${ trimmed }`;
	};

	const isInside = ( node, names ) => {
		for ( let parent = node.parent; parent; parent = parent.parent ) {
			if (
				parent.type === 'atrule' &&
				names.some( ( name ) => parent.name.endsWith( name ) )
			) {
				return true;
			}
		}
		return false;
	};

	const isNested = ( node ) => {
		for ( let parent = node.parent; parent; parent = parent.parent ) {
			if ( parent.type === 'rule' ) {
				return true;
			}
		}
		return false;
	};

	return {
		postcssPlugin: 'sortcapy-scope',
		OnceExit( css ) {
			if ( unwrapLayers ) {
				css.walkAtRules( 'layer', ( atRule ) => {
					// Keep the whitespace that preceded the at-rule.
					const before = atRule.raws.before;
					if ( atRule.nodes && atRule.nodes.length > 0 ) {
						atRule.nodes[ 0 ].raws.before = before;
						atRule.replaceWith( atRule.nodes );
						return;
					}
					const next = atRule.next();
					if ( next ) {
						next.raws.before = before;
					}
					atRule.remove();
				} );
			}

			css.walkRules( ( rule ) => {
				if ( isNested( rule ) || isInside( rule, [ 'keyframes' ] ) ) {
					return;
				}
				const selectors = [
					...new Set( rule.selectors.map( scopeSelector ) ),
				];
				rule.selectors = selectors;
			} );
		},
	};
}

scope.postcss = true;

module.exports = scope;
