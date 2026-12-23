import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type {
	NetworkBulkResponse,
	NetworkRun,
	NetworkSettings,
	NetworkSite,
} from '@/api/network';
import type { KeyDescription, ProviderInfo } from '@/api/settings';
import { chosenByDefault, siteRefusal } from './NetworkRunForm';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

const FAKE_KEY = 'sk-or-v1-vitest-network-key-0000';

type Call = { path: string; method?: string; data?: Record< string, unknown > };

function routeApi( handlers: Record< string, ( call: Call ) => unknown > ) {
	mockedApiFetch.mockImplementation( ( options ) => {
		const call = options as Call;
		const handler = handlers[ `${ call.method ?? 'GET' } ${ call.path }` ];
		if ( ! handler ) {
			return Promise.reject(
				new Error( `Unexpected ${ call.method } ${ call.path }` )
			);
		}
		return Promise.resolve( handler( call ) );
	} );
}

function calls( method: string, path: string ): Call[] {
	return mockedApiFetch.mock.calls
		.map( ( [ options ] ) => options as Call )
		.filter(
			( call ) =>
				( call.method ?? 'GET' ) === method && call.path === path
		);
}

function key( overrides: Partial< KeyDescription > = {} ): KeyDescription {
	return {
		has_key: false,
		source: 'none',
		constant_name: 'SORTCAPY_OPENROUTER_API_KEY',
		constant_defined: false,
		fingerprint: null,
		status: 'missing',
		updated_at: null,
		...overrides,
	};
}

function openrouter( overrides: Partial< ProviderInfo > = {} ): ProviderInfo {
	return {
		id: 'openrouter',
		label: 'OpenRouter',
		models: [
			{
				id: 'typesafe/jev-1.14',
				label: 'Jev 1.14',
				family: 'jev',
				context_tokens: 32000,
				list_price: 0.042,
				output_price: 0,
				price: 0.042,
				text_limit: 30000,
				inputs: [ 'text' ],
				zero_data_retention: true,
			},
			{
				id: 'google/gemini-decision-1',
				label: 'Gemini Decision 1',
				family: 'gemini_decision',
				context_tokens: 262144,
				list_price: 0.1,
				output_price: 0,
				price: 0.1,
				text_limit: 200000,
				inputs: [ 'text' ],
				zero_data_retention: false,
			},
		],
		default_model: 'typesafe/jev-1.14',
		model: 'typesafe/jev-1.14',
		key_url: 'https://openrouter.ai/settings/keys',
		privacy_url: 'https://openrouter.ai/docs',
		key: key(),
		account: {
			required: false,
			account_id: null,
			source: 'none',
			constant_name: null,
			constant_defined: false,
		},
		...overrides,
	};
}

function networkSettings(
	overrides: Partial< NetworkSettings > = {}
): NetworkSettings {
	return {
		provider: 'openrouter',
		active: false,
		providers: [ openrouter() ],
		...overrides,
	};
}

function site( overrides: Partial< NetworkSite > = {} ): NetworkSite {
	return {
		id: 2,
		name: 'Shop',
		url: 'http://localhost:8891/shop/',
		admin_url:
			'http://localhost:8891/shop/wp-admin/admin.php?page=sortcapy',
		active: true,
		installed: true,
		provider: { id: 'openrouter', label: 'OpenRouter' },
		demo: false,
		has_key: true,
		network_key: false,
		key_source: 'network',
		cost_nanos: 0,
		sources: 1,
		decisions: 10,
		to_review: 0,
		...overrides,
	};
}

function run( overrides: Partial< NetworkRun > = {} ): NetworkRun {
	return {
		id: 7,
		source: 'comments',
		selection: {
			status: 'hold',
			after: '',
			before: '',
			unclassified: true,
		},
		per_request: 5,
		state: 'ready',
		startable: 2,
		created_at: '2026-11-16T10:00:00+00:00',
		started_at: null,
		sites: [
			{
				id: 1,
				name: 'Main',
				url: 'http://localhost:8891/',
				bulk_url:
					'http://localhost:8891/wp-admin/admin.php?page=sortcapy-bulk',
				state: 'estimated',
				count: 120,
				low_nanos: 1_000_000,
				high_nanos: 2_000_000,
				error: '',
				job: null,
			},
			{
				id: 2,
				name: 'Shop',
				url: 'http://localhost:8891/shop/',
				bulk_url:
					'http://localhost:8891/shop/wp-admin/admin.php?page=sortcapy-bulk',
				state: 'estimated',
				count: 30,
				low_nanos: 500_000,
				high_nanos: 900_000,
				error: '',
				job: null,
			},
			{
				id: 3,
				name: 'Community',
				url: 'http://localhost:8891/community/',
				bulk_url:
					'http://localhost:8891/community/wp-admin/admin.php?page=sortcapy-bulk',
				state: 'unavailable',
				count: 0,
				low_nanos: 0,
				high_nanos: 0,
				error: '',
				job: null,
			},
		],
		totals: {
			sites: 3,
			count: 150,
			low_nanos: 1_500_000,
			high_nanos: 2_900_000,
			spent_nanos: 0,
			handled: 0,
			total: 0,
		},
		...overrides,
	};
}

