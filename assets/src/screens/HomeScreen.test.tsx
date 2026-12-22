import { fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import { demoDecisions, demoStats } from '@/api/demo/fixtures';
import type { Health } from '@/api/health';
import type { DecisionItem } from '@/api/review';
import type { StatsReport } from '@/api/stats';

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
	const base = demoStats( 30 );
	return {
		...base,
		totals: {
			decisions: 11,
			errors: 1,
			error_rate: 0.0909,
			cost_nanos: 5_700_000,
			feedback: 5,
			correct: 3,
			accuracy: 0.6,
		},
		previous: {
			decisions: 9,
			errors: 1,
			spam_stopped: 6,
			cost_nanos: 5_700_000,
			feedback: 4,
			accuracy: 0.58,
		},
		spam: { stopped: 4, held: 1 },
		by_category: [
			{
				source: 'comments',
				source_label: 'Comments',
				category: 'spam',
				label: 'Spam',
				decisions: 5,
				auto: 4,
			},
		],
		by_status: [
			{ status: 'auto', count: 8 },
			{ status: 'error', count: 1 },
		],
		by_day: [
			{ date: '2026-11-04', total: 2, sources: { comments: 2 } },
			{
				date: '2026-11-05',
				total: 9,
				sources: { comments: 6, cf7: 3 },
				failed: { comments: 1 },
			},
		],
		sources: base.sources.flatMap( ( source ) => {
			const [ decisions, errors ] =
				{ comments: [ 8, 1 ], cf7: [ 3, 0 ] }[ source.id ] ?? [];
			return decisions === undefined || errors === undefined
				? []
				: [ { ...source, decisions, errors } ];
		} ),
		queue: { size: 2, oldest: '2026-11-05T10:00:00+00:00' },
		...overrides,
	};
}

/** Integrations as the page reads them. */
const integrations = [
	{ id: 'comments', label: 'Comments', available: true, enabled: true },
	{ id: 'wpforms', label: 'WPForms', available: true, enabled: false },
	{ id: 'gravity', label: 'Gravity Forms', available: false, enabled: false },
];

interface Answers {
	stats?: unknown;
	health?: unknown;
	items?: DecisionItem[] | Error;
	sources?: unknown;
}

function serve( answers: Answers = {} ) {
	const items = answers.items ?? demoDecisions().slice( 4, 7 );
	const routes: Record< string, unknown > = {
		stats: answers.stats ?? report(),
		health: answers.health ?? health,
		review:
			items instanceof Error
				? items
				: {
						items,
						total: items.length,
						total_pages: 1,
						waiting: 2,
						sources: [],
					},
		sources: answers.sources ?? {
			has_key: true,
			sources: integrations,
			rejected: [],
		},
	};
	mockedApiFetch.mockImplementation( ( ( options: { path: string } ) => {
		const route = /^\/sortcapy\/v1\/([a-z]+)/.exec( options.path )?.[ 1 ];
		const answer = routes[ route ?? '' ];
		return answer === undefined || answer instanceof Error
			? Promise.reject(
					answer ?? new Error( `Unexpected ${ options.path }` )
				)
			: Promise.resolve( answer );
	} ) as typeof apiFetch );
}

function asked( route: string ): string[] {
	return mockedApiFetch.mock.calls
		.map( ( [ options ] ) => options.path ?? '' )
		.filter( ( path ) => path.startsWith( `/sortcapy/v1/${ route }` ) );
}

