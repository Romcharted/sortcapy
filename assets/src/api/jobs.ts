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
}

export interface Job {
	id: number;
	source: string;
	source_label: string;
	status: JobStatus;
	selection: Omit< BulkSelection, 'source' >;
	total: number;
	processed: number;
	skipped: number;
	failed: number;
	handled: number;
	batch_size: number;
	/** When the next batch may run after a rate limit (ISO 8601), or null. */
	next_allowed_at: string | null;
	estimate: { low_nanos: number; high_nanos: number } | null;
	spent_tokens: number;
	spent_nanos: number;
	last_error: string | null;
	error_message: string | null;
	/** No progress for two minutes while not waiting: the queue may not run. */
	stalled: boolean;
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
