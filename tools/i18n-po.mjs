/**
 * Minimal reader of gettext catalogues (.pot / .po), shared by the
 * translation tools. No dependency: the format WP-CLI writes is regular.
 *
 * An entry: { context, id, plural, strings: string[], flags: string[],
 * references: string[] }. The header (empty msgid) is returned apart.
 */
import { readFileSync } from 'node:fs';

function unquote( line ) {
	return JSON.parse( line.trim() );
}

/**
 * Parses a catalogue.
 *
 * @param {string} path File path.
 * @return {{header: string, entries: Array<object>}} Header and entries.
 */
export function readCatalogue( path ) {
	const lines = readFileSync( path, 'utf8' ).split( '\n' );
	const entries = [];
	let entry = null;
	let field = null;

	const flush = () => {
		if ( entry && entry.id !== undefined ) {
			entries.push( entry );
		}
		entry = null;
		field = null;
	};

	for ( const raw of lines ) {
		const line = raw.trimEnd();
		if ( line === '' ) {
			flush();
			continue;
		}
		entry ??= { flags: [], references: [], strings: [], comments: [] };
		if ( line.startsWith( '#,' ) ) {
			entry.flags.push(
				...line
					.slice( 2 )
					.split( ',' )
					.map( ( flag ) => flag.trim() )
			);
		} else if ( line.startsWith( '#:' ) ) {
			entry.references.push( ...line.slice( 2 ).trim().split( /\s+/ ) );
		} else if ( line.startsWith( '#' ) ) {
			entry.comments.push( line );
		} else if ( line.startsWith( 'msgctxt ' ) ) {
			entry.context = unquote( line.slice( 8 ) );
			field = 'context';
		} else if ( line.startsWith( 'msgid_plural ' ) ) {
			entry.plural = unquote( line.slice( 13 ) );
			field = 'plural';
		} else if ( line.startsWith( 'msgid ' ) ) {
			entry.id = unquote( line.slice( 6 ) );
			field = 'id';
		} else if ( line.startsWith( 'msgstr[' ) ) {
			const index = Number( line.slice( 7, line.indexOf( ']' ) ) );
			entry.strings[ index ] = unquote(
				line.slice( line.indexOf( ']' ) + 1 )
			);
			field = index;
		} else if ( line.startsWith( 'msgstr ' ) ) {
			entry.strings[ 0 ] = unquote( line.slice( 7 ) );
			field = 0;
		} else if ( line.startsWith( '"' ) && field !== null ) {
			if ( typeof field === 'number' ) {
				entry.strings[ field ] += unquote( line );
			} else {
				entry[ field ] += unquote( line );
			}
		}
	}
	flush();

	const headerIndex = entries.findIndex(
		( item ) => item.id === '' && item.context === undefined
	);
	const header = headerIndex >= 0 ? entries[ headerIndex ].strings[ 0 ] : '';
	if ( headerIndex >= 0 ) {
		entries.splice( headerIndex, 1 );
	}
	return { header, entries };
}

/**
 * Unique key of an entry: context and singular.
 *
 * @param {Object} entry Entry.
 * @return {string} Key.
 */
export function keyOf( entry ) {
	return ( entry.context ? entry.context + '\u0004' : '' ) + entry.id;
}

/**
 * printf placeholders of a string, sorted (%s, %1$d, %%…).
 *
 * @param {string} text Text.
 * @return {string[]} Placeholders.
 */
export function placeholders( text ) {
	return (
		text.match( /%(?:\d+\$)?[-+ 0#]*\d*(?:\.\d+)?[bcdeEfFgGosuxX%]/g ) ?? []
	)
		.filter( ( token ) => token !== '%%' )
		.sort();
}
