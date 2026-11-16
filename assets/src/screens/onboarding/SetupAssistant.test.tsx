import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type { MonthlyEstimate } from '@/api/onboarding';
import type {
	KeyDescription,
	ModelInfo,
	ProviderInfo,
	Settings,
} from '@/api/settings';
import { page } from '@/lib/page';
import { shadowInfo } from '@/test/shadow';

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

function model(
	id: string,
	family: ModelInfo[ 'family' ] = 'jev',
	price = 0.042
): ModelInfo {
	return {
		id,
		label: id,
		family,
		context_tokens: 32000,
		list_price: price,
		output_price: 0,
		price,
		text_limit: 30000,
		inputs: [ 'text' ],
		zero_data_retention: true,
	};
}

const ACCOUNT_ID = '0123456789abcdef0123456789abcdef';

function provider(
	id: ProviderInfo[ 'id' ],
	has = false,
	accountId: string | null = null
): ProviderInfo {
	const labels = {
		openrouter: 'OpenRouter',
		typesafe: 'TypeSafe',
		vercel: 'Vercel AI Gateway',
		cloudflare: 'Cloudflare',
		google: 'Google AI Studio',
	};
	const urls = {
		openrouter: 'https://openrouter.ai/settings/keys',
		typesafe: 'https://console.typesafe.ai/keys',
		vercel: 'https://vercel.com/docs/ai-gateway/authentication-and-byok',
		cloudflare: 'https://dash.cloudflare.com/profile/api-tokens',
		google: 'https://aistudio.google.com/apikey',
	};
	const cloudflare = id === 'cloudflare';
	const first = cloudflare ? 'typesafe/jev-1.14.0' : 'typesafe/jev-1.14';
	return {
		id,
		label: labels[ id ],
		models: cloudflare
			? [ model( first ), model( '@cf/cloudflare/clef-flash', 'clef' ) ]
			: [ model( first ) ],
		default_model: first,
		model: first,
		key_url: urls[ id ],
		privacy_url: 'https://example.com/privacy',
		key: key( has ),
		account: {
			required: cloudflare,
			account_id: accountId,
			source: accountId ? 'database' : 'none',
			constant_name: cloudflare ? 'SORTCAPY_CLOUDFLARE_ACCOUNT_ID' : null,
			constant_defined: false,
		},
	};
}

