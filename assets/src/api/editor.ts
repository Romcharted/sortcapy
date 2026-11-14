/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/** A term the model suggests for the content on screen. */
export interface Suggestion {
	term_id: number;
	taxonomy: string;
	/** Singular name of the taxonomy, such as "Category". */
	taxonomy_label: string;
	/** Attribute of the post in the block editor ("categories", "tags"). */
	rest_base: string;
	name: string;
	/** "Parent › Child", or the name at the top level. */
	path: string;
	/** Between 0 and 1. */
	probability: number;
	/** The term the model chose. */
	best: boolean;
}

export interface SuggestResponse {
	suggestions: Suggestion[];
	/** The model found that no offered term fits. */
	none: boolean;
	provider: string;
	model: string;
	images_sent: number;
	/** The same content was asked a moment ago: no request was sent. */
	cached: boolean;
	input_tokens?: number;
	cost_nanos: number;
	latency_ms: number;
}

/** What the editor shows, sent with each request. */
export interface Draft {
	post_id: number;
	title: string;
	excerpt: string;
	content: string;
	terms: number[];
	featured_media: number;
}

/** Why the panel cannot suggest (src/Editor/Suggester.php), or "ready". */
export type EditorStatus =
	'ready' | 'off' | 'demo' | 'no_key' | 'paused' | 'key_refused';

export interface EditorTaxonomy {
	slug: string;
	restBase: string;
	label: string;
}

/** window.sortcapyEditor, written by src/Admin/EditorAssets.php. */
export interface EditorConfig {
	status: EditorStatus;
	/** Unix time the paused requests start again, null when not paused. */
	pausedUntil: number | null;
	/** SortCapy > Settings, '' for people who cannot manage SortCapy. */
	settingsUrl: string;
	/** Who bills the requests with the WordPress AI connector, '' otherwise. */
	billedBy: string;
	/** Whether the featured image goes with a suggestion. */
	images: boolean;
	taxonomies: EditorTaxonomy[];
	estimate: {
		baseTokens: number;
		charsPerToken: number;
		textLimit: number;
		nanosPerToken: number;
		imageTokens: number | null;
	};
}

/**
 * Asks for terms.
 *
 * @param draft  Content on screen.
 * @param signal Cancels the request.
 */
export function suggestTerms(
	draft: Draft,
	signal?: AbortSignal
): Promise< SuggestResponse > {
	return apiFetch< SuggestResponse >( {
		path: '/sortcapy/v1/editor/suggest',
		method: 'POST',
		data: draft,
		signal,
	} );
}
