/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Path with a query string; empty values are left out.
 *
 * @param path   REST path.
 * @param params Query parameters.
 */
export function withQuery(
	path: string,
	params: Record< string, string | number | undefined >
): string {
	const query = new URLSearchParams();
	for ( const [ key, value ] of Object.entries( params ) ) {
		if ( value !== undefined && value !== '' ) {
			query.set( key, String( value ) );
		}
	}
	const search = query.toString();
	return search ? `${ path }?${ search }` : path;
}

/** What the queue shows about an object (see src/Sources/Preview.php). */
export interface ObjectPreview {
	title: string;
	excerpt: string;
	author: string;
	url: string;
	state: string;
}

export type DecisionStatus = 'auto' | 'suggested' | 'pending_review' | 'error';

/** One decision (see src/Review/DecisionPresenter.php). */
export interface DecisionItem {
	id: number;
	source: string;
	source_label: string;
	object_type: 'comment' | 'post' | 'user';
	object_id: number;
	context: 'realtime' | 'recheck';
	label: string | null;
	label_name: string | null;
	confidence: number | null;
	status: DecisionStatus;
	error_code: string | null;
	applied_action: string | null;
	provider: string;
	model: string;
	prompt_version: string;
	latency_ms: number | null;
	cost_nanos: number;
	/** Images read with the text (lot 20.3); the images are never shown. */
	images_sent?: number;
	created_at: string;
	reviewed_at: string | null;
	reviewed_by: number | null;
	can_review: boolean;
	object: ObjectPreview | null;
}

export interface ReviewCategory {
	id: string;
	label: string;
	action: string;
	action_label: string;
}

export interface ReviewSource {
	id: string;
	label: string;
	categories: ReviewCategory[];
}

/** Response of GET /sortcapy/v1/review. */
export interface ReviewQueue {
	items: DecisionItem[];
	total: number;
	total_pages: number;
	sources: ReviewSource[];
}

export interface QueueQuery {
	page: number;
	per_page: number;
	source?: string;
	/** blocked: spam blocked with confidence, to check what reached no one. */
	status?: '' | 'pending_review' | 'error' | 'blocked';
}

export type ReviewAction = 'confirm' | 'correct' | 'reclassify';

/** Response of POST /sortcapy/v1/review. */
export interface ReviewResult {
	action: ReviewAction;
	done: number;
	failed: number;
	results: Array< {
		id: number;
		ok: boolean;
		code: string | null;
		message: string | null;
		applied: string | null;
	} >;
}

const PATH = '/sortcapy/v1/review';

export function fetchQueue( query: QueueQuery ): Promise< ReviewQueue > {
	return apiFetch< ReviewQueue >( {
		path: withQuery( PATH, {
			page: query.page,
			per_page: query.per_page,
			source: query.source,
			status: query.status,
		} ),
	} );
}

export function review(
	action: ReviewAction,
	ids: number[],
	label?: string
): Promise< ReviewResult > {
	return apiFetch< ReviewResult >( {
		path: PATH,
		method: 'POST',
		data: label ? { action, ids, label } : { action, ids },
	} );
}
