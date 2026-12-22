import { describe, expect, it } from 'vitest';

import { demoStats } from '@/api/demo/fixtures';
import type { SourceStats, StatsReport } from '@/api/stats';
import { chartSeries, dayVolumes, integrationVolumes } from './overview';

function source( id: string, decisions: number, errors: number ): SourceStats {
	return {
		id,
		label: id.toUpperCase(),
		registered: true,
		decisions,
		errors,
		cost_nanos: 0,
		feedback: 0,
		correct: 0,
		accuracy: null,
		current_prompt_version: null,
		versions: [],
	};
}

const report: StatsReport = {
	...demoStats( 7 ),
	sources: [
		source( 'cf7', 3, 0 ),
		source( 'comments', 10, 2 ),
		source( 'broken', 4, 4 ),
	],
	by_category: [
		[ 'comments', 'spam', 3 ],
		[ 'comments', 'bot', 1 ],
		[ 'comments', 'ham', 4 ],
		[ 'cf7', 'quote', 3 ],
	].map( ( [ id, category, decisions ] ) => ( {
		source: String( id ),
		source_label: String( id ),
		category: String( category ),
		label: String( category ),
		decisions: Number( decisions ),
		auto: 0,
	} ) ),
	by_day: [
		{ date: '2026-11-04', total: 0, sources: {} },
		{
			date: '2026-11-05',
			total: 17,
			sources: { broken: 4, cf7: 3, comments: 10 },
			failed: { broken: 4, comments: 2 },
		},
	],
};

describe( 'overview', () => {
	it( 'ranks the integrations by items sorted, failed calls left out', () => {
		expect( integrationVolumes( report ) ).toEqual( [
			{ id: 'comments', label: 'COMMENTS', sorted: 8, spam: 4 },
			{ id: 'cf7', label: 'CF7', sorted: 3, spam: 0 },
		] );
	} );

	it( 'counts each day like the totals', () => {
		const days = dayVolumes( report, integrationVolumes( report ) );

		expect( days ).toEqual( [
			{ date: '2026-11-04', sorted: 0, counts: [ 0, 0 ] },
			{ date: '2026-11-05', sorted: 11, counts: [ 8, 3 ] },
		] );
	} );

	it( 'names the parts of a bar only when there are several', () => {
		const [ comments, cf7 ] = integrationVolumes( report );
		if ( ! comments || ! cf7 ) {
			throw new Error( 'Two integrations expected.' );
		}

		expect( chartSeries( [] ) ).toEqual( [] );
		expect( chartSeries( [ comments ] ) ).toEqual( [] );
		expect( chartSeries( [ comments, cf7 ] ) ).toEqual( [
			'COMMENTS',
			'CF7',
		] );
		expect( chartSeries( [ comments, cf7, cf7 ] ) ).toEqual( [
			'COMMENTS',
			'Others',
		] );
	} );

	it.each( [ 7, 30, 90 ] )(
		'shows a demo whose figures add up over %d days',
		( length ) => {
			const demo = demoStats( length );
			const volumes = integrationVolumes( demo );
			const sum = ( values: number[] ) =>
				values.reduce( ( total, value ) => total + value, 0 );
			const sorted = demo.totals.decisions - demo.totals.errors;

			expect( sum( volumes.map( ( volume ) => volume.sorted ) ) ).toBe(
				sorted
			);
			expect(
				sum( dayVolumes( demo, volumes ).map( ( day ) => day.sorted ) )
			).toBe( sorted );
			expect( sum( volumes.map( ( volume ) => volume.spam ) ) ).toBe(
				( demo.spam?.stopped ?? 0 ) + ( demo.spam?.held ?? 0 )
			);
		}
	);
} );
