/**
 * External dependencies
 */
import { useEffect } from 'react';

/**
 * Makes the browser ask before the page is left with unsaved changes.
 *
 * @param dirty Whether changes wait to be saved.
 */
export function useLeaveWarning( dirty: boolean ): void {
	useEffect( () => {
		if ( ! dirty ) {
			return undefined;
		}
		const warn = ( event: BeforeUnloadEvent ) => event.preventDefault();
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );
}
