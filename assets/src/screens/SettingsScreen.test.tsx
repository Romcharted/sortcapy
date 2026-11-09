import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type {
	AccountDescription,
	KeyDescription,
	KeyTestResult,
	ModelInfo,
	ProviderInfo,
	Settings,
} from '@/api/settings';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

const FAKE_KEY = 'sk-or-v1-vitest-fake-key-0000';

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

function jev( id: string, price = 0.042 ): ModelInfo {
	return {
		id,
		label: id.includes( '1.13' ) ? 'Jev 1.13' : 'Jev 1.14',
		family: 'jev',
		context_tokens: 32000,
		list_price: 0.042,
		price,
		text_limit: 30000,
	};
}

function clef(
	name: string,
	label: string,
	context: number,
	price: number,
	limit: number
): ModelInfo {
	return {
		id: `@cf/cloudflare/${ name }`,
		label,
		family: 'clef',
		context_tokens: context,
		list_price: price,
		price,
		text_limit: limit,
	};
}

const noAccount: AccountDescription = {
	required: false,
	account_id: null,
	source: 'none',
	constant_name: null,
	constant_defined: false,
};

function provider(
	id: ProviderInfo[ 'id' ],
	overrides: Partial< ProviderInfo > = {}
): ProviderInfo {
	const base: Record< ProviderInfo[ 'id' ], ProviderInfo > = {
		openrouter: {
			id: 'openrouter',
			label: 'OpenRouter',
			models: [ jev( 'typesafe/jev-1.14' ), jev( 'typesafe/jev-1.13' ) ],
			default_model: 'typesafe/jev-1.14',
			model: 'typesafe/jev-1.14',
			key_url: 'https://openrouter.ai/settings/keys',
			privacy_url:
				'https://openrouter.ai/docs/guides/privacy/data-collection',
			key: key(),
			account: noAccount,
		},
		typesafe: {
			id: 'typesafe',
			label: 'TypeSafe',
			models: [ jev( 'jev-1.14.0' ), jev( 'jev-1.13.0' ) ],
			default_model: 'jev-1.14.0',
			model: 'jev-1.14.0',
			key_url: 'https://console.typesafe.ai/keys',
			privacy_url: 'https://typesafe.ai/legal/privacy-policy',
			key: key( { constant_name: 'SORTCAPY_TYPESAFE_API_KEY' } ),
			account: noAccount,
		},
		vercel: {
			id: 'vercel',
			label: 'Vercel AI Gateway',
			models: [ jev( 'typesafe-ai/jev-1.14.0' ) ],
			default_model: 'typesafe-ai/jev-1.14.0',
			model: 'typesafe-ai/jev-1.14.0',
			key_url:
				'https://vercel.com/docs/ai-gateway/authentication-and-byok',
			privacy_url:
				'https://vercel.com/docs/ai-gateway/security-and-compliance/zdr',
			key: key( { constant_name: 'SORTCAPY_VERCEL_API_KEY' } ),
			account: noAccount,
		},
		cloudflare: {
			id: 'cloudflare',
			label: 'Cloudflare',
			models: [
				jev( 'typesafe/jev-1.14.0' ),
				clef( 'clef-flash', 'Clef Flash', 24576, 0.038, 22000 ),
				clef( 'clef', 'Clef', 65536, 0.24, 58000 ),
				clef( 'clef-omni', 'Clef Omni', 64000, 0.15, 58000 ),
			],
			default_model: 'typesafe/jev-1.14.0',
			model: 'typesafe/jev-1.14.0',
			key_url: 'https://dash.cloudflare.com/profile/api-tokens',
			privacy_url: 'https://www.cloudflare.com/privacypolicy/',
			key: key( { constant_name: 'SORTCAPY_CLOUDFLARE_API_TOKEN' } ),
			account: {
				required: true,
				account_id: null,
				source: 'none',
				constant_name: 'SORTCAPY_CLOUDFLARE_ACCOUNT_ID',
				constant_defined: false,
			},
		},
	};
	return { ...base[ id ], ...overrides };
}

