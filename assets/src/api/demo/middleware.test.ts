import type { APIFetchOptions } from '@wordpress/api-fetch';
import { describe, expect, it, vi } from 'vitest';

import type { Job } from '@/api/jobs';
import type { ReviewQueue, ReviewResult } from '@/api/review';
import type { StatsReport } from '@/api/stats';
import { createDemoMiddleware } from './middleware';

function setup() {
	const middleware = createDemoMiddleware();
	const next = vi.fn( () => Promise.resolve( 'from the server' ) );
	const call = < T >( options: APIFetchOptions ) =>
		middleware( options, next ) as Promise< T >;
	return { call, next };
}

describe( 'demo middleware', () => {
	it( 'answers the dashboard without reaching the server', async () => {
		const { call, next } = setup();
		const stats = await call< StatsReport >( {
			path: '/sortcapy/v1/stats?days=7',
		} );
		expect( next ).not.toHaveBeenCalled();
		expect( stats.has_key ).toBe( true );
		expect( stats.by_day ).toHaveLength( 7 );
		expect( stats.totals.decisions ).toBeGreaterThan( 0 );
	} );

	it( 'lets configuration routes through', async () => {
		const { call, next } = setup();
		for ( const options of [
			{ path: '/sortcapy/v1/settings' },
			{ path: '/sortcapy/v1/sources' },
			{ path: '/sortcapy/v1/health' },
			{ path: '/sortcapy/v1/onboarding', method: 'POST' },
			{ path: '/wp/v2/users/me' },
		] ) {
			await expect( call( options ) ).resolves.toBe( 'from the server' );
		}
		expect( next ).toHaveBeenCalledTimes( 5 );
	} );

	it( 'simulates a review in memory only', async () => {
		const { call, next } = setup();
		const queue = await call< ReviewQueue >( {
			path: '/sortcapy/v1/review?page=1&per_page=20',
		} );
		expect( queue.items.length ).toBeGreaterThan( 1 );
		const first = queue.items[ 0 ]!;

		const result = await call< ReviewResult >( {
			path: '/sortcapy/v1/review',
			method: 'POST',
			data: { action: 'confirm', ids: [ first.id ] },
		} );
		expect( result.done ).toBe( 1 );

		const after = await call< ReviewQueue >( {
			path: '/sortcapy/v1/review?page=1&per_page=20',
		} );
		expect( after.items.map( ( item ) => item.id ) ).not.toContain(
			first.id
		);
		expect( next ).not.toHaveBeenCalled();
	} );

	it( 'lists the spam blocked with confidence', async () => {
		const { call } = setup();
		const blocked = await call< ReviewQueue >( {
			path: '/sortcapy/v1/review?page=1&per_page=20&status=blocked',
		} );
		expect( blocked.items ).not.toHaveLength( 0 );
		expect(
			blocked.items.every( ( item ) => item.applied_action === 'spam' )
		).toBe( true );
	} );

	it( 'runs a simulated bulk job to the end', async () => {
		const { call, next } = setup();
		const job = await call< Job >( {
			path: '/sortcapy/v1/jobs',
			method: 'POST',
			data: { source: 'posts', status: 'publish', per_request: 5 },
		} );
		expect( job.status ).toBe( 'running' );

		let current = job;
		for ( let i = 0; i < 10 && current.status === 'running'; i++ ) {
			current = await call< Job >( {
				path: `/sortcapy/v1/jobs/${ job.id }/tick`,
				method: 'POST',
			} );
		}
		expect( current.status ).toBe( 'done' );
		expect( current.processed ).toBe( current.total );
		expect( next ).not.toHaveBeenCalled();
	} );

	it( 'returns copies, never the store itself', async () => {
		const { call } = setup();
		const first = await call< ReviewQueue >( {
			path: '/sortcapy/v1/review',
		} );
		first.items[ 0 ]!.label = 'changed';
		const second = await call< ReviewQueue >( {
			path: '/sortcapy/v1/review',
		} );
		expect( second.items[ 0 ]!.label ).not.toBe( 'changed' );
	} );
} );
