/**
 * Calendar days are `YYYY-MM-DD` strings, as the REST API takes them; the
 * calendar works with Date objects at local midnight.
 */

/**
 * A Date as a calendar day.
 *
 * @param date Date.
 */
export function toDay( date: Date ): string {
	const pad = ( value: number, size = 2 ) =>
		String( value ).padStart( size, '0' );
	return [
		pad( date.getFullYear(), 4 ),
		pad( date.getMonth() + 1 ),
		pad( date.getDate() ),
	].join( '-' );
}

/**
 * A calendar day as a Date, undefined when it is empty or not a date.
 *
 * @param day YYYY-MM-DD.
 */
export function fromDay( day: string ): Date | undefined {
	const parts = /^(\d{4})-(\d{2})-(\d{2})$/.exec( day );
	if ( ! parts ) {
		return undefined;
	}
	const date = new Date(
		Number( parts[ 1 ] ),
		Number( parts[ 2 ] ) - 1,
		Number( parts[ 3 ] )
	);
	return toDay( date ) === day ? date : undefined;
}
