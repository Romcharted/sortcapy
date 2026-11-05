/**
 * Readable message from an apiFetch rejection (a WP_Error body), an Error,
 * or anything else.
 *
 * @param error    Rejection value.
 * @param fallback Message used when nothing readable is found.
 */
export function errorMessage( error: unknown, fallback: string ): string {
	if ( error && typeof error === 'object' && 'message' in error ) {
		const message = ( error as { message: unknown } ).message;
		if ( typeof message === 'string' && message !== '' ) {
			return message;
		}
	}
	return fallback;
}
