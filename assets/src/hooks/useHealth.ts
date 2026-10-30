/**
 * External dependencies
 */
import { useEffect, useState } from 'react';

/**
 * Internal dependencies
 */
import { fetchHealth, type Health } from '@/api/health';

export type HealthState =
	| { status: 'loading' }
	| { status: 'error'; message: string }
	| { status: 'success'; health: Health };

export function useHealth(): HealthState {
	const [ state, setState ] = useState< HealthState >( {
		status: 'loading',
	} );

	useEffect( () => {
		let cancelled = false;
		fetchHealth()
			.then( ( health ) => {
				if ( ! cancelled ) {
					setState( { status: 'success', health } );
				}
			} )
			.catch( ( error: unknown ) => {
				if ( ! cancelled ) {
					const message =
						error && typeof error === 'object' && 'message' in error
							? String( error.message )
							: String( error );
					setState( { status: 'error', message } );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [] );

	return state;
}
