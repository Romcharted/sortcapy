/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

export interface Category {
	id: string;
	label: string;
	description: string;
	action: string;
}

export interface SourceValues {
	auto_threshold: number;
	review_floor: number;
	categories: Category[];
}

/** One Source (see src/Rest/SourcesController.php). */
export interface SourceInfo {
	id: string;
	label: string;
	description: string;
	available: boolean;
	missing: Array< { plugin: string; message: string } >;
	enabled: boolean;
	settings: SourceValues;
	defaults: SourceValues;
	outcomes: Array< { id: string; label: string } >;
}

/** Response of GET /sortcapy/v1/sources. */
export interface SourcesResponse {
	has_key: boolean;
	sources: SourceInfo[];
	rejected: Array< { id: string; reason: string } >;
}

export type SourceUpdate = Partial< SourceValues > & { enabled?: boolean };

const PATH = '/sortcapy/v1/sources';

export function fetchSources(): Promise< SourcesResponse > {
	return apiFetch< SourcesResponse >( { path: PATH } );
}

export function updateSource(
	id: string,
	update: SourceUpdate
): Promise< SourceInfo > {
	return apiFetch< SourceInfo >( {
		path: `${ PATH }/${ encodeURIComponent( id ) }`,
		method: 'POST',
		data: update,
	} );
}

export function resetSource( id: string ): Promise< SourceInfo > {
	return apiFetch< SourceInfo >( {
		path: `${ PATH }/${ encodeURIComponent( id ) }/reset`,
		method: 'POST',
	} );
}
