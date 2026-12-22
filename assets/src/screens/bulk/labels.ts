/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { JobStatus } from '@/api/jobs';

/**
 * Label of a job status.
 *
 * @param status Status.
 */
export function statusLabel( status: JobStatus ): string {
	switch ( status ) {
		case 'running':
			return __( 'Running', 'sortcapy' );
		case 'paused':
			return __( 'Paused', 'sortcapy' );
		case 'cancelled':
			return __( 'Cancelled', 'sortcapy' );
		case 'done':
			return __( 'Done', 'sortcapy' );
		default:
			return __( 'Stopped', 'sortcapy' );
	}
}

/**
 * The WP-CLI command that runs the bulk queue without the web time limit.
 */
export const RUN_QUEUE_COMMAND =
	'wp action-scheduler run --group=sortcapy-bulk';

/**
 * Where the unit price is changed.
 */
export const SETTINGS_URL = 'admin.php?page=sortcapy-settings';

/**
 * The setup assistant.
 */
export const SETUP_URL = 'admin.php?page=sortcapy&setup=1';