function settings( providers: ProviderInfo[] = [] ): Settings {
	const list = [ 'openrouter', 'typesafe', 'vercel', 'cloudflare' ].map(
		( id ) =>
			providers.find( ( item ) => item.id === id ) ??
			provider( id as ProviderInfo[ 'id' ] )
	);
	return {
		provider: 'openrouter',
		model: 'typesafe/jev-1.14',
		privacy: {
			openrouter_zdr: true,
			openrouter_deny_data_collection: true,
			vercel_disallow_prompt_training: true,
			vercel_zero_data_retention: false,
			cloudflare_skip_payload_logs: true,
		},
		price: 0.042,
		text_limit: 30000,
		key: list[ 0 ]!.key,
		providers: list,
		retention: { raw_days: 15, decision_days: 90, feedback_days: 0 },
		demo: false,
		demo_available: true,
		erase_on_uninstall: true,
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

const savedKey = key( {
	has_key: true,
	source: 'database',
	fingerprint: '5c195f96',
	status: 'ok',
	updated_at: 1793805710,
} );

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
		try {
			return Promise.resolve( handler( call ) );
		} catch ( error ) {
			return Promise.reject( error );
		}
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

describe( 'SettingsScreen', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
	} );

	it( 'saves a key, clears the field and shows only the fingerprint', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings(),
			'POST /sortcapy/v1/settings': () =>
				settings( [ provider( 'openrouter', { key: savedKey } ) ] ),
		} );
		render( <App screen="settings" /> );

		const input = await screen.findByLabelText( 'API key' );
		expect( input ).toHaveAttribute( 'type', 'password' );
		expect( input ).toHaveAttribute( 'autocomplete', 'new-password' );
		await user.type( input, FAKE_KEY );
		await user.click(
			screen.getByRole( 'button', { name: 'Save settings' } )
		);

		expect(
			await screen.findByText( 'Settings saved.' )
		).toBeInTheDocument();
		expect(
			calls( 'POST', '/sortcapy/v1/settings' )[ 0 ]?.data
		).toMatchObject( {
			provider: 'openrouter',
			model: 'typesafe/jev-1.14',
			api_key: FAKE_KEY,
		} );
		expect(
			screen.getByText( 'Key saved · fingerprint 5c195f96' )
		).toBeInTheDocument();
		expect( screen.getByLabelText( 'Replace the API key' ) ).toHaveValue(
			''
		);
		expect( document.body.innerHTML ).not.toContain( FAKE_KEY );
	} );

	it( 'does not send an empty key when only the model changes', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () =>
				settings( [ provider( 'openrouter', { key: savedKey } ) ] ),
			'POST /sortcapy/v1/settings': () =>
				settings( [ provider( 'openrouter', { key: savedKey } ) ] ),
		} );
		render( <App screen="settings" /> );

		const save = await screen.findByRole( 'button', {
			name: 'Save settings',
		} );
		expect( save ).toBeDisabled();

		await user.click(
			screen.getByRole( 'switch', { name: 'Zero data retention only' } )
		);
		await user.click( save );

		await screen.findByText( 'Settings saved.' );
		const data = calls( 'POST', '/sortcapy/v1/settings' )[ 0 ]?.data;
		expect( data ).not.toHaveProperty( 'api_key' );
		expect( data?.privacy ).toMatchObject( { openrouter_zdr: false } );
	} );

	it( 'saves the unit price and refuses an invalid one', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () =>
				settings( [ provider( 'openrouter', { key: savedKey } ) ] ),
			'POST /sortcapy/v1/settings': () => ( {
				...settings( [
					provider( 'openrouter', {
						key: savedKey,
						models: [
							jev( 'typesafe/jev-1.14', 0.05 ),
							jev( 'typesafe/jev-1.13' ),
						],
					} ),
				] ),
				price: 0.05,
			} ),
		} );
		render( <App screen="settings" /> );

		const field = await screen.findByLabelText(
			'Price of Jev 1.14 per million input tokens (USD)'
		);
		expect( field ).toHaveValue( 0.042 );
		const save = screen.getByRole( 'button', { name: 'Save settings' } );

		await user.clear( field );
		await user.type( field, '500' );
		expect(
			screen.getByText( 'Enter a number between 0 and 100.' )
		).toBeVisible();
		expect( save ).toBeDisabled();

		await user.clear( field );
		await user.type( field, '0.05' );
		await user.click( save );

		await screen.findByText( 'Settings saved.' );
		expect(
			calls( 'POST', '/sortcapy/v1/settings' )[ 0 ]?.data
		).toMatchObject( { price: 0.05 } );
		expect( field ).toHaveValue( 0.05 );
	} );

	it( 'asks for the Cloudflare account ID and shows what the model reads', async () => {
		const user = userEvent.setup();
		const cloudflare = provider( 'cloudflare', {
			key: {
				...savedKey,
				constant_name: 'SORTCAPY_CLOUDFLARE_API_TOKEN',
			},
			model: '@cf/cloudflare/clef',
		} );
		routeApi( {
			'GET /sortcapy/v1/settings': () => ( {
				...settings( [ cloudflare ] ),
				provider: 'cloudflare',
				model: '@cf/cloudflare/clef',
				price: 0.24,
				text_limit: 58000,
			} ),
			'POST /sortcapy/v1/settings': () => ( {
				...settings( [
					{
						...cloudflare,
						account: {
							...cloudflare.account,
							account_id: '0123456789abcdef0123456789abcdef',
							source: 'database',
						},
					},
				] ),
				provider: 'cloudflare',
				model: '@cf/cloudflare/clef',
			} ),
		} );
		render( <App screen="settings" /> );

		const account = await screen.findByLabelText( 'Account ID' );
		expect(
			screen.getByTestId( 'sortcapy-model-facts' )
		).toHaveTextContent(
			'Reads 65,536 tokens; SortCapy sends at most 58,000 characters'
		);
		expect(
			screen.getByText( /Cloudflare publishes Clef without a version/ )
		).toBeInTheDocument();
		expect(
			screen.getByTestId( 'sortcapy-key-cloudflare-hint' )
		).toHaveTextContent( 'Account › Workers AI › Read' );
		expect(
			screen.getByLabelText(
				'Price of Clef per million input tokens (USD)'
			)
		).toHaveValue( 0.24 );
		expect(
			screen.getByRole( 'button', { name: 'Test connection' } )
		).toBeDisabled();

		await user.type( account, 'not-an-account' );
		expect(
			screen.getByText(
				'An account ID has 32 characters, digits and letters a to f.'
			)
		).toBeVisible();
		const save = screen.getByRole( 'button', { name: 'Save settings' } );
		expect( save ).toBeDisabled();

		await user.clear( account );
		await user.type( account, '0123456789ABCDEF0123456789ABCDEF' );
		expect(
			screen.getByRole( 'button', { name: 'Test connection' } )
		).toBeEnabled();
		await user.click( save );

		await screen.findByText( 'Settings saved.' );
		const data = calls( 'POST', '/sortcapy/v1/settings' )[ 0 ]?.data;
		expect( data ).toMatchObject( {
			provider: 'cloudflare',
			model: '@cf/cloudflare/clef',
			account_id: '0123456789abcdef0123456789abcdef',
		} );
		expect( data ).not.toHaveProperty( 'price' );
		expect( data ).not.toHaveProperty( 'api_key' );
	} );

	it( 'makes the field read-only when the key is defined in wp-config.php', async () => {
		routeApi( {
			'GET /sortcapy/v1/settings': () =>
				settings( [
					provider( 'openrouter', {
						key: key( {
							has_key: true,
							source: 'constant',
							constant_defined: true,
							fingerprint: 'abcd1234',
							status: 'ok',
						} ),
					} ),
				] ),
		} );
		render( <App screen="settings" /> );

		const field = await screen.findByTestId( 'sortcapy-key-readonly' );
		expect( field ).toHaveAttribute( 'readonly' );
		expect( field ).toHaveValue( 'Defined in wp-config.php' );
		expect(
			screen.getByText( /SORTCAPY_OPENROUTER_API_KEY constant/ )
		).toBeInTheDocument();
		expect(
			screen.queryByTestId( 'sortcapy-key-input' )
		).not.toBeInTheDocument();
	} );

	it( 'tests a typed key without saving it and shows a clear error', async () => {
		const user = userEvent.setup();
		const failure: KeyTestResult = {
			ok: false,
			provider: 'openrouter',
			model_requested: 'typesafe/jev-1.14',
			model_served: null,
			latency_ms: 150,
			usage: null,
			error: {
				code: 'authentication',
				message:
					'OpenRouter rejected this API key. Check that you copied the whole key.',
				upstream_status: 401,
			},
		};
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings(),
			'POST /sortcapy/v1/settings/test-key': () => failure,
		} );
		render( <App screen="settings" /> );

		const test = await screen.findByRole( 'button', {
			name: 'Test connection',
		} );
		expect( test ).toBeDisabled();

		await user.type(
			screen.getByLabelText( 'API key' ),
			'sk-or-v1-wrong-key'
		);
		await user.click( test );

		const alert = await screen.findByTestId( 'sortcapy-test-result' );
		expect(
			within( alert ).getByText( 'Connection failed' )
		).toBeInTheDocument();
		expect(
			within( alert ).getByText( /OpenRouter rejected this API key/ )
		).toBeInTheDocument();
		expect(
			within( alert ).getByText( 'Code: authentication (HTTP 401)' )
		).toBeInTheDocument();
		expect( calls( 'POST', '/sortcapy/v1/settings' ) ).toHaveLength( 0 );
		expect(
			calls( 'POST', '/sortcapy/v1/settings/test-key' )[ 0 ]?.data
		).toEqual( {
			provider: 'openrouter',
			model: 'typesafe/jev-1.14',
			api_key: 'sk-or-v1-wrong-key',
		} );
	} );

	it( 'tests the saved key and shows the model that answered', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () =>
				settings( [ provider( 'openrouter', { key: savedKey } ) ] ),
			'POST /sortcapy/v1/settings/test-key': () => ( {
				ok: true,
				provider: 'openrouter',
				model_requested: 'typesafe/jev-1.14',
				model_served: 'typesafe/jev-1.14-20261014',
				latency_ms: 274,
				usage: {
					input_tokens: 290,
					output_tokens: 21,
					cost: 0.00001218,
				},
				error: null,
			} ),
		} );
		render( <App screen="settings" /> );

		await user.click(
			await screen.findByRole( 'button', { name: 'Test connection' } )
		);

		const alert = await screen.findByTestId( 'sortcapy-test-result' );
		expect(
			within( alert ).getByText( 'Connected to the model' )
		).toBeInTheDocument();
		expect(
			within( alert ).getByText(
				'Answered by typesafe/jev-1.14-20261014 in 274 ms.'
			)
		).toBeInTheDocument();
		expect(
			within( alert ).getByText( '290 input tokens, $0.000012.' )
		).toBeInTheDocument();
		expect(
			calls( 'POST', '/sortcapy/v1/settings/test-key' )[ 0 ]?.data
		).not.toHaveProperty( 'api_key' );
	} );

	it( 'removes a saved key after confirmation', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () =>
				settings( [ provider( 'openrouter', { key: savedKey } ) ] ),
			'DELETE /sortcapy/v1/settings/key?provider=openrouter': () =>
				settings(),
		} );
		render( <App screen="settings" /> );

		await user.click(
			await screen.findByRole( 'button', { name: 'Remove key' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		expect( dialog.closest( '[data-sortcapy-portal]' ) ).not.toBeNull();
		await user.click(
			within( dialog ).getByRole( 'button', { name: 'Remove key' } )
		);

		expect( await screen.findByText( 'Key removed.' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'API key' ) ).toBeInTheDocument();
	} );

	it( 'warns when the saved key cannot be decrypted', async () => {
		routeApi( {
			'GET /sortcapy/v1/settings': () =>
				settings( [
					provider( 'openrouter', {
						key: {
							...savedKey,
							has_key: false,
							status: 'undecryptable',
						},
					} ),
				] ),
		} );
		render( <App screen="settings" /> );

		expect(
			await screen.findByText( 'The saved key cannot be decrypted' )
		).toBeInTheDocument();
	} );

	it( 'shows the privacy options of the selected provider', async () => {
		const user = userEvent.setup();
		routeApi( { 'GET /sortcapy/v1/settings': () => settings() } );
		render( <App screen="settings" /> );

		expect(
			await screen.findByRole( 'switch', {
				name: 'Deny data collection',
			} )
		).toBeChecked();

		await user.click(
			screen.getByRole( 'radio', { name: /Vercel AI Gateway/ } )
		);
		expect(
			screen.getByRole( 'switch', { name: 'Disallow prompt training' } )
		).toBeChecked();
		expect(
			screen.getByRole( 'switch', { name: 'Zero data retention' } )
		).not.toBeChecked();

		await user.click( screen.getByRole( 'radio', { name: /TypeSafe/ } ) );
		expect(
			screen.queryByRole( 'switch', {
				name: /data collection|prompt training|Zero data retention/,
			} )
		).not.toBeInTheDocument();
		await waitFor( () =>
			expect(
				screen.getByText( /data processing agreement/ )
			).toBeInTheDocument()
		);
	} );

	it( 'shows the loading error', async () => {
		mockedApiFetch.mockRejectedValue( {
			code: 'rest_forbidden',
			message: 'Sorry, you are not allowed to manage SortCapy.',
		} );
		render( <App screen="settings" /> );

		expect(
			await screen.findByText(
				'Sorry, you are not allowed to manage SortCapy.'
			)
		).toBeInTheDocument();
	} );
} );

