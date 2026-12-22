/**
 * WordPress dependencies
 */
import type { APIFetchMiddleware, APIFetchOptions } from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import type { BulkSelection, Job, JobOperation } from '@/api/jobs';
import type { DecisionItem, ReviewAction, ReviewResult } from '@/api/review';
import {
	demoDecisions,
	demoEstimate,
	demoJob,
	demoJobs,
	demoQueue,
	demoReviewSources,
	demoStats,
} from './fixtures';
import {
	demoCalibration,
	demoModelVersions,
	demoPreview,
	demoShadowComparison,
} from './qualityFixtures';

/**
 * Demo mode: answers the requests of the dashboard, the review queue and the
 * bulk and quality screens with pre-computed data, inside the browser. Those requests
 * never reach the server, so nothing is sent to a provider and nothing on
 * the site changes. Settings, Sources and health still use the real API: they
 * only hold configuration. The server refuses the writes of the intercepted
 * routes anyway while the demo is on (src/Rest/DemoGuard.php).
 */

const NAMESPACE = '/sortcapy/v1/';

interface DemoStore {
	decisions: DecisionItem[];
	jobs: Job[];
	nextJob: number;
}

type Handler = (
	query: URLSearchParams,
	data: Record< string, unknown >,
	params: string[]
) => unknown;

/**
 * Builds the middleware with its own store (one per page load).
 */
export function createDemoMiddleware(): APIFetchMiddleware {
	const store: DemoStore = {
		decisions: demoDecisions(),
		jobs: [ demoJob() ],
		nextJob: 2,
	};

	const handlers: Array< [ string, RegExp, Handler ] > = [
		[
			'GET',
			/^stats$/,
			( query ) => demoStats( Number( query.get( 'days' ) ?? 30 ) ),
		],
		[ 'GET', /^review$/, ( query ) => demoQueue( store.decisions, query ) ],
		[ 'POST', /^review$/, ( _query, data ) => reviewDemo( store, data ) ],
		[
			'GET',
			/^calibration$/,
			( query ) =>
				demoCalibration(
					query.get( 'source' ) ?? '',
					Number( query.get( 'days' ) ?? 90 )
				),
		],
		[
			'POST',
			/^calibration\/([a-z0-9_]+)\/preview$/,
			( _query, data, params ) =>
				demoPreview( params[ 0 ] ?? '', Number( data.days ?? 90 ) ),
		],
		[
			'GET',
			/^model-versions$/,
			( query ) =>
				demoModelVersions(
					query.get( 'source' ) ?? '',
					Number( query.get( 'days' ) ?? 90 )
				),
		],
		[
			'GET',
			/^shadow-comparison$/,
			( query ) =>
				demoShadowComparison(
					query.get( 'source' ) ?? '',
					Number( query.get( 'days' ) ?? 90 )
				),
		],
		[ 'GET', /^jobs$/, () => demoJobs( store.jobs ) ],
		[
			'POST',
			/^jobs\/estimate$/,
			( _query, data ) => demoEstimate( Number( data.per_request ?? 1 ) ),
		],
		[ 'POST', /^jobs$/, ( _query, data ) => startDemoJob( store, data ) ],
		[
			'POST',
			/^jobs\/(\d+)\/(tick|pause|resume|cancel)$/,
			( _query, _data, params ) =>
				operateDemoJob(
					store,
					Number( params[ 0 ] ),
					params[ 1 ] as JobOperation
				),
		],
	];

	return ( options: APIFetchOptions, next ) => {
		const target = options.path ?? '';
		if ( ! target.startsWith( NAMESPACE ) ) {
			return next( options );
		}
		const [ path, search = '' ] = target
			.slice( NAMESPACE.length )
			.split( '?' );
		const method = ( options.method ?? 'GET' ).toUpperCase();
		for ( const [ verb, pattern, handler ] of handlers ) {
			const match = verb === method ? pattern.exec( path ?? '' ) : null;
			if ( match ) {
				const data =
					options.data && typeof options.data === 'object'
						? ( options.data as Record< string, unknown > )
						: {};
				// A copy, so that callers never share the store's objects.
				const result = handler(
					new URLSearchParams( search ),
					data,
					match.slice( 1 )
				);
				return Promise.resolve(
					JSON.parse( JSON.stringify( result ) )
				);
			}
		}
		return next( options );
	};
}

