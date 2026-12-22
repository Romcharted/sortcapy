/**
 * External dependencies
 */
import { CircleAlert, TriangleAlert } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { useHealth } from '@/hooks/useHealth';
import { healthRows } from '../healthRows';
import { SYSTEM_URL } from './links';
import { TextLink } from './Panel';

/**
 * What is wrong with the system, and nothing when all is well: the full
 * status is in Settings.
 */
export function HealthNotice() {
	const state = useHealth();
	if ( state.status === 'loading' ) {
		return null;
	}
	const problems =
		state.status === 'success'
			? healthRows( state.health ).filter(
					( { status } ) => status === 'error' || status === 'warning'
				)
			: [];
	if ( state.status === 'success' && problems.length === 0 ) {
		return null;
	}
	const serious =
		state.status === 'error' ||
		problems.some( ( { status } ) => status === 'error' );

	return (
		<Alert
			variant={ serious ? 'destructive' : 'default' }
			data-testid="sortcapy-health-notice"
		>
			{ serious ? (
				<CircleAlert aria-hidden="true" />
			) : (
				<TriangleAlert aria-hidden="true" />
			) }
			<AlertTitle>
				{ state.status === 'error'
					? __( 'The system status could not be checked', 'sortcapy' )
					: __( 'SortCapy needs your attention', 'sortcapy' ) }
			</AlertTitle>
			<AlertDescription>
				{ state.status === 'error' && <p>{ state.message }</p> }
				{ problems.map( ( { id, name, value } ) => (
					<p key={ id }>
						{ name }: { value }
					</p>
				) ) }
				<TextLink href={ SYSTEM_URL }>
					{ __( 'See the system status', 'sortcapy' ) }
				</TextLink>
			</AlertDescription>
		</Alert>
	);
}
