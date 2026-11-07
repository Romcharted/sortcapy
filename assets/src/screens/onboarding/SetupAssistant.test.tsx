import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type { MonthlyEstimate } from '@/api/onboarding';
import type { KeyDescription, ProviderInfo, Settings } from '@/api/settings';
import { page } from '@/lib/page';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

const FAKE_KEY = 'sk-or-v1-vitest-onboarding-0000';

function key( has: boolean ): KeyDescription {
	return {
		has_key: has,
		source: has ? 'database' : 'none',
		constant_name: 'SORTCAPY_OPENROUTER_API_KEY',
		constant_defined: false,
		fingerprint: has ? 'abcd1234' : null,
		status: has ? 'ok' : 'missing',
		updated_at: has ? 1793805710 : null,
	};
}

function provider( id: ProviderInfo[ 'id' ], has = false ): ProviderInfo {
	const labels = {
		openrouter: 'OpenRouter',
		typesafe: 'TypeSafe',
		vercel: 'Vercel AI Gateway',
	};
	const urls = {
		openrouter: 'https://openrouter.ai/settings/keys',
		typesafe: 'https://console.typesafe.ai/keys',
		vercel: 'https://vercel.com/docs/ai-gateway/authentication-and-byok',
	};
	return {
		id,
		label: labels[ id ],
		models: [ 'typesafe/jev-1.14' ],
		default_model: 'typesafe/jev-1.14',
		model: 'typesafe/jev-1.14',
		key_url: urls[ id ],
		privacy_url: 'https://example.com/privacy',
		key: key( has ),
	};
}

function settings( has = false ): Settings {
	const providers = [
		provider( 'openrouter', has ),
		provider( 'typesafe' ),
		provider( 'vercel' ),
	];
	return {
		provider: 'openrouter',
		model: 'typesafe/jev-1.14',
		privacy: {
			openrouter_zdr: true,
			openrouter_deny_data_collection: true,
			vercel_disallow_prompt_training: true,
			vercel_zero_data_retention: false,
		},
		price: 0.042,
		key: providers[ 0 ]!.key,
		providers,
		retention: { raw_days: 15, decision_days: 90, feedback_days: 0 },
		demo: false,
		demo_available: ! has,
		erase_on_uninstall: true,
	};
}

const estimate: MonthlyEstimate = {
	days: 30,
	sources: [
		{ id: 'comments', label: 'Comments', count: 1200 },
		{ id: 'cf7', label: 'Contact Form 7', count: null },
	],
	total: 1200,
	tokens: 350,
	tokens_measured: false,
	price: 0.042,
	provider: 'OpenRouter',
	model: 'typesafe/jev-1.14',
	per_request: 1,
	low_nanos: 8820000,
	high_nanos: 26460000,
};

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

