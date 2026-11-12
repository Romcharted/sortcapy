/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import type { BreakerState } from './settings';

/** Response of GET /sortcapy/v1/health (see src/Rest/HealthController.php). */
export interface Health {
	plugin_version: string;
	api_version: string;
	wordpress_version: string;
	php_version: string;
	requirements: {
		wordpress: string;
		php: string;
	};
	action_scheduler: {
		ready: boolean;
		version: string | null;
		source: string | null;
		copies: number;
	};
	/** Calls to the provider paused after failures or a refused key. */
	breaker: BreakerState;
}

export function fetchHealth(): Promise< Health > {
	return apiFetch< Health >( { path: '/sortcapy/v1/health' } );
}