function bulk( latest: NetworkRun | null ): NetworkBulkResponse {
	return {
		sources: [
			{
				id: 'comments',
				label: 'Comments',
				statuses: [
					{ value: 'hold', label: 'Waiting for moderation' },
				],
			},
		],
		latest,
		history: [],
		max_sites: 100,
	};
}

beforeEach( () => {
	mockedApiFetch.mockReset();
} );

afterEach( () => {
	window.history.replaceState( null, '', '/' );
} );

describe( 'Network key tab', () => {
	it( 'saves the network key once, then shows only its fingerprint', async () => {
		const user = userEvent.setup();
		const saved = networkSettings( {
			active: true,
			providers: [
				openrouter( {
					key: key( {
						has_key: true,
						source: 'database',
						fingerprint: 'ab12cd34',
						status: 'ok',
					} ),
				} ),
			],
		} );
		routeApi( {
			'GET /sortcapy/v1/network/sites?page=1&per_page=50': () => ( {
				sites: [],
				total: 0,
				days: 30,
			} ),
			'GET /sortcapy/v1/network/settings': () => networkSettings(),
			'POST /sortcapy/v1/network/settings': () => saved,
		} );
		window.history.replaceState( null, '', '?tab=key' );
		render( <App screen="network" canManage={ false } /> );

		expect(
			await screen.findByText( 'No network key yet' )
		).toBeInTheDocument();
		await user.type( screen.getByLabelText( 'API key' ), FAKE_KEY );
		await user.click( screen.getByRole( 'button', { name: 'Save' } ) );

		await waitFor( () =>
			expect(
				calls( 'POST', '/sortcapy/v1/network/settings' )
			).toHaveLength( 1 )
		);
		expect(
			calls( 'POST', '/sortcapy/v1/network/settings' )[ 0 ]!.data
		).toEqual( {
			provider: 'openrouter',
			model: 'typesafe/jev-1.14',
			api_key: FAKE_KEY,
		} );
		expect(
			await screen.findByText(
				'Sites without a key of their own use the network key for OpenRouter'
			)
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Key saved · fingerprint ab12cd34' )
		).toBeInTheDocument();
		expect( screen.getByLabelText( 'Replace the API key' ) ).toHaveValue(
			''
		);
		expect( document.body.textContent ).not.toContain( FAKE_KEY );
	} );

	it( 'says a model outside zero data retention is sent without it', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/network/settings': () => networkSettings(),
		} );
		window.history.replaceState( null, '', '?tab=key' );
		render( <App screen="network" canManage={ false } /> );

		const table = await screen.findByRole( 'table', { name: /models/i } );
		await user.click( within( table ).getByText( 'Gemini Decision 1' ) );

		expect(
			await screen.findByTestId( 'sortcapy-network-zdr' )
		).toHaveTextContent(
			'sites that use the network key send it without that option'
		);
	} );
} );