describe( 'Data settings', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
	} );

	it( 'saves the retention periods and the uninstall choice', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings(),
			'POST /sortcapy/v1/settings': ( call ) => ( {
				...settings(),
				retention: {
					raw_days: 15,
					decision_days: Number(
						( call.data?.retention as Record< string, unknown > )
							.decision_days
					),
					feedback_days: 0,
				},
				erase_on_uninstall: call.data?.erase_on_uninstall as boolean,
			} ),
		} );
		render( <App screen="settings" /> );

		const card = await screen.findByTestId( 'sortcapy-data-card' );
		const decisions = within( card ).getByLabelText( 'Decisions (days)' );
		await user.clear( decisions );
		await user.type( decisions, '0' );
		expect(
			within( card ).getByTestId( 'sortcapy-data-save' )
		).toBeDisabled();
		await user.clear( decisions );
		await user.type( decisions, '30' );
		await user.click(
			within( card ).getByRole( 'switch', {
				name: /Delete all SortCapy data/,
			} )
		);
		await user.click( within( card ).getByTestId( 'sortcapy-data-save' ) );

		await waitFor( () =>
			expect(
				calls( 'POST', '/sortcapy/v1/settings' )[ 0 ]?.data
			).toEqual( {
				retention: {
					raw_days: 15,
					decision_days: 30,
					feedback_days: 0,
				},
				erase_on_uninstall: false,
			} )
		);
		expect(
			await screen.findByTestId( 'sortcapy-data-notice' )
		).toHaveTextContent( 'Data settings saved.' );
	} );

	it( 'locks the demo switch while a key exists', async () => {
		routeApi( {
			'GET /sortcapy/v1/settings': () => ( {
				...settings( [ provider( 'openrouter', { key: savedKey } ) ] ),
				demo_available: false,
			} ),
		} );
		render( <App screen="settings" /> );

		const card = await screen.findByTestId( 'sortcapy-demo-card' );
		expect(
			within( card ).getByRole( 'switch', { name: 'Show sample data' } )
		).toBeDisabled();
		expect(
			within( card ).getByText( /an API key is set/ )
		).toBeInTheDocument();
	} );
} );
