import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type { SiteEstimate } from '@/api/onboarding';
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

const estimate: SiteEstimate = {
	days: 30,
	sources: [
		{
			id: 'cf7',
			label: 'Contact Form 7',
			group: 'forms',
			enabled: false,
			count: null,
			waiting: null,
		},
		{
			id: 'comments',
			label: 'Comments',
			group: 'comments',
			enabled: false,
			count: 1200,
			waiting: 6,
		},
		{
			id: 'registrations',
			label: 'Registrations',
			group: 'community',
			enabled: false,
			count: 3,
			waiting: null,
		},
	],
	item_nanos: 22050,
};

const usage = {
	enabled: false,
	heard: '',
	endpoint: 'https://example.com/usage',
	preview: { payload: { data: { sortcapy: '1.0.0' } } },
};

const accepted = {
	ok: true,
	provider: 'openrouter',
	model_requested: 'typesafe/jev-1.14',
	model_served: 'typesafe/jev-1.14-20261014',
	latency_ms: 340,
	usage: { input_tokens: 290, output_tokens: 3, cost: 0.000012 },
	error: null,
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

	/**
	 * A site with a key already accepted, opened on the "Protect" step.
	 * @param user
	 * @param found
	 * @param more
	 */
	async function openProtect(
		user: ReturnType< typeof userEvent.setup >,
		found: SiteEstimate = estimate,
		more: Parameters< typeof routeApi >[ 0 ] = {}
	) {
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings( true ),
			'POST /sortcapy/v1/settings/test-key': () => accepted,
			'GET /sortcapy/v1/onboarding/estimate': () => found,
			'POST /sortcapy/v1/onboarding': () => ( {
				status: 'done',
				needed: false,
			} ),
			...more,
		} );
		render( <App screen="home" onboarding /> );
		await user.click( screen.getByTestId( 'sortcapy-setup-start' ) );
		await user.click( await screen.findByTestId( 'sortcapy-setup-test' ) );
		await screen.findByTestId( 'sortcapy-setup-next' );
	}

	it( 'goes from the welcome to sorting that is on', async () => {
		const user = userEvent.setup();
		let saved = false;
		const go = vi.spyOn( page, 'go' ).mockImplementation( () => {} );
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings( saved ),
			'POST /sortcapy/v1/settings/test-key': () => accepted,
			'POST /sortcapy/v1/settings': () => {
				saved = true;
				return settings( true );
			},
			'GET /sortcapy/v1/onboarding/estimate': () => estimate,
			'POST /sortcapy/v1/onboarding': () => ( {
				status: 'done',
				needed: false,
			} ),
			'POST /sortcapy/v1/jobs': () => ( { id: 1 } ),
		} );
		render( <App screen="home" onboarding /> );

		expect(
			screen.getByRole( 'heading', { name: 'Set up SortCapy' } )
		).toBeInTheDocument();
		const steps = screen.getByRole( 'navigation', { name: 'Setup steps' } );
		expect(
			within( steps ).getByText( 'Welcome' ).closest( 'li' )
		).toHaveAttribute( 'aria-current', 'step' );

		// Welcome: the first button starts.
		await user.tab();
		expect( screen.getByTestId( 'sortcapy-setup-start' ) ).toHaveFocus();
		await user.keyboard( '{Enter}' );

		// Connect: official links only, opened in a new tab.
		await screen.findByLabelText( 'API key' );
		for ( const link of screen.getAllByRole( 'link' ) ) {
			expect( link.getAttribute( 'href' ) ).toMatch(
				/^https:\/\/openrouter\.ai(\/|$)/
			);
			expect( link ).toHaveAttribute( 'target', '_blank' );
		}

		// Tested first, saved only once the provider accepted it.
		expect( screen.getByTestId( 'sortcapy-setup-test' ) ).toBeDisabled();
		await user.type( screen.getByLabelText( 'API key' ), FAKE_KEY );
		await user.keyboard( '{Enter}' );
		await waitFor( () =>
			expect(
				screen.getByTestId( 'sortcapy-setup-heading' )
			).toHaveTextContent( 'What should be sorted?' )
		);
		expect( screen.getByTestId( 'sortcapy-setup-heading' ) ).toHaveFocus();
		expect(
			calls( 'POST', '/sortcapy/v1/settings/test-key' )[ 0 ]?.data
		).toEqual( { provider: 'openrouter', api_key: FAKE_KEY } );
		expect( calls( 'POST', '/sortcapy/v1/settings' )[ 0 ]?.data ).toEqual( {
			api_key: FAKE_KEY,
		} );

		// Protect: forms and comments are on, the rest is one click away.
		expect(
			await screen.findByRole( 'switch', { name: /Comments/ } )
		).toBeChecked();
		expect(
			screen.getByRole( 'switch', { name: /Contact Form 7/ } )
		).toBeChecked();
		expect(
			screen.queryByRole( 'switch', { name: /Registrations/ } )
		).toBeNull();
		await user.click(
			screen.getByRole( 'button', { name: 'Show 1 more integration' } )
		);
		expect(
			screen.getByRole( 'switch', { name: /Registrations/ } )
		).not.toBeChecked();
		expect( screen.getByTestId( 'sortcapy-setup-cost' ) ).toHaveTextContent(
			'Less than $0.03 a month, based on your last 30 days.'
		);
		await user.click(
			screen.getByRole( 'button', { name: 'Turn on sorting' } )
		);

		// Done: both are really on, and the waiting comments can follow.
		expect(
			await screen.findByRole( 'heading', { name: 'Sorting is on' } )
		).toHaveFocus();
		expect( calls( 'POST', '/sortcapy/v1/onboarding' )[ 0 ]?.data ).toEqual(
			{ status: 'done', sources: [ 'cf7', 'comments' ] }
		);
		expect(
			screen.getByText( /Contact Form 7, Comments/ )
		).toBeInTheDocument();
		expect( screen.getByText( /less than \$0\.01\./ ) ).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'button', {
				name: 'Also sort the 6 comments waiting',
			} )
		);
		await waitFor( () =>
			expect( go ).toHaveBeenCalledWith( 'admin.php?page=sortcapy-bulk' )
		);
		expect( calls( 'POST', '/sortcapy/v1/jobs' )[ 0 ]?.data ).toMatchObject(
			{ source: 'comments', status: 'pending', unclassified: true }
		);
		go.mockRestore();
	} );

	it( 'keeps what is already on', async () => {
		const user = userEvent.setup();
		await openProtect( user, {
			...estimate,
			sources: estimate.sources.map( ( source ) => ( {
				...source,
				enabled: source.id === 'registrations',
			} ) ),
		} );

		expect(
			screen.getByRole( 'switch', { name: /Registrations/ } )
		).toBeChecked();
		expect(
			screen.getByRole( 'switch', { name: /Contact Form 7/ } )
		).not.toBeChecked();
		await user.click( screen.getByRole( 'switch', { name: /Comments/ } ) );
		await user.click( screen.getByTestId( 'sortcapy-setup-next' ) );

		await screen.findByRole( 'heading', { name: 'Sorting is on' } );
		expect( calls( 'POST', '/sortcapy/v1/onboarding' )[ 0 ]?.data ).toEqual(
			{ status: 'done', sources: [ 'registrations', 'comments' ] }
		);
	} );

	it( 'gives an example on a new site, and can end with nothing on', async () => {
		const user = userEvent.setup();
		await openProtect( user, {
			...estimate,
			sources: [ { ...estimate.sources[ 1 ]!, count: 0, waiting: 0 } ],
		} );

		expect( screen.getByTestId( 'sortcapy-setup-cost' ) ).toHaveTextContent(
			'Example: 1,000 messages cost less than $0.03.'
		);
		await user.click( screen.getByRole( 'switch', { name: /Comments/ } ) );
		await user.click(
			screen.getByRole( 'button', { name: 'Continue without sorting' } )
		);
		expect(
			await screen.findByRole( 'heading', {
				name: 'SortCapy is connected',
			} )
		).toBeInTheDocument();
	} );

	it( 'stays on the step when an integration cannot be turned on', async () => {
		const user = userEvent.setup();
		await openProtect( user, estimate, {
			'POST /sortcapy/v1/onboarding': () =>
				Promise.reject( new Error( 'Server error' ) ),
		} );
		await user.click( screen.getByTestId( 'sortcapy-setup-next' ) );

		expect( await screen.findByRole( 'alert' ) ).toBeInTheDocument();
		expect( screen.getByTestId( 'sortcapy-setup-next' ) ).toBeEnabled();
		expect(
			screen.getByTestId( 'sortcapy-setup-heading' )
		).toHaveTextContent( 'What should be sorted?' );
	} );

	it( 'does not save a key the provider refused', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings(),
			'POST /sortcapy/v1/settings/test-key': () => ( {
				...accepted,
				ok: false,
				model_served: null,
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
		await user.type( await screen.findByLabelText( 'API key' ), FAKE_KEY );
		await user.click( screen.getByTestId( 'sortcapy-setup-test' ) );

		expect(
			await screen.findByText( 'OpenRouter refused the key.' )
		).toBeInTheDocument();
		expect( calls( 'POST', '/sortcapy/v1/settings' ) ).toHaveLength( 0 );
		expect( screen.getByLabelText( 'API key' ) ).toBeInTheDocument();
	} );

	it( 'asks Cloudflare for the account ID and saves all at once', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings(),
			'POST /sortcapy/v1/settings/test-key': () => accepted,
			'POST /sortcapy/v1/settings': () =>
				settings( true, 'cloudflare', ACCOUNT_ID ),
			'GET /sortcapy/v1/onboarding/estimate': () => estimate,
		} );
		render( <App screen="home" onboarding /> );

		await user.click( screen.getByTestId( 'sortcapy-setup-start' ) );
		await screen.findByLabelText( 'API key' );
		expect( screen.queryByRole( 'radio', { name: /Vercel/ } ) ).toBeNull();
		await user.click(
			screen.getByRole( 'button', { name: 'Other providers' } )
		);
		await user.click(
			screen.getByRole( 'radio', { name: /^Cloudflare/ } )
		);

		// Cloudflare's own steps and pages.
		expect(
			await screen.findByText( /Workers AI › Read, and copy/ )
		).toBeInTheDocument();
		for ( const link of screen.getAllByRole( 'link' ) ) {
			expect( link.getAttribute( 'href' ) ).toMatch(
				/^https:\/\/(dash|developers)\.cloudflare\.com(\/|$)/
			);
		}
		// The recommended model is chosen; the others are one click away.
		expect( screen.queryByRole( 'table' ) ).toBeNull();
		await user.click(
			screen.getByRole( 'button', { name: 'Choose another model' } )
		);
		expect( screen.getByRole( 'table' ) ).toBeInTheDocument();

		// Nothing can be tested without a valid account ID.
		await user.type( screen.getByLabelText( 'API key' ), FAKE_KEY );
		expect( screen.getByTestId( 'sortcapy-setup-test' ) ).toBeDisabled();
		await user.type(
			screen.getByLabelText( 'Account ID' ),
			ACCOUNT_ID.toUpperCase()
		);
		await user.click( screen.getByTestId( 'sortcapy-setup-test' ) );
		await screen.findByTestId( 'sortcapy-setup-next' );
		const typed = { api_key: FAKE_KEY, account_id: ACCOUNT_ID };
		expect(
			calls( 'POST', '/sortcapy/v1/settings/test-key' )[ 0 ]?.data
		).toEqual( { provider: 'cloudflare', ...typed } );
		expect( calls( 'POST', '/sortcapy/v1/settings' )[ 0 ]?.data ).toEqual( {
			provider: 'cloudflare',
			...typed,
		} );
	} );

	it( 'asks for the consent to statistics without ticking it', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings(),
			'GET /sortcapy/v1/usage': () => usage,
			'POST /sortcapy/v1/usage': ( call ) => ( {
				...usage,
				...call.data,
			} ),
		} );
		render( <App screen="home" onboarding /> );

		const box = await screen.findByRole( 'checkbox', {
			name: 'Share anonymous usage statistics',
		} );
		expect( box ).not.toBeChecked();
		await user.click(
			screen.getByRole( 'button', { name: 'See what is sent' } )
		);
		expect(
			within( screen.getByRole( 'dialog' ) ).getByText(
				/"sortcapy": "1\.0\.0"/
			)
		).toBeInTheDocument();
		await user.keyboard( '{Escape}' );
		expect( calls( 'POST', '/sortcapy/v1/usage' ) ).toHaveLength( 0 );

		await user.click( box );
		await waitFor( () => expect( box ).toBeChecked() );
		expect( calls( 'POST', '/sortcapy/v1/usage' )[ 0 ]?.data ).toEqual( {
			enabled: true,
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
