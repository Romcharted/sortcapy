/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

export interface Category {
	id: string;
	label: string;
	description: string;
	action: string;
	/** Values of the Source's category fields (Source API 1.4). */
	options?: Record< string, string >;
}

/** Value of a Source-specific setting (Source API 1.2). */
export type OptionValue = boolean | number | string | string[];

export interface SourceValues {
	auto_threshold: number;
	review_floor: number;
	categories: Category[];
	options: Record< string, OptionValue >;
}

/** A Source-specific setting (see src/Sources/Field.php). */
export interface SourceField {
	id: string;
	type: 'select' | 'multiselect' | 'toggle' | 'number' | 'email' | 'url';
	label: string;
	description: string;
	default: OptionValue;
	choices: Array< { value: string; label: string; parents?: string[] } >;
	depends_on: string | null;
	/** Smallest and largest value of a number field, else null. */
	min: number | null;
	max: number | null;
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
	fields: SourceField[];
	/** Fields every category carries: e-mail or URL (Source API 1.4). */
	category_fields: SourceField[];
	/** False when the categories are the terms of a taxonomy. */
	categories_editable: boolean;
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
