/** Pages the Overview leads to. */
export const REVIEW_URL = 'admin.php?page=sortcapy-review';
export const HISTORY_URL = `${ REVIEW_URL }&tab=history`;
export const INTEGRATIONS_URL = 'admin.php?page=sortcapy-sources';
export const ACCURACY_URL = 'admin.php?page=sortcapy-quality';
export const SYSTEM_URL = 'admin.php?page=sortcapy-settings&section=system';
export const SETUP_URL = 'admin.php?page=sortcapy&setup=1';

/**
 * The page of one integration, where it is turned on.
 *
 * @param source Integration.
 */
export function integrationUrl( source: string ): string {
	return `${ INTEGRATIONS_URL }&source=${ encodeURIComponent( source ) }`;
}

/**
 * The history of one integration over some days.
 *
 * @param source Integration.
 * @param after  First day, YYYY-MM-DD.
 * @param before Last day.
 */
export function historyUrl(
	source: string,
	after: string,
	before: string
): string {
	return `${ HISTORY_URL }&${ new URLSearchParams( {
		source,
		after,
		before,
	} ).toString() }`;
}
