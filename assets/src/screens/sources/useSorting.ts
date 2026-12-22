/**
 * External dependencies
 */
import { useState } from 'react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { updateSource, type SourceInfo } from '@/api/sources';
import { errorMessage } from '@/lib/errors';

/**
 * Turns an integration on or off, at once.
 *
 * @param source   Integration.
 * @param onChange Called with the integration once saved.
 */
export function useSorting(
	source: SourceInfo,
	onChange: ( source: SourceInfo ) => void
): {
	busy: boolean;
	error: string | null;
	toggle: ( enabled: boolean ) => void;
} {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );
	const toggle = async ( enabled: boolean ) => {
		setBusy( true );
		setError( null );
		try {
			onChange( await updateSource( source.id, { enabled } ) );
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'The integration could not be updated.', 'sortcapy' )
				)
			);
		} finally {
			setBusy( false );
		}
	};
	return { busy, error, toggle: ( enabled ) => void toggle( enabled ) };
}