function reviewDemo(
	store: DemoStore,
	data: Record< string, unknown >
): ReviewResult {
	const action = String( data.action ?? 'confirm' ) as ReviewAction;
	const ids = Array.isArray( data.ids ) ? data.ids.map( Number ) : [];
	const label = typeof data.label === 'string' ? data.label : null;
	const results: ReviewResult[ 'results' ] = [];
	for ( const id of ids ) {
		const decision = store.decisions.find( ( entry ) => entry.id === id );
		if ( ! decision ) {
			results.push( {
				id,
				ok: false,
				code: 'sortcapy_decision_not_found',
				message: null,
				applied: null,
			} );
			continue;
		}
		if ( action === 'reclassify' ) {
			results.push( {
				id,
				ok: true,
				code: null,
				message: null,
				applied: null,
			} );
			continue;
		}
		decision.reviewed_at = new Date().toISOString().slice( 0, 19 ) + 'Z';
		decision.reviewer = { name: '', you: true };
		decision.answer = action === 'correct' ? label : decision.label;
		decision.answer_name =
			demoReviewSources()
				.find( ( source ) => source.id === decision.source )
				?.categories.find( ( entry ) => entry.id === decision.answer )
				?.label ?? decision.answer;
		results.push( {
			id,
			ok: true,
			code: null,
			message: null,
			applied: decision.applied_action,
		} );
	}
	return {
		action,
		done: results.filter( ( result ) => result.ok ).length,
		failed: results.filter( ( result ) => ! result.ok ).length,
		results,
	};
}

function startDemoJob(
	store: DemoStore,
	data: Record< string, unknown >
): Job {
	const selection = data as Partial< BulkSelection >;
	const source = String( selection.source ?? 'posts' );
	const sources = demoJobs( [] ).sources;
	const job = demoJob( {
		id: store.nextJob++,
		source,
		source_label:
			sources.find( ( entry ) => entry.id === source )?.label ?? source,
		status: 'running',
		selection: {
			status: String( selection.status ?? 'publish' ),
			after: String( selection.after ?? '' ),
			before: String( selection.before ?? '' ),
			unclassified: selection.unclassified !== false,
		},
		total: 200,
		processed: 0,
		handled: 0,
		per_request: Number( selection.per_request ?? 5 ),
		spent_tokens: 0,
		spent_nanos: 0,
		eta_seconds: 60,
		finished_at: null,
	} );
	store.jobs.unshift( job );
	return job;
}

function operateDemoJob(
	store: DemoStore,
	id: number,
	operation: JobOperation
): Job {
	const job = store.jobs.find( ( entry ) => entry.id === id ) ?? demoJob();
	if ( operation === 'pause' && job.status === 'running' ) {
		job.status = 'paused';
	} else if ( operation === 'resume' && job.status === 'paused' ) {
		job.status = 'running';
	} else if ( operation === 'cancel' ) {
		job.status = 'cancelled';
		job.finished_at = new Date().toISOString().slice( 0, 19 ) + 'Z';
	} else if ( operation === 'tick' && job.status === 'running' ) {
		// Each tick handles one simulated batch of 50 items.
		job.processed = Math.min( job.total, job.processed + 50 );
		job.handled = job.processed;
		job.spent_tokens = job.processed * 210;
		job.spent_nanos = job.processed * 8820;
		job.eta_seconds = job.processed < job.total ? 15 : null;
		if ( job.processed >= job.total ) {
			job.status = 'done';
			job.finished_at = new Date().toISOString().slice( 0, 19 ) + 'Z';
		}
	}
	return job;
}
