import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type { Health } from '@/api/health';
import type { StatsReport } from '@/api/stats';
import { accuracyRows, statusName } from '@/screens/HomeScreen';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

const health: Health = {
	plugin_version: '0.1.0',
	api_version: '1.1',
	wordpress_version: '7.1.4',
	php_version: '8.3.6',
	requirements: { wordpress: '6.9', php: '8.1' },
	action_scheduler: {
		ready: true,
		version: '4.2.0',
		source: 'SortCapy',
		copies: 2,
	},
	breaker: {
		open: false,
		until: null,
		reason: null,
		provider: null,
		key_refused: false,
	},
};

function report( overrides: Partial< StatsReport > = {} ): StatsReport {
	return {
		has_key: true,
		period: {
			days: 30,
			since: '2026-10-07T00:00:00+00:00',
			until: '2026-11-05T12:00:00+00:00',
		},
		totals: {
			decisions: 6,
			errors: 1,
			error_rate: 0.1667,
			cost_nanos: 58000,
			feedback: 5,
			correct: 3,
			accuracy: 0.6,
		},
		by_status: [
			{ status: 'auto', count: 3 },
			{ status: 'error', count: 1 },
			{ status: 'pending_review', count: 1 },
			{ status: 'suggested', count: 1 },
		],
		by_day: [
			{ date: '2026-11-04', total: 2, sources: { comments: 2 } },
			{
				date: '2026-11-05',
				total: 4,
				sources: { comments: 3, reviews: 1 },
			},
		],
		sources: [
			{
				id: 'comments',
				label: 'Comments',
				registered: true,
				decisions: 5,
				errors: 1,
				cost_nanos: 48000,
				feedback: 4,
				correct: 2,
				accuracy: 0.5,
				current_prompt_version: 'abc123def456',
				versions: [
					{
						model: 'typesafe/jev-1.14-20261014',
						prompt_version: 'abc123def456',
						current: true,
						feedback: 3,
						correct: 2,
						accuracy: 0.6667,
					},
					{
						model: 'typesafe/jev-1.14-20261014',
						prompt_version: '0ld0ld0ld0ld',
						current: false,
						feedback: 1,
						correct: 0,
						accuracy: 0,
					},
				],
			},
		],
		calibration: Array.from( { length: 10 }, ( _, band ) => ( {
			from: band / 10,
			to: ( band + 1 ) / 10,
			feedback: band === 9 ? 3 : 0,
			correct: band === 9 ? 2 : 0,
			accuracy: band === 9 ? 0.6667 : null,
			mean_confidence: band === 9 ? 0.9467 : null,
		} ) ),
		latency: { p50: 300, p95: 500, samples: 5 },
		errors: [ { code: 'network', count: 1 } ],
		queue: { size: 2, oldest: '2026-11-05T10:00:00+00:00' },
		...overrides,
	};
}

function serve( stats: StatsReport | Error ) {
	mockedApiFetch.mockImplementation( ( ( options: { path: string } ) => {
		if ( options.path === '/sortcapy/v1/health' ) {
			return Promise.resolve( health );
		}
		if ( options.path.startsWith( '/sortcapy/v1/stats' ) ) {
			return stats instanceof Error
				? Promise.reject( stats )
				: Promise.resolve( stats );
		}
		return Promise.reject( new Error( `Unexpected ${ options.path }` ) );
	} ) as typeof apiFetch );
}

