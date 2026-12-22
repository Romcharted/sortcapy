/**
 * Parameters of the address of the page. The tab and the filters live
 * there, so that a link or a reload opens the same view.
 */

/**
 * A parameter, '' when it is missing.
 *
 * @param name Name.
 */
export function urlParam( name: string ): string {
	return new URLSearchParams( window.location.search ).get( name ) ?? '';
}

/**
 * Writes parameters without a new entry in the history; an empty value
 * removes its parameter.
 *
 * @param values Values by name.
 */
export function setUrlParams( values: Record< string, string > ): void {
	const url = new URL( window.location.href );
	for ( const [ name, value ] of Object.entries( values ) ) {
		if ( value ) {
			url.searchParams.set( name, value );
		} else {
			url.searchParams.delete( name );
		}
	}
	window.history.replaceState( null, '', url.toString() );
}
