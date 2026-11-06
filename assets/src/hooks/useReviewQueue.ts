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
 * Loads one page of the review queue, again whenever the query changes or
 * reload() is called. The previous page stays visible while the next loads.
 *
 * @param query Page, size and filters.
 */
export function useReviewQueue( query: QueueQuery ): {
	state: QueueState;
	reload: () => void;
} {
	const [ state, setState ] = useState< QueueState >( {
		status: 'loading',
	} );
	const [ version, setVersion ] = useState( 0 );
	const { page, per_page: perPage, source, status } = query;

	useEffect( () => {
		let cancelled = false;
		setState( ( current ) => ( {
			status: 'loading',
			data: current.data,
		} ) );
		fetchQueue( { page, per_page: perPage, source, status } )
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
							__(
								'The review queue could not be loaded.',
								'sortcapy'
							)
						),
						data: current.data,
					} ) );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ page, perPage, source, status, version ] );

	const reload = useCallback( () => setVersion( ( v ) => v + 1 ), [] );

	return { state, reload };
}
