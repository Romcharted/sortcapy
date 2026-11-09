/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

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
