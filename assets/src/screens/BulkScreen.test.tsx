import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type { Estimate, Job, JobsResponse } from '@/api/jobs';
import { TICK_INTERVAL } from '@/screens/BulkScreen';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

function job( overrides: Partial< Job > = {} ): Job {
	return {
		id: 7,
		source: 'posts',
		source_label: 'Posts',
		status: 'running',
		selection: {
			status: 'publish',
			after: '',
			before: '',
			unclassified: true,
		},
		total: 1000,
		processed: 200,
		skipped: 0,
		failed: 0,
		handled: 200,
		batch_size: 50,
		per_request: 5,
		next_allowed_at: null,
		estimate: { low_nanos: 15750000, high_nanos: 26250000 },
		spent_tokens: 100000,
		spent_nanos: 4200000,
		last_error: null,
		error_message: null,
		stalled: false,
		eta_seconds: 600,
		created_at: '2026-11-06T17:00:00+00:00',
		updated_at: '2026-11-06T17:05:00+00:00',
		finished_at: null,
		...overrides,
	};
}

const estimate: Estimate = {
	count: 1000,
	sample_size: 25,
	tokens_per_item: 500,
	low_nanos: 15750000,
	high_nanos: 26250000,
	margin: 0.25,
	price: 0.042,
	sample_nanos: 525000,
	error: '',
};

function jobs( list: Job[] = [] ): JobsResponse {
	return {
		has_key: true,
		jobs: list,
		price: 0.042,
		sources: [
			{
				id: 'posts',
				label: 'Posts',
				statuses: [
					{ value: 'publish', label: 'Published' },
					{ value: 'all', label: 'All statuses' },
				],
			},
			{
				id: 'comments',
				label: 'Comments',
				statuses: [ { value: 'pending', label: 'Waiting' } ],
			},
		],
	};
}

type Options = { path?: string; method?: string; data?: unknown };

function respond(
	handlers: Record< string, ( options: Options ) => unknown >
) {
	mockedApiFetch.mockImplementation( ( async ( options: Options ) => {
		const key = `${ options.method ?? 'GET' } ${ options.path }`;
		const handler = handlers[ key ];
		if ( ! handler ) {
			throw new Error( `Unexpected request ${ key }` );
		}
		return handler( options );
	} ) as unknown as typeof apiFetch );
}

