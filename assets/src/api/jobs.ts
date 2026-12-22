/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

export type JobStatus = 'running' | 'paused' | 'cancelled' | 'done' | 'failed';

export interface BulkSelection {
	source: string;
	status: string;
	after: string;
	before: string;
	unclassified: boolean;
	/** Items sent in one request (1 to MAX_PER_REQUEST). */
	per_request: number;
}

/** Most items in one request (src/Jobs/Pack.php). */
export const MAX_PER_REQUEST = 10;

/** Items per request offered in the form, the first being the default. */
export const PER_REQUEST_CHOICES = [ 5, 1, 10 ] as const;

export interface Job {
	id: number;
	source: string;
	source_label: string;
	status: JobStatus;
	selection: Omit< BulkSelection, 'source' | 'per_request' >;
	total: number;
	processed: number;
	skipped: number;
	failed: number;
	handled: number;
	batch_size: number;
	per_request: number;
	/** When the next batch may run after a rate limit (ISO 8601), or null. */
	next_allowed_at: string | null;
	estimate: { low_nanos: number; high_nanos: number } | null;
	spent_tokens: number;
	spent_nanos: number;
	last_error: string | null;
	error_message: string | null;
	/** No progress for two minutes while not waiting: the queue may not run. */
	stalled: boolean;
	/** A super admin started it from Network Admin > SortCapy > Existing content. */
	from_network?: boolean;
	eta_seconds: number | null;
	created_at: string;
	updated_at: string;
	finished_at: string | null;
}

export interface BulkSource {
	id: string;
	label: string;
	statuses: Array< { value: string; label: string } >;
}

export interface JobsResponse {
	/** Whether a provider is connected: nothing can be estimated without one. */
	has_key: boolean;
	jobs: Job[];
	sources: BulkSource[];
	/** Unit price, USD per million input tokens. */
	price: number;
}

export interface Estimate {
	count: number;
	sample_size: number;
	tokens_per_item: number;
	low_nanos: number;
	high_nanos: number;
	margin: number;
	price: number;
	sample_nanos: number;
	/** Why no sample could be measured, '' when it was. */
	error: string;
}

export type JobOperation = 'tick' | 'pause' | 'resume' | 'cancel';

/**
 * Whether a job still holds its Source.
 *
 * @param job Job.
 */
export function isActive( job: Job ): boolean {
	return job.status === 'running' || job.status === 'paused';
}

export function fetchJobs(): Promise< JobsResponse > {
	return apiFetch< JobsResponse >( { path: '/sortcapy/v1/jobs' } );
}

export function estimateJob( selection: BulkSelection ): Promise< Estimate > {
	return apiFetch< Estimate >( {
		path: '/sortcapy/v1/jobs/estimate',
		method: 'POST',
		data: selection,
	} );
}

export function startJob(
	selection: BulkSelection,
	estimate: Estimate | null
): Promise< Job > {
	return apiFetch< Job >( {
		path: '/sortcapy/v1/jobs',
		method: 'POST',
		data: {
			...selection,
			estimate:
				estimate && estimate.sample_size > 0
					? {
							low_nanos: estimate.low_nanos,
							high_nanos: estimate.high_nanos,
						}
					: null,
		},
	} );
}

export function operateJob(
	id: number,
	operation: JobOperation
): Promise< Job > {
	return apiFetch< Job >( {
		path: `/sortcapy/v1/jobs/${ id }/${ operation }`,
		method: 'POST',
	} );
}
