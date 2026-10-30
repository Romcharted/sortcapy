/**
 * Compares two dotted version strings ("7.1.4" vs "6.9").
 * Non-numeric suffixes ("8.3.6-1ubuntu") are ignored.
 *
 * @param a
 * @param b
 * @return Negative if a < b, zero if equal, positive if a > b.
 */
export function compareVersions( a: string, b: string ): number {
	const parse = ( version: string ) =>
		version
			.split( /[^\d.]/ )[ 0 ]!
			.split( '.' )
			.map( ( part ) => Number.parseInt( part, 10 ) || 0 );
	const left = parse( a );
	const right = parse( b );
	for ( let i = 0; i < Math.max( left.length, right.length ); i++ ) {
		const diff = ( left[ i ] ?? 0 ) - ( right[ i ] ?? 0 );
		if ( diff !== 0 ) {
			return diff;
		}
	}
	return 0;
}