describe( 'BulkScreen', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
	} );

	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'estimates the cost, then starts the job', async () => {
		const started = vi.fn( () => job( { processed: 0, handled: 0 } ) );
		respond( {
			'GET /sortcapy/v1/jobs': () => jobs(),
			'POST /sortcapy/v1/jobs/estimate': () => estimate,
			'POST /sortcapy/v1/jobs': started,
			'POST /sortcapy/v1/jobs/7/tick': () => job(),
		} );
		render( <App screen="bulk" /> );

		await userEvent.click(
			await screen.findByRole( 'button', { name: 'Estimate the cost' } )
		);

		const summary = await screen.findByTestId( 'sortcapy-bulk-estimate' );
		expect( summary ).toHaveTextContent(
			'1,000 items selected. Estimated cost: $0.0158 to $0.0263.'
		);
		expect( summary ).toHaveTextContent( 'Measured on 25 of them' );
		expect(
			screen.getByRole( 'combobox', { name: 'Items per request' } )
		).toHaveTextContent( '5 (recommended)' );
		expect( mockedApiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/sortcapy/v1/jobs/estimate',
				data: {
					source: 'posts',
					status: 'publish',
					after: '',
					before: '',
					unclassified: true,
					per_request: 5,
				},
			} )
		);

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Check 1,000 items' } )
		);

		expect( started ).toHaveBeenCalledWith(
			expect.objectContaining( {
				data: expect.objectContaining( {
					source: 'posts',
					estimate: { low_nanos: 15750000, high_nanos: 26250000 },
				} ),
			} )
		);
		expect(
			await screen.findByTestId( 'sortcapy-bulk-job-7' )
		).toBeVisible();
		expect( screen.getByRole( 'progressbar' ) ).toHaveAttribute(
			'aria-valuenow',
			'0'
		);
	} );

	it( 'ticks a running job while the screen is open', async () => {
		vi.useFakeTimers( { shouldAdvanceTime: true } );
		const tick = vi.fn( () =>
			job( {
				status: 'done',
				processed: 1000,
				handled: 1000,
				eta_seconds: null,
			} )
		);
		respond( {
			'GET /sortcapy/v1/jobs': () => jobs( [ job() ] ),
			'POST /sortcapy/v1/jobs/7/tick': tick,
		} );
		render( <App screen="bulk" /> );

		expect(
			await screen.findByTestId( 'sortcapy-bulk-progress' )
		).toHaveTextContent( '200 of 1,000 handled' );
		expect( screen.getByText( /About 10 minutes left/ ) ).toBeVisible();

		await act( async () => {
			await vi.advanceTimersByTimeAsync( TICK_INTERVAL + 10 );
		} );

		await waitFor( () => expect( tick ).toHaveBeenCalledTimes( 1 ) );
		await waitFor( () =>
			expect(
				screen.queryByTestId( 'sortcapy-bulk-job-7' )
			).not.toBeInTheDocument()
		);
		expect(
			screen.getByRole( 'table', { name: 'Latest jobs' } )
		).toHaveTextContent( '1,000 of 1,000' );
	} );

	it( 'asks for a provider before anything else', async () => {
		respond( {
			'GET /sortcapy/v1/jobs': () => ( { ...jobs(), has_key: false } ),
		} );
		render( <App screen="bulk" /> );

		const card = await screen.findByTestId( 'sortcapy-bulk-no-key' );
		expect( card ).toHaveTextContent( 'Connect a provider first' );
		expect(
			screen.queryByRole( 'button', { name: 'Estimate the cost' } )
		).toBeNull();
	} );

	it( 'pauses a job and offers to resume it', async () => {
		respond( {
			'GET /sortcapy/v1/jobs': () => jobs( [ job() ] ),
			'POST /sortcapy/v1/jobs/7/tick': () => job(),
			'POST /sortcapy/v1/jobs/7/pause': () => job( { status: 'paused' } ),
		} );
		render( <App screen="bulk" /> );

		await userEvent.click(
			await screen.findByRole( 'button', { name: 'Pause' } )
		);

		expect(
			await screen.findByRole( 'button', { name: 'Resume' } )
		).toBeVisible();
		expect( screen.getByTestId( 'sortcapy-bulk-job-7' ) ).toHaveAttribute(
			'data-status',
			'paused'
		);
		expect(
			screen.getByText( /A job is already running or paused/ )
		).toBeVisible();
	} );

	it( 'explains a stopped job and a stalled queue', async () => {
		respond( {
			'GET /sortcapy/v1/jobs': () =>
				jobs( [
					job( {
						status: 'failed',
						last_error: 'authentication',
						error_message: 'OpenRouter rejected this API key.',
					} ),
					job( {
						id: 6,
						source: 'comments',
						source_label: 'Comments',
						stalled: true,
					} ),
				] ),
			'POST /sortcapy/v1/jobs/6/tick': () =>
				job( { id: 6, source: 'comments', stalled: true } ),
		} );
		render( <App screen="bulk" /> );

		expect(
			await screen.findByText( 'OpenRouter rejected this API key.' )
		).toBeVisible();
		expect(
			screen.getByTestId( 'sortcapy-bulk-stalled' )
		).toHaveTextContent( 'wp action-scheduler run --group=sortcapy-bulk' );
	} );

	it( 'shows why an estimate failed', async () => {
		respond( {
			'GET /sortcapy/v1/jobs': () => jobs(),
			'POST /sortcapy/v1/jobs/estimate': () => {
				throw { message: 'No API key is set for this provider.' };
			},
		} );
		render( <App screen="bulk" /> );

		await userEvent.click(
			await screen.findByRole( 'button', { name: 'Estimate the cost' } )
		);

		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			'No API key is set for this provider.'
		);
		expect(
			screen.queryByRole( 'button', { name: /^Check [0-9]/ } )
		).not.toBeInTheDocument();
	} );
} );