describe( 'Network bulk tab', () => {
	it( 'chooses the sites on the network key and leaves out the others', () => {
		expect( chosenByDefault( site() ) ).toBe( true );
		expect( chosenByDefault( site( { key_source: 'constant' } ) ) ).toBe(
			true
		);
		expect( chosenByDefault( site( { key_source: 'database' } ) ) ).toBe(
			false
		);
		expect( siteRefusal( site( { key_source: 'database' } ) ) ).toBeNull();
		expect( siteRefusal( site( { key_source: 'connector' } ) ) ).toBe(
			'Uses the WordPress AI connector'
		);
		expect( siteRefusal( site( { demo: true } ) ) ).toBe( 'Demo mode' );
		expect(
			siteRefusal( site( { active: false, installed: false } ) )
		).toBe( 'SortCapy is not set up on this site' );
	} );

	it( 'estimates the run on the chosen sites, then starts it after a confirmation', async () => {
		const user = userEvent.setup();
		const ready = run();
		routeApi( {
			'GET /sortcapy/v1/network/bulk': () => bulk( null ),
			'GET /sortcapy/v1/network/sites?page=1&per_page=100': () => ( {
				sites: [
					site( { id: 1, name: 'Main' } ),
					site( { id: 2, name: 'Shop', key_source: 'database' } ),
					site( {
						id: 3,
						name: 'Community',
						key_source: 'connector',
					} ),
				],
				total: 3,
				days: 30,
			} ),
			'POST /sortcapy/v1/network/bulk/runs': () => ready,
			'POST /sortcapy/v1/network/bulk/runs/7/start': () =>
				run( { state: 'running', startable: 0 } ),
		} );
		window.history.replaceState( null, '', '?tab=bulk' );
		render( <App screen="network" canManage={ false } /> );

		const table = await screen.findByRole( 'table', {
			name: 'Sites to clean up',
		} );
		expect(
			within( table ).getByRole( 'checkbox', { name: 'Include Main' } )
		).toBeChecked();
		expect(
			within( table ).getByRole( 'checkbox', { name: 'Include Shop' } )
		).not.toBeChecked();
		expect(
			within( table ).getByRole( 'checkbox', {
				name: 'Include Community',
			} )
		).toBeDisabled();

		await user.click(
			within( table ).getByRole( 'checkbox', { name: 'Include Shop' } )
		);
		expect(
			screen.getByTestId( 'sortcapy-network-own-keys' )
		).toHaveTextContent( '1 chosen site uses its own key' );
		await user.click(
			screen.getByRole( 'button', { name: 'Estimate on 2 sites' } )
		);

		await waitFor( () =>
			expect(
				calls( 'POST', '/sortcapy/v1/network/bulk/runs' )
			).toHaveLength( 1 )
		);
		expect(
			calls( 'POST', '/sortcapy/v1/network/bulk/runs' )[ 0 ]!.data
		).toEqual( {
			source: 'comments',
			status: 'hold',
			after: '',
			before: '',
			unclassified: true,
			per_request: 5,
			sites: [ 1, 2 ],
		} );

		expect(
			await screen.findByTestId( 'sortcapy-network-run-total' )
		).toHaveTextContent(
			'Estimated cost: $0.00150 – $0.00290 for 150 items.'
		);
		expect(
			screen.getByText( 'Integration not available on this site' )
		).toBeInTheDocument();

		await user.click(
			screen.getByRole( 'button', { name: 'Start on 2 sites' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		expect( dialog.closest( '[data-sortcapy-portal]' ) ).not.toBeNull();
		await user.click(
			within( dialog ).getByRole( 'button', { name: 'Start' } )
		);

		await waitFor( () =>
			expect(
				calls( 'POST', '/sortcapy/v1/network/bulk/runs/7/start' )
			).toHaveLength( 1 )
		);
		expect(
			await screen.findByTestId( 'sortcapy-network-run-state' )
		).toHaveTextContent( 'Running' );
	} );

	it( 'stops a running run on every site after a confirmation', async () => {
		const user = userEvent.setup();
		const running = run( {
			state: 'running',
			startable: 0,
			started_at: '2026-11-16T10:05:00+00:00',
			totals: {
				...run().totals,
				handled: 40,
				total: 150,
				spent_nanos: 400_000,
			},
		} );
		routeApi( {
			'GET /sortcapy/v1/network/bulk': () => bulk( running ),
			'POST /sortcapy/v1/network/bulk/runs/7/cancel': () =>
				run( { state: 'cancelled', startable: 0 } ),
			'GET /sortcapy/v1/network/sites?page=1&per_page=100': () => ( {
				sites: [],
				total: 0,
				days: 30,
			} ),
		} );
		window.history.replaceState( null, '', '?tab=bulk' );
		render( <App screen="network" canManage={ false } /> );

		expect(
			await screen.findByTestId( 'sortcapy-network-run-progress' )
		).toHaveTextContent( '40 of 150 items handled, $0.00040 spent.' );
		await user.click(
			screen.getByRole( 'button', { name: 'Stop on every site' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		await user.click(
			within( dialog ).getByRole( 'button', { name: 'Stop' } )
		);

		await waitFor( () =>
			expect(
				calls( 'POST', '/sortcapy/v1/network/bulk/runs/7/cancel' )
			).toHaveLength( 1 )
		);
	} );
} );
