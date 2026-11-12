/**
 * External dependencies
 */
import { CircleAlert } from 'lucide-react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { BreakerState } from '@/api/settings';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';

/**
 * Time of day at which calls resume, in the admin's locale.
 *
 * @param until Unix time.
 */
function timeOf( until: number ): string {
	const lang =
		typeof document !== 'undefined'
			? document.documentElement.lang || undefined
			: undefined;
	return new Intl.DateTimeFormat( lang, {
		hour: '2-digit',
		minute: '2-digit',
	} ).format( new Date( until * 1000 ) );
}

/**
 * "The provider refused the key": SortCapy paused its calls for a few
 * minutes, and saving a key or the settings resumes them.
 *
 * @param root0
 * @param root0.breaker
 */
export function BreakerAlert( { breaker }: { breaker: BreakerState } ) {
	if ( ! breaker.key_refused || breaker.until === null ) {
		return null;
	}
	return (
		<Alert variant="destructive" data-testid="sortcapy-breaker-alert">
			<CircleAlert aria-hidden="true" />
			<AlertTitle>
				{ sprintf(
					/* translators: %s: provider name. */
					__( '%s refused the API key or the account', 'sortcapy' ),
					breaker.provider ?? __( 'The provider', 'sortcapy' )
				) }
			</AlertTitle>
			<AlertDescription>
				{ sprintf(
					/* translators: %s: time of day. */
					__(
						'Spam checks and sorting are paused until %s so that visitors do not wait for a refused request; new items wait for moderation meanwhile. Check the key, the credit and the permissions, then save: saving resumes the requests at once.',
						'sortcapy'
					),
					breaker.until_label ?? timeOf( breaker.until )
				) }
			</AlertDescription>
		</Alert>
	);
}
