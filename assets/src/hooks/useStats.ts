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
import { fetchStats, type StatsReport } from '@/api/stats';
import { errorMessage } from '@/lib/errors';

export type StatsState =
	| { status: 'loading'; report?: StatsReport }
	| { status: 'error'; message: string }
	| { status: 'success'; report: StatsReport };

/**
 * Loads the figures of the Overview for a period, again when it changes. The
 * previous figures stay visible while the next load.
 *
 * @param days Number of days, today included.
 */
export function useStats( days: number ): {
	state: StatsState;
	reload: () => void;
} {
	const [ state, setState ] = useState< StatsState >( {
		status: 'loading',
	} );
	const [ version, setVersion ] = useState( 0 );

	useEffect( () => {
		let cancelled = false;
		setState( ( current ) => ( {
			status: 'loading',
			report: current.status === 'error' ? undefined : current.report,
		} ) );
		fetchStats( days )
			.then( ( report ) => {
				if ( ! cancelled ) {
					setState( { status: 'success', report } );
				}
			} )
			.catch( ( error: unknown ) => {
				if ( ! cancelled ) {
					setState( {
						status: 'error',
						message: errorMessage(
							error,
							__(
								'The statistics could not be loaded.',
								'sortcapy'
							)
						),
					} );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ days, version ] );

	const reload = useCallback( () => setVersion( ( v ) => v + 1 ), [] );
	return { state, reload };
}
