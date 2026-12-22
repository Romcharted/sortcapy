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
import { fetchSettings, type Settings } from '@/api/settings';
import { errorMessage } from '@/lib/errors';

export type SettingsState =
	| { status: 'loading' }
	| { status: 'error'; message: string }
	| { status: 'success'; settings: Settings };

/**
 * Loads the settings once, and lets mutations replace them with the
 * response of the server (every route answers with the full settings).
 */
export function useSettings(): {
	state: SettingsState;
	reload: () => void;
	replace: ( settings: Settings ) => void;
} {
	const [ state, setState ] = useState< SettingsState >( {
		status: 'loading',
	} );
	const [ version, setVersion ] = useState( 0 );

	useEffect( () => {
		let cancelled = false;
		setState( { status: 'loading' } );
		fetchSettings()
			.then( ( settings ) => {
				if ( ! cancelled ) {
					setState( { status: 'success', settings } );
				}
			} )
			.catch( ( error: unknown ) => {
				if ( ! cancelled ) {
					setState( {
						status: 'error',
						message: errorMessage(
							error,
							__(
								'The settings could not be loaded.',
								'sortcapy'
							)
						),
					} );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ version ] );

	const reload = useCallback( () => setVersion( ( v ) => v + 1 ), [] );

	const replace = useCallback( ( settings: Settings ) => {
		setState( { status: 'success', settings } );
	}, [] );

	return { state, reload, replace };
}
