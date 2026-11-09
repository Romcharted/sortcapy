/**
 * External dependencies
 */
import { createContext, useContext } from 'react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatCost } from './format';

/**
 * Who bills the requests SortCapy cannot price: the name of the WordPress AI
 * connector in use (data-billed-by, src/Admin/Menu.php), '' with a SortCapy
 * key.
 */
export const BillingContext = createContext( '' );

/**
 * The connector that bills the requests, '' when SortCapy knows the price.
 */
export function useBilledBy(): string {
	return useContext( BillingContext );
}

/**
 * A cost, or who bills it when SortCapy could not price it (nothing spent
 * while the WordPress AI connector is in use).
 *
 * @param nanos    Cost in nanodollars.
 * @param billedBy Connector name, '' without one.
 */
export function costOrBilledBy( nanos: number, billedBy: string ): string {
	if ( billedBy !== '' && nanos === 0 ) {
		return sprintf(
			/* translators: %s: connector name, such as OpenAI. */
			__( 'Billed by %s', 'sortcapy' ),
			billedBy
		);
	}
	return formatCost( nanos );
}
