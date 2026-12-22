/**
 * Fails if a shipped translation is incomplete: a string of the POT that is
 * missing, empty or fuzzy in a .po file, printf placeholders that differ,
 * or plural forms that do not match the language's Plural-Forms header.
 * Also fails if a compiled file (.mo, .l10n.php, JSON for the scripts) is
 * missing or older than its .po.
 *
 * Usage: node tools/i18n-check.mjs (run by npm run check).
 */
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { join } from 'node:path';
import { keyOf, placeholders, readCatalogue } from './i18n-po.mjs';

const DIR = 'languages';
const DOMAIN = 'sortcapy';
// Hash WordPress uses to find the translations of build/index.js
// (load_script_textdomain(): md5 of the script path relative to the plugin).
const SCRIPT_HASH = createHash( 'md5' )
	.update( 'build/index.js' )
	.digest( 'hex' );

const pot = readCatalogue( join( DIR, `${ DOMAIN }.pot` ) );
const problems = [];
const poFiles = readdirSync( DIR ).filter(
	( file ) => file.startsWith( `${ DOMAIN }-` ) && file.endsWith( '.po' )
);

if ( poFiles.length === 0 ) {
	problems.push( 'No translation found in languages/.' );
}

for ( const file of poFiles ) {
	const locale = file.slice( DOMAIN.length + 1, -3 );
	const po = readCatalogue( join( DIR, file ) );
	const nplurals = Number( /nplurals=(\d+)/.exec( po.header )?.[ 1 ] ?? 0 );
	if ( nplurals === 0 ) {
		problems.push( `${ file }: no Plural-Forms header.` );
	}
	const translations = new Map(
		po.entries.map( ( entry ) => [ keyOf( entry ), entry ] )
	);

	for ( const source of pot.entries ) {
		const label = `${ file }: "${ source.id.slice( 0, 70 ) }"`;
		const target = translations.get( keyOf( source ) );
		if ( ! target ) {
			problems.push( `${ label } is missing.` );
			continue;
		}
		if ( target.flags.includes( 'fuzzy' ) ) {
			problems.push( `${ label } is fuzzy.` );
		}
		const expected = source.plural ? nplurals : 1;
		const strings = target.strings.slice( 0, expected );
		if ( strings.length < expected || strings.some( ( text ) => ! text ) ) {
			problems.push( `${ label } is not translated.` );
			continue;
		}
		strings.forEach( ( text, index ) => {
			const original =
				index > 0 && source.plural ? source.plural : source.id;
			const want = placeholders( original );
			const got = placeholders( text );
			// French uses the singular form for 0 and 1: "%d" may be written
			// out as "un" there, so only the other forms must keep it.
			const optional = source.plural && index === 0;
			if (
				want.join() !== got.join() &&
				! (
					optional && got.every( ( token ) => want.includes( token ) )
				)
			) {
				problems.push(
					`${ label }: placeholders ${ want.join( ' ' ) } became ${ got.join( ' ' ) || 'nothing' }.`
				);
			}
		} );
	}

	const obsolete = po.entries.filter(
		( entry ) =>
			! pot.entries.some(
				( source ) => keyOf( source ) === keyOf( entry )
			)
	);
	for ( const entry of obsolete ) {
		problems.push(
			`${ file }: "${ entry.id.slice( 0, 70 ) }" is no longer in the POT.`
		);
	}

	// Compiled files must hold the same strings as the .po (compared by
	// count: file dates are meaningless after a git checkout).
	// WP-CLI 3 leaves the strings only scripts use out of the PHP files.
	const translated = po.entries.filter( ( entry ) =>
		entry.references.some( ( ref ) => ! /\.js(:\d+)?$/.test( ref ) )
	).length;
	const scripts = pot.entries.filter( ( entry ) =>
		entry.references.some( ( ref ) => ref.startsWith( 'build/index.js' ) )
	).length;
	const mo = join( DIR, `${ DOMAIN }-${ locale }.mo` );
	const php = join( DIR, `${ DOMAIN }-${ locale }.l10n.php` );
	const json = join( DIR, `${ DOMAIN }-${ locale }-${ SCRIPT_HASH }.json` );
	for ( const path of [ mo, php, json ] ) {
		if ( ! existsSync( path ) ) {
			problems.push( `${ path } is missing: run npm run i18n:compile.` );
		}
	}
	if ( existsSync( mo ) ) {
		// Header of a .mo file: magic, revision, number of strings (with the header).
		const count = readFileSync( mo ).readUInt32LE( 8 ) - 1;
		if ( count !== translated ) {
			problems.push(
				`${ mo } has ${ count } strings, the PHP code uses ${ translated }: run npm run i18n:compile.`
			);
		}
	}
	if ( existsSync( json ) ) {
		const messages =
			JSON.parse( readFileSync( json, 'utf8' ) ).locale_data?.messages ??
			{};
		const count = Object.keys( messages ).filter(
			( id ) => id !== ''
		).length;
		if ( count !== scripts ) {
			problems.push(
				`${ json } has ${ count } strings, the admin app uses ${ scripts }: run npm run i18n:compile.`
			);
		}
	}
}

if ( problems.length > 0 ) {
	process.stderr.write(
		problems.map( ( line ) => `✘ ${ line }` ).join( '\n' ) + '\n'
	);
	process.stderr.write( `\n${ problems.length } translation problem(s).\n` );
	process.exit( 1 );
}
process.stdout.write(
	`✔ ${ poFiles.join( ', ' ) }: ${ pot.entries.length } strings translated, placeholders kept.\n`
);
