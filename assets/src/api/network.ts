/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import type { BulkSelection, BulkSource, JobStatus } from '@/api/jobs';
import type { KeyTestResult, ProviderId, ProviderInfo } from '@/api/settings';

/** One site of GET /sortcapy/v1/network/sites (src/Multisite/NetworkOverview.php). */
export interface NetworkSite {
	id: number;
	name: string;
	url: string;
	admin_url: string;
	/** SortCapy is active on the site (network-wide or on the site alone). */
	active: boolean;
	/** The site has its SortCapy tables. */
	installed: boolean;
	provider: { id: string; label: string } | null;
	demo: boolean;
	has_key: boolean;
	/** The key comes from a wp-config.php constant, shared by the network. */
	network_key: boolean;
	/**
	 * Where the key of the provider in use comes from: the site's own
	 * (`database`), the network key, a wp-config.php constant, the WordPress
	 * AI connector, or none.
	 */
	key_source: 'constant' | 'database' | 'network' | 'connector' | 'none';
	/** What the site spent in the period, in nano-dollars. */
	cost_nanos: number;
	/** Sources with at least one decision in the period. */
	sources: number;
	decisions: number;
	/** Items waiting in the review queue. */
	to_review: number;
}

export interface NetworkSitesResponse {
	sites: NetworkSite[];
	total: number;
	days: number;
}

export function fetchNetworkSites( query: {
	page: number;
	per_page: number;
	search?: string;
} ): Promise< NetworkSitesResponse > {
	const params = new URLSearchParams( {
		page: String( query.page ),
		per_page: String( query.per_page ),
	} );
	if ( query.search ) {
		params.set( 'search', query.search );
	}
	return apiFetch< NetworkSitesResponse >( {
		path: `/sortcapy/v1/network/sites?${ params.toString() }`,
	} );
}

/** Response of GET /sortcapy/v1/network/settings (src/Rest/NetworkSettingsController.php). */
export interface NetworkSettings {
	/** Provider the network key serves. */
	provider: ProviderId;
	/** The network has a key for that provider: sites without one use it. */
	active: boolean;
	/** On this screen, a key stored for the network reads as `database`. */
	providers: ProviderInfo[];
}

export interface NetworkSettingsUpdate {
	provider?: ProviderId;
	model?: string;
	/** Write-only: never returned. */
	api_key?: string;
	account_id?: string;
}

const SETTINGS_PATH = '/sortcapy/v1/network/settings';

export function fetchNetworkSettings(): Promise< NetworkSettings > {
	return apiFetch< NetworkSettings >( { path: SETTINGS_PATH } );
}

export function saveNetworkSettings(
	update: NetworkSettingsUpdate
): Promise< NetworkSettings > {
	return apiFetch< NetworkSettings >( {
		path: SETTINGS_PATH,
		method: 'POST',
		data: update,
	} );
}

export function deleteNetworkKey(
	provider: ProviderId
): Promise< NetworkSettings > {
	return apiFetch< NetworkSettings >( {
		path: `${ SETTINGS_PATH }/key?provider=${ encodeURIComponent(
			provider
		) }`,
		method: 'DELETE',
	} );
}

export function testNetworkKey( request: {
	provider: ProviderId;
	model?: string;
	api_key?: string;
	account_id?: string;
} ): Promise< KeyTestResult > {
	return apiFetch< KeyTestResult >( {
		path: `${ SETTINGS_PATH }/test-key`,
		method: 'POST',
		data: request,
	} );
}

/** State of a site in a network run (src/Multisite/SiteRun.php). */
export type SiteRunState =
	| 'queued'
	| 'estimated'
	| 'empty'
	| 'unavailable'
	| 'busy'
	| 'error'
	| 'starting'
	| 'started'
	| 'cancelled';

/** State of a network run, read from its sites. */
export type NetworkRunState =
	'estimating' | 'ready' | 'running' | 'paused' | 'done' | 'cancelled';

export interface NetworkRunSite {
	id: number;
	name: string;
	url: string;
	/** The site's own Bulk screen. */
	bulk_url: string;
	state: SiteRunState;
	count: number;
	low_nanos: number;
	high_nanos: number;
	error: string;
	job: {
		id: number;
		status: JobStatus;
		total: number;
		handled: number;
		failed: number;
		spent_nanos: number;
		stalled: boolean;
		error_message: string | null;
	} | null;
}

export interface NetworkRun {
	id: number;
	source: string;
	selection: Omit< BulkSelection, 'source' | 'per_request' >;
	per_request: number;
	state: NetworkRunState;
	/** Sites whose estimate is ready to start. */
	startable: number;
	created_at: string;
	started_at: string | null;
	sites: NetworkRunSite[];
	totals: {
		sites: number;
		count: number;
		low_nanos: number;
		high_nanos: number;
		spent_nanos: number;
		handled: number;
		total: number;
	};
}

export interface NetworkBulkResponse {
	sources: BulkSource[];
	latest: NetworkRun | null;
	history: Array< {
		id: number;
		source: string;
		state: 'estimating' | 'started' | 'cancelled';
		sites: number;
		created_at: string;
	} >;
	max_sites: number;
}

export type NetworkRunOperation =
	'start' | 'tick' | 'pause' | 'resume' | 'cancel';

const BULK_PATH = '/sortcapy/v1/network/bulk';

/**
 * Whether the run still needs the screen to wake the sites' queues.
 *
 * @param run Run.
 */
export function isRunMoving( run: NetworkRun ): boolean {
	return run.state === 'estimating' || run.state === 'running';
}

export function fetchNetworkBulk(): Promise< NetworkBulkResponse > {
	return apiFetch< NetworkBulkResponse >( { path: BULK_PATH } );
}

export function createNetworkRun(
	selection: BulkSelection & { sites: number[] }
): Promise< NetworkRun > {
	return apiFetch< NetworkRun >( {
		path: `${ BULK_PATH }/runs`,
		method: 'POST',
		data: selection,
	} );
}

export function fetchNetworkRun( id: number ): Promise< NetworkRun > {
	return apiFetch< NetworkRun >( { path: `${ BULK_PATH }/runs/${ id }` } );
}

export function operateNetworkRun(
	id: number,
	operation: NetworkRunOperation
): Promise< NetworkRun > {
	return apiFetch< NetworkRun >( {
		path: `${ BULK_PATH }/runs/${ id }/${ operation }`,
		method: 'POST',
	} );
}