function settings(
	has = false,
	selected: ProviderInfo[ 'id' ] = 'openrouter',
	accountId: string | null = null
): Settings {
	const providers = (
		[ 'openrouter', 'typesafe', 'vercel', 'cloudflare' ] as const
	 ).map( ( id ) =>
		provider(
			id,
			has && id === selected,
			id === 'cloudflare' ? accountId : null
		)
	);
	const current = providers.find( ( item ) => item.id === selected )!;
	return {
		provider: selected,
		model: current.model,
		privacy: {
			openrouter_zdr: true,
			openrouter_deny_data_collection: true,
			vercel_disallow_prompt_training: true,
			vercel_zero_data_retention: false,
			cloudflare_skip_payload_logs: true,
		},
		price: 0.042,
		text_limit: 30000,
		key: current.key,
		providers,
		retention: { raw_days: 15, decision_days: 90, feedback_days: 0 },
		demo: false,
		demo_available: ! has,
		follows_network: false,
		erase_on_uninstall: true,
		breaker: {
			open: false,
			until: null,
			reason: null,
			provider: null,
			key_refused: false,
		},
		shadow: shadowInfo(),
		connector: {
			supported: false,
			available: false,
			in_use: false,
			providers: [],
			acts_alone: false,
			settings_url: '/wp-admin/options-connectors.php',
		},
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
			'GET /sortcapy/v1/sources': () => ( {
				has_key: true,
				rejected: [],
				sources: [
					{
						id: 'cf7',
						label: 'Contact Form 7',
						group: 'forms',
						available: true,
					},
					{
						id: 'wpforms',
						label: 'WPForms',
						group: 'forms',
						available: false,
					},
					{
						id: 'comments',
						label: 'Comments',
						group: 'comments',
						available: true,
					},
				],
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

		// Done: contact forms and comments first, the others one click away.
		const go = vi.spyOn( page, 'go' ).mockImplementation( () => {} );
		expect(
			await screen.findByTestId( 'sortcapy-setup-sources' )
		).toHaveTextContent( 'Other sources' );
		const forms = screen.getByTestId( 'sortcapy-setup-forms' );
		expect(
			await within( forms ).findByText(
				/Found on this site: Contact Form 7./
			)
		).toBeInTheDocument();
		await user.click(
			within( forms ).getByRole( 'button', {
				name: 'Protect: Contact forms',
			} )
		);
		expect( go ).toHaveBeenCalledWith(
			'admin.php?page=sortcapy-sources#forms'
		);
		await user.click(
			screen.getByRole( 'button', { name: 'Protect: Comments' } )
		);
		expect( go ).toHaveBeenLastCalledWith(
			'admin.php?page=sortcapy-sources#comments'
		);
		go.mockRestore();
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

	it( 'asks Cloudflare for the account ID and the model', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings(),
			'POST /sortcapy/v1/settings/test-key': () => ( {
				ok: true,
				provider: 'cloudflare',
				model_requested: '@cf/cloudflare/clef-flash',
				model_served: 'clef-flash',
				latency_ms: 210,
				usage: { input_tokens: 269, output_tokens: 0, cost: null },
				error: null,
			} ),
			'POST /sortcapy/v1/settings': ( call ) =>
				call.data?.provider
					? settings( false, 'cloudflare' )
					: settings( true, 'cloudflare', ACCOUNT_ID ),
		} );
		render( <App screen="home" onboarding /> );

		await user.click( screen.getByTestId( 'sortcapy-setup-start' ) );
		await user.click(
			await screen.findByRole( 'radio', { name: /^Cloudflare/ } )
		);
		await user.click( screen.getByTestId( 'sortcapy-setup-next' ) );
		expect( calls( 'POST', '/sortcapy/v1/settings' )[ 0 ]?.data ).toEqual( {
			provider: 'cloudflare',
		} );

		// Guide: Cloudflare's own steps and pages, not Vercel's.
		expect(
			await screen.findByText( /Workers AI › Read/ )
		).toBeInTheDocument();
		for ( const link of screen.getAllByRole( 'link' ) ) {
			expect( link.getAttribute( 'href' ) ).toMatch(
				/^https:\/\/(dash|developers)\.cloudflare\.com(\/|$)/
			);
		}
		await user.click(
			screen.getByRole( 'button', { name: 'I have my key' } )
		);

		// Key: nothing can be tested without a valid account ID.
		await user.type( await screen.findByLabelText( 'API key' ), FAKE_KEY );
		expect( screen.getByTestId( 'sortcapy-setup-test' ) ).toBeDisabled();
		await user.type(
			screen.getByLabelText( 'Account ID' ),
			ACCOUNT_ID.toUpperCase()
		);
		expect( screen.getByTestId( 'sortcapy-setup-test' ) ).toBeEnabled();
		await user.click( screen.getByTestId( 'sortcapy-setup-test' ) );
		await waitFor( () =>
			expect( screen.getByTestId( 'sortcapy-setup-next' ) ).toBeEnabled()
		);
		expect(
			calls( 'POST', '/sortcapy/v1/settings/test-key' )[ 0 ]?.data
		).toEqual( {
			provider: 'cloudflare',
			api_key: FAKE_KEY,
			account_id: ACCOUNT_ID,
		} );
		expect( calls( 'POST', '/sortcapy/v1/settings' )[ 1 ]?.data ).toEqual( {
			api_key: FAKE_KEY,
			account_id: ACCOUNT_ID,
		} );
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