describe( 'HomeScreen', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
	} );

	it( 'shows the figures, the accuracy per version and the system status', async () => {
		serve( report() );
		render( <App /> );

		expect(
			screen.getByRole( 'heading', { level: 1, name: 'SortCapy' } )
		).toBeInTheDocument();
		expect(
			await screen.findByText( 'Version 0.1.0' )
		).toBeInTheDocument();

		const accuracy = await screen.findByTestId( 'sortcapy-stat-accuracy' );
		expect( within( accuracy ).getByText( '60.0%' ) ).toBeInTheDocument();
		expect(
			within( accuracy ).getByText( '3 right out of 5 reviewed' )
		).toBeInTheDocument();
		expect(
			within( screen.getByTestId( 'sortcapy-stat-decisions' ) ).getByText(
				'6'
			)
		).toBeInTheDocument();
		expect(
			within( screen.getByTestId( 'sortcapy-stat-cost' ) ).getByText(
				'$0.00006'
			)
		).toBeInTheDocument();
		expect(
			within( screen.getByTestId( 'sortcapy-stat-latency' ) ).getByText(
				'300 ms'
			)
		).toBeInTheDocument();
		const queue = screen.getByTestId( 'sortcapy-stat-queue' );
		expect( within( queue ).getByRole( 'link' ) ).toHaveAttribute(
			'href',
			'admin.php?page=sortcapy-review'
		);

		const table = screen.getByRole( 'table', {
			name: 'Accuracy per source',
		} );
		const current = within( table )
			.getByText( 'abc123def456' )
			.closest( 'tr' )!;
		expect( within( current ).getByText( 'Current' ) ).toBeInTheDocument();
		expect( within( current ).getByText( '66.7%' ) ).toBeInTheDocument();

		expect(
			screen.getByRole( 'table', { name: 'Accuracy by confidence' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'table', { name: 'Decisions per day' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'table', { name: 'System status' } )
		).toBeInTheDocument();
		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/stats?days=30',
		} );
	} );

	it( 'shows the shadow model’s spending apart from the real cost', async () => {
		serve(
			report( {
				shadow: {
					enabled: true,
					model_label: 'Gemini Decision 1',
					spent_nanos: 420_000_000,
					cap_nanos: 1_000_000_000,
				},
			} )
		);
		render( <App /> );

		const cost = await screen.findByTestId( 'sortcapy-stat-cost' );
		expect( within( cost ).getByText( '$0.00006' ) ).toBeInTheDocument();
		expect(
			within( cost ).getByTestId( 'sortcapy-stat-shadow-cost' )
		).toHaveTextContent(
			'+ $0.4200 for the shadow model this month (cap $1.00)'
		);
	} );

	it( 'starts with the spam stopped, then the messages by category', async () => {
		serve(
			report( {
				spam: { stopped: 1, held: 1 },
				by_category: [
					{
						source: 'cf7',
						source_label: 'Contact Form 7',
						category: 'complaint',
						label: 'Complaint',
						decisions: 2,
						auto: 1,
					},
					{
						source: 'comments',
						source_label: 'Comments',
						category: 'spam',
						label: 'Spam',
						decisions: 2,
						auto: 1,
					},
				],
			} )
		);
		render( <App /> );

		const spam = await screen.findByTestId( 'sortcapy-spam-stopped' );
		expect(
			within( spam ).getByText( 'Spam stopped' )
		).toBeInTheDocument();
		expect( within( spam ).getByText( '1' ) ).toBeInTheDocument();
		expect(
			within( spam ).getByText( '1 more held for review.' )
		).toBeInTheDocument();

		const table = screen.getByRole( 'table', {
			name: 'Messages by category',
		} );
		const complaint = within( table )
			.getByText( 'Complaint' )
			.closest( 'tr' )!;
		expect(
			within( complaint ).getByText( 'Contact Form 7' )
		).toBeInTheDocument();

		// The spam card comes first, then the categories, then the tiles.
		const testIds = Array.from(
			document.querySelectorAll( '[data-testid]' ),
			( element ) => element.getAttribute( 'data-testid' )
		).filter( ( id ) =>
			[
				'sortcapy-spam-stopped',
				'sortcapy-by-category',
				'sortcapy-stat-decisions',
			].includes( id ?? '' )
		);
		expect( testIds ).toEqual( [
			'sortcapy-spam-stopped',
			'sortcapy-by-category',
			'sortcapy-stat-decisions',
		] );
	} );

	it( 'shows a demo with spam and categories that add up', async () => {
		const { demoStats } = await import( '@/api/demo/fixtures' );
		const demo = demoStats( 30 );
		const rows = demo.by_category ?? [];
		const spam = rows.filter(
			( row ) => row.category === 'spam' || row.category === 'bot'
		);

		expect( rows.map( ( row ) => row.source )[ 0 ] ).toBe( 'cf7' );
		expect( demo.spam?.stopped ).toBe(
			spam.reduce( ( sum, row ) => sum + row.auto, 0 )
		);
		expect( ( demo.spam?.stopped ?? 0 ) + ( demo.spam?.held ?? 0 ) ).toBe(
			spam.reduce( ( sum, row ) => sum + row.decisions, 0 )
		);
		expect( rows.reduce( ( sum, row ) => sum + row.decisions, 0 ) ).toBe(
			demo.totals.decisions
		);
		expect( rows.map( ( row ) => row.category ) ).toContain( 'complaint' );
	} );

	it( 'loads another period', async () => {
		serve( report() );
		render( <App /> );
		await screen.findByTestId( 'sortcapy-stat-accuracy' );

		await userEvent.click(
			screen.getByRole( 'button', { name: '7 days' } )
		);

		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/stats?days=7',
		} );
		expect(
			screen.getByRole( 'button', { name: '7 days' } )
		).toHaveAttribute( 'aria-pressed', 'true' );
	} );

	it( 'welcomes a site without a key and has an empty state', async () => {
		serve(
			report( {
				has_key: false,
				totals: { ...report().totals, decisions: 0 },
				queue: { size: 0, oldest: null },
			} )
		);
		render( <App /> );

		const welcome = await screen.findByTestId( 'sortcapy-welcome' );
		expect(
			within( welcome ).getByRole( 'link', { name: 'Open the settings' } )
		).toHaveAttribute( 'href', 'admin.php?page=sortcapy-settings' );
		expect(
			screen.getByText( 'No decisions in this period' )
		).toBeInTheDocument();
	} );

	it( 'does not ask for the system status without manage_sortcapy', async () => {
		serve( report( { has_key: false } ) );
		render( <App canManage={ false } /> );

		const welcome = await screen.findByTestId( 'sortcapy-welcome' );
		expect( within( welcome ).queryByRole( 'link' ) ).toBeNull();
		expect(
			screen.queryByRole( 'table', { name: 'System status' } )
		).toBeNull();
		expect( mockedApiFetch ).not.toHaveBeenCalledWith( {
			path: '/sortcapy/v1/health',
		} );
	} );

	it( 'reports a loading error', async () => {
		mockedApiFetch.mockImplementation( ( ( options: { path: string } ) =>
			options.path.startsWith( '/sortcapy/v1/stats' )
				? Promise.reject( { message: 'Sorry, you are not allowed.' } )
				: Promise.resolve( health ) ) as typeof apiFetch );
		render( <App /> );

		expect(
			await screen.findByText( 'Sorry, you are not allowed.' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Try again' } )
		).toBeInTheDocument();
	} );

	it( 'flattens accuracy and names statuses', () => {
		expect( accuracyRows( report() ) ).toHaveLength( 2 );
		expect( statusName( 'pending_review' ) ).toBe( 'Held for review' );
		expect( statusName( 'custom' ) ).toBe( 'custom' );
	} );
} );