describe( 'HomeScreen', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
	} );

	afterEach( () => {
		window.history.replaceState( null, '', '/' );
	} );

	it( 'starts with what waits for a person', async () => {
		serve();
		render( <App /> );

		const banner = await screen.findByTestId( 'sortcapy-to-review' );
		expect( banner ).toHaveTextContent( '2 items to review' );
		expect( banner ).toHaveTextContent(
			/The oldest has been waiting for \d+/
		);
		expect(
			within( banner ).getByRole( 'link', { name: 'Review now' } )
		).toHaveAttribute( 'href', 'admin.php?page=sortcapy-review' );
		expect(
			banner.compareDocumentPosition(
				screen.getByTestId( 'sortcapy-spam-stopped' )
			)
		).toBe( Node.DOCUMENT_POSITION_FOLLOWING );
	} );

	it( 'says calmly that nothing waits', async () => {
		serve( { stats: report( { queue: { size: 0, oldest: null } } ) } );
		render( <App /> );

		expect(
			await screen.findByTestId( 'sortcapy-nothing-to-review' )
		).toHaveTextContent( 'Nothing to review.' );
		expect( screen.queryByTestId( 'sortcapy-to-review' ) ).toBeNull();
	} );

	it( 'compares the figures with the period before', async () => {
		serve();
		render( <App /> );

		const change = ( testId: string ) =>
			within( screen.getByTestId( testId ) ).getByTestId(
				'sortcapy-change'
			);
		const spam = await screen.findByTestId( 'sortcapy-spam-stopped' );
		expect( spam ).toHaveTextContent( '+ 1 set aside as a precaution' );
		expect( change( 'sortcapy-spam-stopped' ) ).toHaveAttribute(
			'title',
			'−2 compared with the 30 days before'
		);

		// Failed calls sorted nothing, in both periods.
		const sorted = screen.getByTestId( 'sortcapy-stat-decisions' );
		expect( within( sorted ).getByText( '10' ) ).toBeInTheDocument();
		expect( sorted ).toHaveTextContent( '8 without your help' );
		expect( sorted ).toHaveTextContent( '1 more got no answer' );
		expect( change( 'sortcapy-stat-decisions' ) ).toHaveAttribute(
			'title',
			'+2 compared with the 30 days before'
		);

		const accuracy = screen.getByTestId( 'sortcapy-stat-accuracy' );
		expect( within( accuracy ).getByText( '60%' ) ).toBeInTheDocument();
		expect(
			within( accuracy ).getByRole( 'link', {
				name: '3 right out of 5 reviewed',
			} )
		).toHaveAttribute( 'href', 'admin.php?page=sortcapy-quality' );
		expect( change( 'sortcapy-stat-accuracy' ) ).toHaveAttribute(
			'title',
			'+2 points compared with the 30 days before'
		);

		const cost = screen.getByTestId( 'sortcapy-stat-cost' );
		expect( within( cost ).getByText( '< $0.01' ) ).toBeInTheDocument();
		expect( cost ).toHaveTextContent( '$0.00570 over 30 days' );
		expect( change( 'sortcapy-stat-cost' ) ).toHaveAttribute(
			'title',
			'the same as the 30 days before'
		);
		expect(
			screen.getByText(
				'The last 30 days, compared with the 30 days before.'
			)
		).toBeInTheDocument();
	} );

	it( 'compares nothing without a complete period before', async () => {
		serve( { stats: report( { previous: null } ) } );
		render( <App /> );

		await screen.findByTestId( 'sortcapy-spam-stopped' );
		expect( screen.queryByTestId( 'sortcapy-change' ) ).toBeNull();
		expect( screen.getByText( 'The last 30 days.' ) ).toBeInTheDocument();
	} );

	it( 'shows the shadow model’s spending apart from the real cost', async () => {
		serve( {
			stats: report( {
				shadow: {
					enabled: true,
					model_label: 'Gemini Decision 1',
					spent_nanos: 420_000_000,
					cap_nanos: 1_000_000_000,
				},
			} ),
		} );
		render( <App /> );

		expect(
			await screen.findByTestId( 'sortcapy-stat-shadow-cost' )
		).toHaveTextContent(
			'+ $0.4200 for the shadow model this month (cap $1.00)'
		);
	} );

	it( 'gives no price to the requests a connector bills', async () => {
		serve( {
			stats: report( {
				totals: { ...report().totals, cost_nanos: 0 },
			} ),
		} );
		render( <App billedBy="OpenAI" /> );

		const cost = await screen.findByTestId( 'sortcapy-stat-cost' );
		expect( within( cost ).getByText( '—' ) ).toBeInTheDocument();
		expect( cost ).toHaveTextContent(
			'Connector requests: billed by OpenAI on your account'
		);
		expect( within( cost ).queryByTestId( 'sortcapy-change' ) ).toBeNull();
	} );

	it( 'shows each integration, linked to its history of the period', async () => {
		serve();
		render( <App /> );

		const list = await screen.findByTestId( 'sortcapy-by-integration' );
		const rows = within( list ).getAllByRole( 'listitem' );
		expect( rows ).toHaveLength( 2 );
		expect( rows[ 0 ] ).toHaveTextContent( 'Comments7including 5 spam' );
		expect( rows[ 1 ] ).toHaveTextContent( 'Contact Form 73no spam' );
		expect(
			within( list ).getByRole( 'link', { name: 'Comments' } )
		).toHaveAttribute(
			'href',
			'admin.php?page=sortcapy-review&tab=history&source=comments&after=2026-11-04&before=2026-11-05'
		);
	} );

	it( 'gives the figures of the chart in a table', async () => {
		serve();
		render( <App /> );

		const table = await screen.findByRole( 'table', {
			name: 'Items sorted per day',
		} );
		expect(
			within( table )
				.getAllByRole( 'row' )
				.map( ( row ) =>
					Array.from( row.children, ( cell ) => cell.textContent )
				)
		).toEqual( [
			[ 'Day', 'Total', 'Comments', 'Contact Form 7' ],
			[ 'Nov 4', '2', '2', '0' ],
			[ 'Nov 5', '8', '5', '3' ],
		] );
	} );

	it( 'reads the chart with the pointer and with the keyboard', async () => {
		serve();
		render( <App /> );

		const chart = await screen.findByRole( 'slider', {
			name: 'Items sorted per day',
		} );
		const days = screen.getAllByTestId( 'sortcapy-day' );
		expect( screen.queryByTestId( 'sortcapy-day-tooltip' ) ).toBeNull();

		fireEvent.pointerEnter( days[ 0 ]! );
		expect(
			screen.getByTestId( 'sortcapy-day-tooltip' )
		).toHaveTextContent( 'Nov 42 itemsComments: 2' );
		fireEvent.pointerLeave( chart, { pointerType: 'mouse' } );
		expect( screen.queryByTestId( 'sortcapy-day-tooltip' ) ).toBeNull();

		fireEvent.focus( chart );
		expect( chart ).toHaveAttribute(
			'aria-valuetext',
			'Nov 5: 8 items, Comments: 5, Contact Form 7: 3'
		);
		fireEvent.keyDown( chart, { key: 'ArrowLeft' } );
		fireEvent.keyDown( chart, { key: 'ArrowLeft' } );
		expect( chart ).toHaveAttribute( 'aria-valuenow', '1' );
		expect(
			screen.getByTestId( 'sortcapy-day-tooltip' )
		).toHaveTextContent( 'Nov 4' );
		fireEvent.keyDown( chart, { key: 'Escape' } );
		expect( screen.queryByTestId( 'sortcapy-day-tooltip' ) ).toBeNull();
	} );

	it( 'lists the latest items with their category and result', async () => {
		serve();
		render( <App /> );

		const latest = await screen.findByTestId( 'sortcapy-latest' );
		const items = await within( latest ).findAllByRole( 'listitem' );
		expect( items ).toHaveLength( 3 );
		expect( items[ 0 ] ).toHaveTextContent( /CHEAP WATCHES/ );
		expect( items[ 0 ] ).toHaveTextContent( /SpamMark as spam$/ );
		expect(
			within( latest ).getByRole( 'link', { name: 'Full history' } )
		).toHaveAttribute(
			'href',
			'admin.php?page=sortcapy-review&tab=history'
		);
		expect( asked( 'review' ) ).toEqual( [
			'/sortcapy/v1/review?view=history&page=1&per_page=3&status=automatic',
		] );
	} );

	it( 'keeps the page when the latest items fail to load', async () => {
		serve( { items: new Error( 'Down.' ) } );
		render( <App /> );

		const latest = await screen.findByTestId( 'sortcapy-latest' );
		expect(
			await within( latest ).findByRole( 'alert' )
		).toHaveTextContent( 'The latest items could not be loaded.Down.' );
		expect(
			screen.getByTestId( 'sortcapy-stat-decisions' )
		).toBeInTheDocument();

		serve();
		await userEvent.click(
			within( latest ).getByRole( 'button', { name: 'Try again' } )
		);
		expect(
			await within( latest ).findAllByRole( 'listitem' )
		).toHaveLength( 3 );
	} );

	it( 'lists the integrations found on the site and turned off', async () => {
		serve();
		render( <App /> );

		const panel = await screen.findByTestId( 'sortcapy-not-protected' );
		expect(
			await within( panel ).findByRole( 'link', {
				name: 'Turn on WPForms',
			} )
		).toHaveAttribute(
			'href',
			'admin.php?page=sortcapy-sources&source=wpforms'
		);
		expect( within( panel ).getAllByRole( 'listitem' ) ).toHaveLength( 1 );
		expect( within( panel ).queryByText( /See all/ ) ).toBeNull();
	} );

	it( 'says when every integration of the site is on', async () => {
		serve( {
			sources: {
				has_key: true,
				sources: integrations.slice( 0, 1 ),
				rejected: [],
			},
		} );
		render( <App /> );

		expect(
			await screen.findByText(
				'Everything SortCapy can sort on this site is turned on.'
			)
		).toBeInTheDocument();
	} );

	it( 'leaves out of the demo the integrations it shows at work', async () => {
		serve( {
			sources: {
				has_key: false,
				sources: integrations.map( ( source ) => ( {
					...source,
					enabled: false,
				} ) ),
				rejected: [],
			},
		} );
		render( <App demo /> );

		const panel = await screen.findByTestId( 'sortcapy-not-protected' );
		expect(
			await within( panel ).findByText( 'WPForms' )
		).toBeInTheDocument();
		expect( within( panel ).queryByText( 'Comments' ) ).toBeNull();
	} );

	it( 'speaks of the system only when something is wrong', async () => {
		serve();
		const { unmount } = render( <App /> );
		await screen.findByTestId( 'sortcapy-overview' );
		await vi.waitFor( () => expect( asked( 'health' ) ).toHaveLength( 1 ) );
		expect( screen.queryByTestId( 'sortcapy-health-notice' ) ).toBeNull();
		expect( screen.queryByText( /System status/ ) ).toBeNull();
		unmount();

		serve( {
			health: {
				...health,
				breaker: {
					open: true,
					until: 1793880000,
					until_label: '14:05',
					reason: 'auth',
					provider: 'OpenRouter',
					key_refused: true,
				},
			},
		} );
		render( <App /> );
		const notice = await screen.findByTestId( 'sortcapy-health-notice' );
		expect( notice ).toHaveTextContent( 'OpenRouter refused the API key' );
		expect( notice ).not.toHaveTextContent( 'PHP version' );
		expect(
			within( notice ).getByRole( 'link', {
				name: 'See the system status',
			} )
		).toHaveAttribute(
			'href',
			'admin.php?page=sortcapy-settings&section=system'
		);
	} );

	it( 'loads another period and keeps it in the address', async () => {
		serve();
		render( <App /> );
		await screen.findByTestId( 'sortcapy-overview' );
		expect( asked( 'stats' ) ).toEqual( [ '/sortcapy/v1/stats?days=30' ] );

		await userEvent.click(
			screen.getByRole( 'button', { name: '7 days' } )
		);

		expect( asked( 'stats' ).at( -1 ) ).toBe( '/sortcapy/v1/stats?days=7' );
		expect(
			screen.getByRole( 'button', { name: '7 days' } )
		).toHaveAttribute( 'aria-pressed', 'true' );
		expect( window.location.search ).toBe( '?days=7' );
	} );

	it( 'opens the period of the address, 30 days when it is unknown', async () => {
		serve();
		window.history.replaceState( null, '', '/?days=90' );
		const { unmount } = render( <App /> );
		await screen.findByTestId( 'sortcapy-overview' );
		unmount();
		window.history.replaceState( null, '', '/?days=12' );
		render( <App /> );
		await screen.findByTestId( 'sortcapy-overview' );

		expect( asked( 'stats' ) ).toEqual( [
			'/sortcapy/v1/stats?days=90',
			'/sortcapy/v1/stats?days=30',
		] );
	} );

	it( 'keeps the figures in place while periods change quickly', async () => {
		serve();
		render( <App /> );
		await screen.findByTestId( 'sortcapy-overview' );

		mockedApiFetch.mockImplementation(
			( () => new Promise( () => {} ) ) as unknown as typeof apiFetch
		);
		for ( const name of [ '7 days', '90 days' ] ) {
			await userEvent.click( screen.getByRole( 'button', { name } ) );
		}

		expect( screen.getByTestId( 'sortcapy-overview' ) ).toHaveAttribute(
			'aria-busy',
			'true'
		);
		expect( screen.queryByTestId( 'sortcapy-loading' ) ).toBeNull();
	} );

	it( 'shows only the way to the setup assistant without a key', async () => {
		serve( { stats: report( { has_key: false } ) } );
		render( <App /> );

		const welcome = await screen.findByTestId( 'sortcapy-welcome' );
		expect(
			within( welcome ).getByRole( 'link', {
				name: 'Open the setup assistant',
			} )
		).toHaveAttribute( 'href', 'admin.php?page=sortcapy&setup=1' );
		expect( screen.queryByRole( 'group', { name: 'Period' } ) ).toBeNull();
		expect( screen.queryByTestId( 'sortcapy-overview' ) ).toBeNull();
		expect( asked( '' ) ).toEqual( [ '/sortcapy/v1/stats?days=30' ] );
	} );

	it( 'asks a reviewer nothing they cannot do', async () => {
		serve();
		const { unmount } = render( <App canManage={ false } /> );
		await screen.findByTestId( 'sortcapy-latest' );
		expect( screen.queryByTestId( 'sortcapy-not-protected' ) ).toBeNull();
		expect( asked( 'health' ) ).toEqual( [] );
		expect( asked( 'sources' ) ).toEqual( [] );
		unmount();

		serve( { stats: report( { has_key: false } ) } );
		render( <App canManage={ false } /> );
		const welcome = await screen.findByTestId( 'sortcapy-welcome' );
		expect( welcome ).toHaveTextContent( 'ask an administrator' );
		expect( within( welcome ).queryByRole( 'link' ) ).toBeNull();
	} );

	it( 'has an empty state that still shows what to protect', async () => {
		serve( {
			stats: report( {
				totals: { ...report().totals, decisions: 0, errors: 0 },
			} ),
			items: [],
		} );
		render( <App /> );

		expect(
			await screen.findByTestId( 'sortcapy-stats-empty' )
		).toHaveTextContent( 'Nothing sorted in the last 30 days' );
		expect( screen.queryByTestId( 'sortcapy-stat-cost' ) ).toBeNull();
		expect(
			await screen.findByText(
				'What SortCapy sorts on its own will be listed here.'
			)
		).toBeInTheDocument();
		expect( await screen.findByText( 'WPForms' ) ).toBeInTheDocument();
	} );

	it( 'keeps the title and the period while loading and after an error', async () => {
		serve( { stats: new Error( 'Sorry, you are not allowed.' ) } );
		render( <App /> );
		expect( screen.getByTestId( 'sortcapy-loading' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'group', { name: 'Period' } )
		).toBeInTheDocument();

		expect(
			await screen.findByText( 'Sorry, you are not allowed.' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'heading', { level: 1, name: 'Overview' } )
		).toBeInTheDocument();
		expect( screen.queryByTestId( 'sortcapy-stats-empty' ) ).toBeNull();

		serve();
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Try again' } )
		);
		expect(
			await screen.findByTestId( 'sortcapy-overview' )
		).toBeInTheDocument();
	} );
} );
