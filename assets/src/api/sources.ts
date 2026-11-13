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

/** A label the owner defined (Source API 1.8). */
export interface Flag {
	id: string;
	label: string;
	/** The yes/no statement the model reads, in English. */
	description: string;
	/** Probability of "yes" from which the label is set (0.5 to 0.99). */
	threshold: number;
	actions: string[];
	/** Values of the Source's label fields. */
	options?: Record< string, string >;
}

/** A label the screen offers to add in one click. */
export interface FlagExample {
	label: string;
	description: string;
}

export interface SourceValues {
	auto_threshold: number;
	review_floor: number;
	categories: Category[];
	options: Record< string, OptionValue >;
	/** Labels (Source API 1.8); absent from older answers. */
	flags?: Flag[];
	/** Own automatic threshold of some categories (lot 15). */
	category_thresholds?: Record< string, number >;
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
	/**
	 * Why the field does not apply now (the "Send images" group with a model
	 * that reads no image, lot 20.3); null or absent when it does.
	 */
	disabled_reason?: string | null;
}

/**
 * Group a Source is listed under in SortCapy > Sources (lot 17); custom
 * Sources have their own (lot 18 bis).
 */
export type SourceGroup =
	'forms' | 'comments' | 'community' | 'more' | 'custom';

/** What a custom Source adds to its description (lot 18 bis). */
export interface CustomInfo {
	/** What the model decides, as the owner wrote it. */
	instructions: string;
	/** The REST route that sends it items. */
	items_url: string;
	/** The ability that sends it items. */
	ability: string;
}

/** One Source (see src/Rest/SourcesController.php). */
export interface SourceInfo {
	id: string;
	label: string;
	description: string;
	/** Absent from older responses: "more". */
	group?: SourceGroup;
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
	/** Actions a label can take (Source API 1.8); empty: no labels. */
	flag_actions?: Array< { id: string; label: string } >;
	/** Fields every label carries: e-mail or URL. */
	flag_fields?: SourceField[];
	/** Labels to add in one click. */
	flag_examples?: FlagExample[];
	/** Most labels; 0 when the Source takes none. */
	max_flags?: number;
	/** A custom Source's own part; null (or absent) for the others. */
	custom?: CustomInfo | null;
}

/** Response of GET /sortcapy/v1/sources. */
export interface SourcesResponse {
	has_key: boolean;
	sources: SourceInfo[];
	rejected: Array< { id: string; reason: string } >;
}

export type SourceUpdate = Partial<
	Omit< SourceValues, 'category_thresholds' >
> & {
	enabled?: boolean;
	/** null gives a category back the Source's threshold. */
	category_thresholds?: Record< string, number | null >;
};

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

/** Name, description and instructions of a custom Source. */
export interface CustomDefinition {
	name: string;
	description: string;
	instructions: string;
}

const CUSTOM_PATH = '/sortcapy/v1/custom-sources';

/**
 * Creates a custom Source (disabled, with two categories to rename).
 * @param definition Name, description and instructions.
 * @param id         Identifier (custom_…); made from the name when empty.
 */
export function createCustomSource(
	definition: CustomDefinition,
	id = ''
): Promise< SourceInfo > {
	return apiFetch< SourceInfo >( {
		path: CUSTOM_PATH,
		method: 'POST',
		data: { ...definition, ...( id !== '' ? { new_id: id } : {} ) },
	} );
}

export function updateCustomSource(
	id: string,
	definition: Partial< CustomDefinition >
): Promise< SourceInfo > {
	return apiFetch< SourceInfo >( {
		path: `${ CUSTOM_PATH }/${ encodeURIComponent( id ) }`,
		method: 'POST',
		data: definition,
	} );
}

export function deleteCustomSource(
	id: string
): Promise< { deleted: boolean; id: string } > {
	return apiFetch< { deleted: boolean; id: string } >( {
		path: `${ CUSTOM_PATH }/${ encodeURIComponent( id ) }`,
		method: 'DELETE',
	} );
}
