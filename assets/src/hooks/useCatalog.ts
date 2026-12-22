/**
 * External dependencies
 */
import { useCallback, useEffect, useState } from 'react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { fetchCatalog, type CatalogResponse } from '@/api/catalog';
import { errorMessage } from '@/lib/errors';

export type CatalogState =
	| { status: 'loading' }
	| { status: 'error'; message: string }
	| { status: 'success'; data: CatalogResponse };

/**
 * Plugins by other developers, and what the user may install. Reloading
 * keeps the current list on the screen.
 */
export function useCatalog(): {
	state: CatalogState;
	reload: () => Promise< void >;
} {
	const [ state, setState ] = useState< CatalogState >( {
		status: 'loading',
	} );

	const reload = useCallback( async () => {
		try {
			const data = await fetchCatalog();
			setState( { status: 'success', data } );
		} catch ( error: unknown ) {
			setState( {
				status: 'error',
				message: errorMessage(
					error,
					__( 'The list could not be loaded.', 'sortcapy' )
				),
			} );
		}
	}, [] );

	useEffect( () => {
		void reload();
	}, [ reload ] );

	return { state, reload };
}
