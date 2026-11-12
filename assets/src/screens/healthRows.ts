/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Health } from '@/api/health';
import { compareVersions } from '@/lib/version';

export type CheckStatus = 'ok' | 'warning' | 'error' | 'info';

export interface HealthRow {
	id: string;
	name: string;
	value: string;
	status: CheckStatus;
}

/**
 * Turns the /health response into the rows of the status table.
 * @param health
 */
export function healthRows( health: Health ): HealthRow[] {
	const scheduler = health.action_scheduler;
	const atLeast = ( version: string, minimum: string ): CheckStatus =>
		compareVersions( version, minimum ) >= 0 ? 'ok' : 'error';

	return [
		{
			id: 'plugin',
			name: __( 'SortCapy version', 'sortcapy' ),
			value: health.plugin_version,
			status: 'info',
		},
		{
			id: 'api',
			name: __( 'Source API version', 'sortcapy' ),
			value: health.api_version,
			status: 'info',
		},
		{
			id: 'wordpress',
			name: __( 'WordPress version', 'sortcapy' ),
			value: health.wordpress_version,
			status: atLeast(
				health.wordpress_version,
				health.requirements.wordpress
			),
		},
		{
			id: 'php',
			name: __( 'PHP version', 'sortcapy' ),
			value: health.php_version,
			status: atLeast( health.php_version, health.requirements.php ),
		},
		{
			id: 'action-scheduler',
			name: __( 'Action Scheduler', 'sortcapy' ),
			value: scheduler.ready
				? sprintf(
						/* translators: %s: Action Scheduler version. */
						__( 'Ready (%s)', 'sortcapy' ),
						scheduler.version ?? '?'
					)
				: __( 'Not initialised', 'sortcapy' ),
			status: scheduler.ready ? 'ok' : 'error',
		},
		{
			id: 'action-scheduler-source',
			name: __( 'Action Scheduler provided by', 'sortcapy' ),
			value: scheduler.source
				? sprintf(
						/* translators: 1: plugin name, 2: number of bundled copies. */
						__( '%1$s (%2$d copies registered)', 'sortcapy' ),
						scheduler.source,
						scheduler.copies
					)
				: __( 'Unknown', 'sortcapy' ),
			status: 'info',
		},
		providerRow( health ),
	];
}

/**
 * Calls to the provider: running, paused after failures, or stopped for a
 * few minutes because the key was refused.
 *
 * @param health Health report.
 */
function providerRow( health: Health ): HealthRow {
	const breaker = health.breaker;
	const name = __( 'Provider calls', 'sortcapy' );
	if ( ! breaker?.open ) {
		return {
			id: 'provider',
			name,
			value: __( 'Running', 'sortcapy' ),
			status: 'ok',
		};
	}
	// The site's time, as in the admin notice and Site Health.
	let until = breaker.until_label ?? '';
	if ( until === '' && breaker.until !== null ) {
		until = new Intl.DateTimeFormat(
			document.documentElement.lang || undefined,
			{ hour: '2-digit', minute: '2-digit' }
		).format( new Date( breaker.until * 1000 ) );
	}
	return {
		id: 'provider',
		name,
		value: breaker.key_refused
			? sprintf(
					/* translators: 1: provider name, 2: time of day. */
					__(
						'Paused until %2$s: %1$s refused the API key. Fix it in Settings.',
						'sortcapy'
					),
					breaker.provider ?? __( 'the provider', 'sortcapy' ),
					until
				)
			: sprintf(
					/* translators: %s: time of day. */
					__( 'Paused until %s after provider errors', 'sortcapy' ),
					until
				),
		status: breaker.key_refused ? 'error' : 'warning',
	};
}

export function statusLabel( status: CheckStatus ): string {
	switch ( status ) {
		case 'ok':
			return __( 'OK', 'sortcapy' );
		case 'warning':
			return __( 'Warning', 'sortcapy' );
		case 'error':
			return __( 'Error', 'sortcapy' );
		default:
			return __( 'Info', 'sortcapy' );
	}
}