describe( 'SetupAssistant', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
	} );

	it( 'goes from the welcome to the end with the keyboard', async () => {
		const user = userEvent.setup();
		let saved = false;
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings( saved ),
			'POST /sortcapy/v1/settings/test-key': () => ( {
				ok: true,
				provider: 'openrouter',
				model_requested: 'typesafe/jev-1.14',
				model_served: 'typesafe/jev-1.14-20261014',
				latency_ms: 340,
				usage: { input_tokens: 290, output_tokens: 3, cost: 0.000012 },
				error: null,
			} ),
			'POST /sortcapy/v1/settings': () => {
				saved = true;
				return settings( true );
			},
			'GET /sortcapy/v1/onboarding/estimate': () => estimate,
			'POST /sortcapy/v1/onboarding': ( call ) => ( {
				status: call.data?.status,
				needed: false,
			} ),
		} );
		render( <App screen="home" onboarding /> );

		expect(
			screen.getByRole( 'heading', { name: 'Set up SortCapy' } )
		).toBeInTheDocument();
		const steps = screen.getByRole( 'navigation', { name: 'Setup steps' } );
		expect(
			within( steps ).getByText( 'Welcome' ).closest( 'li' )
		).toHaveAttribute( 'aria-current', 'step' );

		// Welcome: the first button is "Set up SortCapy".
		await user.tab();
		expect( screen.getByTestId( 'sortcapy-setup-start' ) ).toHaveFocus();
		await user.keyboard( '{Enter}' );

		// Provider: the focus moves to the step heading.
		const heading = await screen.findByTestId( 'sortcapy-setup-heading' );
		await waitFor( () => expect( heading ).toHaveFocus() );
		expect( heading ).toHaveTextContent( 'Provider' );
		await user.click( await screen.findByTestId( 'sortcapy-setup-next' ) );

		// Guide: official links only, opened in a new tab.
		const links = await screen.findAllByRole( 'link' );
		for ( const link of links ) {
			expect( link.getAttribute( 'href' ) ).toMatch(
				/^https:\/\/openrouter\.ai(\/|$)/
			);
			expect( link ).toHaveAttribute( 'target', '_blank' );
		}
		await user.click(
			screen.getByRole( 'button', { name: 'I have my key' } )
		);

		// Key: tested first, saved only once the provider accepted it.
		await user.type( await screen.findByLabelText( 'API key' ), FAKE_KEY );
		expect( screen.getByTestId( 'sortcapy-setup-next' ) ).toBeDisabled();
		await user.click( screen.getByTestId( 'sortcapy-setup-test' ) );
		await waitFor( () =>
			expect( screen.getByTestId( 'sortcapy-setup-next' ) ).toBeEnabled()
		);
		expect(
			calls( 'POST', '/sortcapy/v1/settings/test-key' )[ 0 ]?.data
		).toEqual( { provider: 'openrouter', api_key: FAKE_KEY } );
		expect( calls( 'POST', '/sortcapy/v1/settings' )[ 0 ]?.data ).toEqual( {
			api_key: FAKE_KEY,
		} );
		await user.click( screen.getByTestId( 'sortcapy-setup-next' ) );

		// Cost: range, model, price and the one-item-per-request assumption.
		expect(
			await screen.findByTestId( 'sortcapy-setup-cost' )
		).toHaveTextContent( /\$0\.00882 to \$0\.0265 per month/ );
		expect( screen.getByText( /typesafe\/jev-1\.14/ ) ).toBeInTheDocument();
		expect(
			screen.getByText( /one item per request/ )
		).toBeInTheDocument();
		expect( screen.getByText( 'Not counted' ) ).toBeInTheDocument();
		await user.click( screen.getByTestId( 'sortcapy-setup-next' ) );

		// Done.
		expect(
			await screen.findByTestId( 'sortcapy-setup-sources' )
		).toBeInTheDocument();
		expect( calls( 'POST', '/sortcapy/v1/onboarding' )[ 0 ]?.data ).toEqual(
			{ status: 'done' }
		);
	} );

	it( 'does not save a key the provider refused', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings(),
			'POST /sortcapy/v1/settings/test-key': () => ( {
				ok: false,
				provider: 'openrouter',
				model_requested: 'typesafe/jev-1.14',
				model_served: null,
				latency_ms: 120,
				usage: null,
				error: {
					code: 'authentication',
					message: 'OpenRouter refused the key.',
					upstream_status: 401,
				},
			} ),
		} );
		render( <App screen="home" onboarding /> );

		await user.click( screen.getByTestId( 'sortcapy-setup-start' ) );
		await user.click( await screen.findByTestId( 'sortcapy-setup-next' ) );
		await user.click(
			await screen.findByRole( 'button', { name: 'I have my key' } )
		);
		await user.type( await screen.findByLabelText( 'API key' ), FAKE_KEY );
		await user.click( screen.getByTestId( 'sortcapy-setup-test' ) );

		expect(
			await screen.findByText( 'OpenRouter refused the key.' )
		).toBeInTheDocument();
		expect( calls( 'POST', '/sortcapy/v1/settings' ) ).toHaveLength( 0 );
		expect( screen.getByTestId( 'sortcapy-setup-next' ) ).toBeDisabled();
	} );

	it( 'starts the demo from the welcome step', async () => {
		const user = userEvent.setup();
		const reload = vi
			.spyOn( page, 'reload' )
			.mockImplementation( () => {} );
		routeApi( {
			'POST /sortcapy/v1/settings': () => ( {
				...settings(),
				demo: true,
			} ),
			'POST /sortcapy/v1/onboarding': () => ( {
				status: 'skipped',
				needed: false,
			} ),
			'GET /sortcapy/v1/settings': () => settings(),
		} );
		render( <App screen="home" onboarding /> );

		await user.click( screen.getByTestId( 'sortcapy-setup-demo' ) );
		await waitFor( () => expect( reload ).toHaveBeenCalled() );
		expect( calls( 'POST', '/sortcapy/v1/settings' )[ 0 ]?.data ).toEqual( {
			demo: true,
		} );
		reload.mockRestore();
	} );

	it( 'is never shown in demo mode or to reviewers', () => {
		mockedApiFetch.mockImplementation( () => new Promise( () => {} ) );
		const { unmount } = render( <App screen="home" onboarding demo /> );
		expect( screen.queryByTestId( 'sortcapy-setup' ) ).toBeNull();
		expect(
			screen.getByTestId( 'sortcapy-demo-banner' )
		).toBeInTheDocument();
		unmount();
		render( <App screen="home" onboarding canManage={ false } /> );
		expect( screen.queryByTestId( 'sortcapy-setup' ) ).toBeNull();
	} );
} );
