/**
 * `npm run contrast [-- --json] [files…]`: WCAG 2.2 contrast ratios of the
 * text / background pairs of the design tokens, without any dependency.
 *
 * Reads assets/src/styles/tokens.css and every mood in
 * assets/src/styles/moods/ (or the files given), resolves hex, rgb() and
 * oklch() colours, and prints one table per file. Text pairs must reach AA
 * (4.5:1); the exit code is 1 if one does not. UI pairs (input borders, focus
 * ring) are reported against the 3:1 non-text threshold for information.
 */
import { readFileSync, readdirSync } from 'node:fs';
import { basename, dirname, join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..' );

/**
 * Text pairs: [ text token, background token, where it is used ].
 * `#fff` stands for the literal white of the destructive button and badge;
 * `page` for what the screen titles sit on: the --canvas token, or wp-admin's
 * #f0f0f1 page when the canvas is transparent.
 */
export const TEXT_PAIRS = [
	[ 'foreground', 'page', 'Screen title' ],
	[ 'muted-foreground', 'page', 'Screen description' ],
	[ 'foreground', 'background', 'Body text' ],
	[ 'card-foreground', 'card', 'Card text' ],
	[ 'popover-foreground', 'popover', 'Dialog, select menu' ],
	[ 'muted-foreground', 'card', 'Secondary text on cards' ],
	[ 'muted-foreground', 'background', 'Secondary text on the page' ],
	[ 'muted-foreground', 'muted', 'Secondary text on muted rows' ],
	[ 'primary-foreground', 'primary', 'Primary button' ],
	[ 'primary', 'card', 'Links and primary text' ],
	[ 'secondary-foreground', 'secondary', 'Secondary button, badge' ],
	[ 'accent-foreground', 'accent', 'Hovered item' ],
	[ '#fff', 'destructive', 'Destructive button' ],
	[ 'destructive', 'card', 'Error text' ],
	[ 'success-foreground', 'success', 'Success badge' ],
	[ 'warning-foreground', 'warning', 'Warning badge' ],
];

/** wp-admin's page background (#wpwrap). */
export const WP_ADMIN_PAGE = '#f0f0f1';

/** Non-text pairs (WCAG 1.4.11, 3:1), for information. */
export const UI_PAIRS = [
	[ 'input', 'card', 'Input border' ],
	[ 'ring', 'card', 'Focus ring' ],
];

/**
 * Reads the custom properties of a token file.
 *
 * @param {string} css CSS source.
 * @return {Record<string, string>} Values keyed by name, without `--`.
 */
export function readTokens( css ) {
	const tokens = {};
	const source = css.replace( /\/\*[\s\S]*?\*\//g, '' );
	for ( const [ , name, value ] of source.matchAll(
		/--([a-z0-9-]+)\s*:\s*([^;]+);/g
	) ) {
		tokens[ name ] = value.trim();
	}
	return tokens;
}

/**
 * Reads the metadata comment of a mood file (Mood, Intent, Logo font…).
 *
 * @param {string} css CSS source.
 * @return {Record<string, string>} Metadata keyed by lower-case label.
 */
export function readMeta( css ) {
	const meta = {};
	const comment = css.match( /\/\*([\s\S]*?)\*\// )?.[ 1 ] ?? '';
	for ( const [ , key, value ] of comment.matchAll(
		/^\s*\*\s*([A-Z][a-z ]+):\s*(.+)$/gm
	) ) {
		meta[ key.toLowerCase() ] = value.trim();
	}
	return meta;
}

const srgbToLinear = ( channel ) =>
	channel <= 0.04045
		? channel / 12.92
		: ( ( channel + 0.055 ) / 1.055 ) ** 2.4;

/**
 * Parses a colour into linear sRGB channels (0–1).
 *
 * @param {string} value Hex, rgb() or oklch() colour.
 * @return {[number, number, number]} Linear red, green and blue.
 */
export function toLinearRgb( value ) {
	const color = value.trim().toLowerCase();
	let match = color.match( /^#([0-9a-f]{3,8})$/ );
	if ( match ) {
		let hex = match[ 1 ];
		if ( hex.length <= 4 ) {
			hex = [ ...hex ].map( ( digit ) => digit + digit ).join( '' );
		}
		return [ 0, 2, 4 ].map( ( start ) =>
			srgbToLinear( parseInt( hex.slice( start, start + 2 ), 16 ) / 255 )
		);
	}
	match = color.match( /^rgba?\(\s*([\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)/ );
	if ( match ) {
		return match
			.slice( 1, 4 )
			.map( ( c ) => srgbToLinear( Number( c ) / 255 ) );
	}
	match = color.match( /^oklch\(\s*([\d.]+)(%?)\s+([\d.]+)\s+([\d.]+)/ );
	if ( match ) {
		const lightness = Number( match[ 1 ] ) / ( match[ 2 ] ? 100 : 1 );
		const chroma = Number( match[ 3 ] );
		const hue = ( Number( match[ 4 ] ) * Math.PI ) / 180;
		const a = chroma * Math.cos( hue );
		const b = chroma * Math.sin( hue );
		const l = ( lightness + 0.3963377774 * a + 0.2158037573 * b ) ** 3;
		const m = ( lightness - 0.1055613458 * a - 0.0638541728 * b ) ** 3;
		const s = ( lightness - 0.0894841775 * a - 1.291485548 * b ) ** 3;
		return [
			4.0767416621 * l - 3.3077115913 * m + 0.2309699292 * s,
			-1.2684380046 * l + 2.6097574011 * m - 0.3413193965 * s,
			-0.0041960863 * l - 0.7034186147 * m + 1.707614701 * s,
		].map( ( c ) => Math.min( 1, Math.max( 0, c ) ) );
	}
	throw new Error( `Unsupported colour: ${ value }` );
}

/**
 * WCAG contrast ratio of two colours.
 *
 * @param {string} first  Colour.
 * @param {string} second Colour.
 * @return {number} Ratio, from 1 to 21.
 */
export function contrast( first, second ) {
	const luminance = ( color ) => {
		const [ r, g, b ] = toLinearRgb( color );
		return 0.2126 * r + 0.7152 * g + 0.0722 * b;
	};
	const [ light, dark ] = [ luminance( first ), luminance( second ) ].sort(
		( x, y ) => y - x
	);
	return ( light + 0.05 ) / ( dark + 0.05 );
}

/**
 * Checks every pair of one token file.
 *
 * @param {string} file Path of the CSS file.
 * @return {Object} Name, metadata, tokens and results.
 */
export function checkFile( file ) {
	const css = readFileSync( file, 'utf8' );
	const tokens = readTokens( css );
	const page =
		! tokens.canvas || tokens.canvas === 'transparent'
			? WP_ADMIN_PAGE
			: tokens.canvas;
	const resolve = ( name ) => {
		if ( name === 'page' ) {
			return page;
		}
		return name.startsWith( '#' ) ? name : tokens[ name ];
	};
	const rows = ( pairs, threshold, gated ) =>
		pairs.map( ( [ text, background, usage ] ) => {
			const ratio = contrast( resolve( text ), resolve( background ) );
			return {
				text,
				background,
				usage,
				ratio: Math.round( ratio * 100 ) / 100,
				threshold,
				gated,
				pass: ratio >= threshold,
			};
		} );
	return {
		name: basename( file, '.css' ),
		file: relative( root, file ).replaceAll( '\\', '/' ),
		meta: readMeta( css ),
		tokens,
		results: [
			...rows( TEXT_PAIRS, 4.5, true ),
			...rows( UI_PAIRS, 3, false ),
		],
	};
}

const isMain = process.argv[ 1 ] === fileURLToPath( import.meta.url );
if ( isMain ) {
	const args = process.argv.slice( 2 );
	const json = args.includes( '--json' );
	let files = args.filter( ( arg ) => ! arg.startsWith( '--' ) );
	if ( files.length === 0 ) {
		const moods = join( root, 'assets/src/styles/moods' );
		files = [
			join( root, 'assets/src/styles/tokens.css' ),
			...readdirSync( moods )
				.filter( ( file ) => file.endsWith( '.css' ) )
				.sort()
				.map( ( file ) => join( moods, file ) ),
		];
	}
	const reports = files.map( checkFile );
	if ( json ) {
		process.stdout.write( JSON.stringify( reports, null, 2 ) + '\n' );
	} else {
		for ( const report of reports ) {
			process.stdout.write( `\n${ report.file }\n` );
			for ( const row of report.results ) {
				let mark = 'ok  ';
				if ( ! row.pass ) {
					mark = row.gated ? 'FAIL' : 'info';
				}
				process.stdout.write(
					`  ${ mark } ${ row.ratio.toFixed( 2 ).padStart( 6 ) }:1  ` +
						`${ row.text } / ${ row.background } (${ row.usage }, ${ row.threshold }:1)\n`
				);
			}
		}
	}
	const failed = reports.some( ( report ) =>
		report.results.some( ( row ) => row.gated && ! row.pass )
	);
	process.exit( failed ? 1 : 0 );
}
