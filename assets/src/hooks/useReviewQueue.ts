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
import { fetchQueue, type QueueQuery, type ReviewQueue } from '@/api/review';
import { errorMessage } from '@/lib/errors';

export type QueueState =
	| { status: 'loading'; data?: ReviewQueue }
	| { status: 'error'; message: string; data?: ReviewQueue }
	| { status: 'success'; data: ReviewQueue };

/**
 * Loads one page of the review queue or of the history, again whenever the
 * query changes or reload() is called. The previous page stays visible
 * while the next loads.
 *
 * @param query Page, size, filters and order.
 */
export function useReviewQueue( query: QueueQuery ): {
	state: QueueState;
	reload: () => void;
} {
	const [ state, setState ] = useState< QueueState >( {
		status: 'loading',
	} );
	const [ version, setVersion ] = useState( 0 );
	// A plain object: its text is what tells two queries apart.
	const key = JSON.stringify( query );

	useEffect( () => {
		let cancelled = false;
		setState( ( current ) => ( {
			status: 'loading',
			data: current.data,
		} ) );
		fetchQueue( JSON.parse( key ) as QueueQuery )
			.then( ( data ) => {
				if ( ! cancelled ) {
					setState( { status: 'success', data } );
				}
			} )
			.catch( ( error: unknown ) => {
				if ( ! cancelled ) {
					setState( ( current ) => ( {
						status: 'error',
						message: errorMessage(
							error,
							__( 'The items could not be loaded.', 'sortcapy' )
						),
						data: current.data,
					} ) );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ key, version ] );

	const reload = useCallback( () => setVersion( ( v ) => v + 1 ), [] );

	return { state, reload };
}
