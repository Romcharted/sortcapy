/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/** Answers to "How did you hear about SortCapy?" (src/Usage/UsageStore.php). */
export const HEARD = [
	'wordpress_org',
	'search',
	'ai_assistant',
	'article',
	'social',
	'video',
	'friend',
	'other',
] as const;

export type Heard = ( typeof HEARD )[ number ];

/** Response of /sortcapy/v1/usage (src/Rest/UsageController.php). */
export interface UsageState {
	/** Whether this site shares anonymous statistics: off by default. */
	enabled: boolean;
	heard: Heard | '';
	/** Where a summary goes. */
	endpoint: string;
	/** The whole body of a summary sent now. */
	preview: Record< string, unknown >;
}

export function fetchUsage(): Promise< UsageState > {
	return apiFetch< UsageState >( { path: '/sortcapy/v1/usage' } );
}

export function saveUsage(
	update: Partial< Pick< UsageState, 'enabled' | 'heard' > >
): Promise< UsageState > {
	return apiFetch< UsageState >( {
		path: '/sortcapy/v1/usage',
		method: 'POST',
		data: update,
	} );
}
