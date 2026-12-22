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
import {
	fetchSources,
	type SourceInfo,
	type SourcesResponse,
} from '@/api/sources';
import { errorMessage } from '@/lib/errors';

export type SourcesState =
	| { status: 'loading' }
	| { status: 'error'; message: string }
	| { status: 'success'; data: SourcesResponse };

/**
 * Loads the Sources once; mutations replace one Source with the server's
 * answer (every route answers with the full Source).
 */
export function useSources(): {
	state: SourcesState;
	reload: () => void;
	replace: ( source: SourceInfo ) => void;
	add: ( source: SourceInfo ) => void;
	remove: ( id: string ) => void;
} {
	const [ state, setState ] = useState< SourcesState >( {
		status: 'loading',
	} );
	const [ version, setVersion ] = useState( 0 );

	useEffect( () => {
		let cancelled = false;
		setState( { status: 'loading' } );
		fetchSources()
			.then( ( data ) => {
				if ( ! cancelled ) {
					setState( { status: 'success', data } );
				}
			} )
			.catch( ( error: unknown ) => {
				if ( ! cancelled ) {
					setState( {
						status: 'error',
						message: errorMessage(
							error,
							__(
								'The integrations could not be loaded.',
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

	const replace = useCallback( ( source: SourceInfo ) => {
		setState( ( current ) =>
			current.status === 'success'
				? {
						status: 'success',
						data: {
							...current.data,
							sources: current.data.sources.map( ( item ) =>
								item.id === source.id ? source : item
							),
						},
					}
				: current
		);
	}, [] );

	// A custom Source created or deleted.
	const add = useCallback( ( source: SourceInfo ) => {
		setState( ( current ) =>
			current.status === 'success'
				? {
						status: 'success',
						data: {
							...current.data,
							sources: [ ...current.data.sources, source ],
						},
					}
				: current
		);
	}, [] );

	const remove = useCallback( ( id: string ) => {
		setState( ( current ) =>
			current.status === 'success'
				? {
						status: 'success',
						data: {
							...current.data,
							sources: current.data.sources.filter(
								( item ) => item.id !== id
							),
						},
					}
				: current
		);
	}, [] );

	return { state, reload, replace, add, remove };
}
