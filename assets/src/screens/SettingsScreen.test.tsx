import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent, { type UserEvent } from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type { KeyTestResult } from '@/api/settings';
import { periodChoices, periodName } from '@/screens/settings/DataSection';
import { calls, routeApi } from '@/test/api';
import { jev, key, provider, savedKey, settings } from '@/test/settings';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

const FAKE_KEY = 'sk-or-v1-vitest-fake-key-0000';

/**
 * The row of a model in the comparison table, found by its identifier.
 *
 * @param table Models table.
 * @param id    Model identifier.
 */
function modelRow( table: HTMLElement, id: string ): HTMLElement {
	const row = within( table ).getByText( id ).closest( 'tr' );
	if ( ! row ) {
		throw new Error( `No row for ${ id }` );
	}
	return row;
}

/**
 * Sets the address of the page.
 *
 * @param end What follows the page: a section, a hash.
 */
function openAddress( end = '' ) {
	window.history.replaceState(
		null,
		'',
		`/wp-admin/admin.php?page=sortcapy-settings${ end }`
	);
}

/**
 * Opens options that are closed at first.
 *
 * @param user User.
 * @param name Name of the button.
 */
async function openOptions( user: UserEvent, name: RegExp ) {
	await user.click( await screen.findByRole( 'button', { name } ) );
}

describe( 'SettingsScreen', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
		openAddress();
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
		await user.click( screen.getByRole( 'button', { name: 'Save' } ) );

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
		// The form closes: the saved connection is one line.
		expect(
			screen.getByTestId( 'sortcapy-connection-status' )
		).toHaveTextContent(
			'Key savedOpenRouterYour key, fingerprint 5c195f96'
		);
		expect( screen.queryByLabelText( /API key/ ) ).not.toBeInTheDocument();
		await user.click( screen.getByRole( 'button', { name: 'Change…' } ) );
		expect( screen.getByLabelText( 'Replace the API key' ) ).toHaveValue(
			''
		);
		expect( document.body.innerHTML ).not.toContain( FAKE_KEY );
	} );

	it( 'does not send an empty key when only an option changes', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () =>
				settings( [ provider( 'openrouter', { key: savedKey } ) ] ),
			'POST /sortcapy/v1/settings': () =>
				settings( [ provider( 'openrouter', { key: savedKey } ) ] ),
		} );
		render( <App screen="settings" /> );

		await openOptions( user, /Privacy at the provider/ );
		expect(
			screen.queryByRole( 'button', { name: 'Save' } )
		).not.toBeInTheDocument();
		await user.click(
			screen.getByRole( 'switch', { name: 'Zero data retention only' } )
		);
		await user.click( screen.getByRole( 'button', { name: 'Save' } ) );

		await screen.findByText( 'Settings saved.' );
		const data = calls( 'POST', '/sortcapy/v1/settings' )[ 0 ]?.data;
		expect( data ).not.toHaveProperty( 'api_key' );
		expect( data?.privacy ).toMatchObject( { openrouter_zdr: false } );
	} );

	it( 'offers a short list of models, and compares them all on demand', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings(),
		} );
		render( <App screen="settings" /> );

		const list = await screen.findByTestId( 'sortcapy-model-choice' );
		expect( within( list ).queryByRole( 'table' ) ).toBeNull();
		expect( within( list ).getAllByRole( 'radio' ) ).toHaveLength( 1 );
		await user.click(
			screen.getByRole( 'button', { name: 'Compare all models' } )
		);

		const table = await screen.findByRole( 'table', {
			name: 'Models available on OpenRouter',
		} );
		expect( within( table ).getAllByRole( 'radio' ) ).toHaveLength( 3 );
		expect(
			within( table ).getByRole( 'radio', { name: /Jev 1\.14/ } )
		).toBeChecked();

		const row = modelRow( table, 'google/gemini-decision-1' );
		expect( within( row ).getByText( '$0.10' ) ).toBeInTheDocument();
		expect( within( row ).getByText( 'Output: Free' ) ).toBeInTheDocument();
		expect(
			within( row ).getByText( '262,144 tokens' )
		).toBeInTheDocument();
		for ( const input of [ 'Text', 'Images', 'Audio', 'Video', 'PDF' ] ) {
			expect( within( row ).getByText( input ) ).toBeInTheDocument();
		}
		expect(
			within( row ).getByText( 'Not served with zero data retention.' )
		).toBeInTheDocument();

		const jevRow = modelRow( table, 'typesafe/jev-1.14' );
		expect(
			within( jevRow ).getByText( 'Recommended' )
		).toBeInTheDocument();
		expect( within( jevRow ).getByText( '$0.042' ) ).toBeInTheDocument();
		expect( within( jevRow ).queryByText( 'Audio' ) ).toBeNull();
	} );

	it( 'turns zero data retention off for Gemini Decision and says why before saving', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () =>
				settings( [ provider( 'openrouter', { key: savedKey } ) ] ),
			'POST /sortcapy/v1/settings': () =>
				settings( [ provider( 'openrouter', { key: savedKey } ) ] ),
		} );
		render( <App screen="settings" /> );

		await openOptions( user, /Privacy at the provider/ );
		const zdr = screen.getByRole( 'switch', {
			name: 'Zero data retention only',
		} );
		expect( zdr ).toBeChecked();
		await user.click(
			screen.getByRole( 'button', { name: 'Compare all models' } )
		);

		await user.click(
			within(
				screen.getByRole( 'table', {
					name: 'Models available on OpenRouter',
				} )
			).getByRole( 'radio', { name: /Gemini Decision 1/ } )
		);

		expect( zdr ).not.toBeChecked();
		expect( zdr ).toBeDisabled();
		expect(
			screen.getByTestId( 'sortcapy-zdr-turned-off' )
		).toHaveTextContent( 'that option is now off under Privacy' );
		expect(
			screen.getByTestId( 'sortcapy-privacy-openrouter_zdr-locked' )
		).toHaveTextContent( 'Off for Gemini Decision 1' );
		expect(
			screen.getByText( /Google calibrated Gemini Decision 1/ )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'switch', { name: 'Deny data collection' } )
		).toBeChecked();

		await user.click( screen.getByRole( 'button', { name: 'Save' } ) );
		await screen.findByText( 'Settings saved.' );
		expect(
			calls( 'POST', '/sortcapy/v1/settings' )[ 0 ]?.data
		).toMatchObject( {
			model: 'google/gemini-decision-1',
			privacy: {
				openrouter_zdr: false,
				openrouter_deny_data_collection: true,
			},
		} );
	} );

	it( 'warns about Google’s free tier', async () => {
		routeApi( {
			'GET /sortcapy/v1/settings': () => ( {
				...settings(),
				provider: 'google',
				model: 'gemini-decision-1',
			} ),
		} );
		render( <App screen="settings" /> );

		expect(
			await screen.findByTestId( 'sortcapy-google-data-use' )
		).toHaveTextContent(
			'never for a site used in the EEA, Switzerland or the United Kingdom'
		);
		expect(
			screen.getByRole( 'link', { name: 'Gemini API terms' } )
		).toHaveAttribute( 'href', 'https://aistudio.google.com/docs/terms' );
	} );

	it( 'says when the provider refused the key and calls are paused', async () => {
		routeApi( {
			'GET /sortcapy/v1/settings': () => ( {
				...settings(),
				breaker: {
					open: true,
					until: 1_800_000_300,
					reason: 'authentication',
					provider: 'OpenRouter',
					key_refused: true,
				},
			} ),
		} );
		render( <App screen="settings" /> );

		const alert = await screen.findByTestId( 'sortcapy-breaker-alert' );
		expect( alert ).toHaveTextContent(
			'OpenRouter refused the API key or the account'
		);
		expect( alert ).toHaveTextContent( 'saving resumes the requests' );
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

		await openOptions( user, /Price used for estimates/ );
		const field = screen.getByLabelText(
			'Price of Jev 1.14 per million input tokens (USD)'
		);
		expect( field ).toHaveValue( 0.042 );

		await user.clear( field );
		await user.type( field, '500' );
		expect(
			screen.getByText( 'Enter a number between 0 and 100.' )
		).toBeVisible();
		expect( screen.getByRole( 'button', { name: 'Save' } ) ).toBeDisabled();
		await user.clear( field );
		await user.type( field, '0.05' );
		await user.click( screen.getByRole( 'button', { name: 'Save' } ) );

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
		await user.click(
			screen.getByRole( 'button', { name: 'Compare all models' } )
		);
		expect(
			screen.getByTestId( 'sortcapy-model-facts' )
		).toHaveTextContent( 'SortCapy sends Clef at most 58,000 characters' );
		expect(
			within(
				modelRow(
					screen.getByRole( 'table', {
						name: 'Models available on Cloudflare',
					} ),
					'@cf/cloudflare/clef'
				)
			).getByText( '65,536 tokens' )
		).toBeInTheDocument();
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
		expect( screen.getByRole( 'button', { name: 'Save' } ) ).toBeDisabled();

		await user.clear( account );
		await user.type( account, '0123456789ABCDEF0123456789ABCDEF' );
		expect(
			screen.getByRole( 'button', { name: 'Test connection' } )
		).toBeEnabled();
		await user.click( screen.getByRole( 'button', { name: 'Save' } ) );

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
		const user = userEvent.setup();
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

		await user.click(
			await screen.findByRole( 'button', { name: 'Change…' } )
		);
		const field = screen.getByTestId( 'sortcapy-key-readonly' );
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

		const status = await screen.findByTestId(
			'sortcapy-connection-status'
		);
		expect( within( status ).getByText( 'Key saved' ) ).toBeVisible();
		await user.click(
			screen.getByRole( 'button', { name: 'Test connection' } )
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
		// "Connected" is only said of a connection that just answered.
		expect( within( status ).getByText( 'Connected' ) ).toBeVisible();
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
			await screen.findByRole( 'button', { name: 'Change…' } )
		);
		await user.click(
			screen.getByRole( 'button', { name: 'Remove key' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		expect( dialog.closest( '[data-sortcapy-portal]' ) ).not.toBeNull();
		await user.click(
			within( dialog ).getByRole( 'button', { name: 'Remove key' } )
		);

		expect( await screen.findByText( 'Key removed.' ) ).toBeInTheDocument();
		// The button is gone with the key: the focus goes to the field.
		await waitFor( () =>
			expect( screen.getByLabelText( 'API key' ) ).toHaveFocus()
		);
		expect( calls( 'POST', '/sortcapy/v1/settings' ) ).toHaveLength( 0 );
	} );

	it( 'says when the site uses the network key, which it can replace but not remove', async () => {
		const user = userEvent.setup();
		const networkKey = key( {
			has_key: true,
			source: 'network',
			fingerprint: 'ab12cd34',
			status: 'ok',
		} );
		routeApi( {
			'GET /sortcapy/v1/settings': () => ( {
				...settings( [
					provider( 'openrouter', { key: networkKey } ),
				] ),
				key: networkKey,
				follows_network: true,
			} ),
		} );
		render( <App screen="settings" /> );

		expect(
			await screen.findByText( 'This site uses the network key' )
		).toBeInTheDocument();
		expect(
			screen.getByText(
				/Your network administrator provides the API key: OpenRouter, with Jev 1\.14\./
			)
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Key of the network, fingerprint ab12cd34' )
		).toBeInTheDocument();
		await user.click( screen.getByRole( 'button', { name: 'Change…' } ) );
		expect(
			screen.getByText( 'Network key · fingerprint ab12cd34' )
		).toBeInTheDocument();
		expect(
			screen.getByText(
				'Model chosen by your network administrator: Jev 1.14.'
			)
		).toBeInTheDocument();
		expect( screen.getByLabelText( 'API key of this site' ) ).toHaveValue(
			''
		);
		expect(
			screen.queryByRole( 'button', { name: 'Remove key' } )
		).not.toBeInTheDocument();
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

		await openOptions( user, /Privacy at the provider/ );
		expect(
			screen.getByRole( 'switch', { name: 'Deny data collection' } )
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
		// The title and the sections stay, and a retry is offered.
		expect(
			screen.getByRole( 'heading', { level: 1, name: 'Settings' } )
		).toBeVisible();
		expect(
			screen.getByRole( 'navigation', { name: 'Settings sections' } )
		).toBeVisible();
		routeApi( { 'GET /sortcapy/v1/settings': () => settings() } );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Try again' } )
		);
		expect( await screen.findByLabelText( 'API key' ) ).toBeVisible();
	} );

	it( 'offers the WordPress AI connector as a provider without a key', async () => {
		const user = userEvent.setup();
		const connector = {
			...settings().connector,
			supported: true,
			available: true,
			providers: [ 'OpenAI' ],
		};
		routeApi( {
			'GET /sortcapy/v1/settings': () => ( { ...settings(), connector } ),
			'POST /sortcapy/v1/settings': () => ( {
				...settings(),
				provider: 'wp_ai_client',
				connector: { ...connector, in_use: true, acts_alone: true },
			} ),
		} );
		render( <App screen="settings" /> );

		await user.click(
			await screen.findByRole( 'radio', {
				name: /WordPress AI connector/,
			} )
		);
		// No key, model, price or gateway option applies to it.
		expect( screen.queryByLabelText( 'API key' ) ).not.toBeInTheDocument();
		expect(
			screen.queryByTestId( 'sortcapy-model-choice' )
		).not.toBeInTheDocument();
		await user.click(
			screen.getByRole( 'checkbox', {
				name: 'Let the connector act on its own',
			} )
		);
		await user.click( screen.getByRole( 'button', { name: 'Save' } ) );

		await screen.findByText( 'Settings saved.' );
		expect( calls( 'POST', '/sortcapy/v1/settings' )[ 0 ]?.data ).toEqual( {
			provider: 'wp_ai_client',
			connector_acts_alone: true,
		} );
		expect(
			screen.getByTestId( 'sortcapy-connection-status' )
		).toHaveTextContent( 'In useWordPress AI connectorOpenAI' );
	} );
} );

describe( 'Data settings', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
		openAddress( '&section=data' );
	} );

	it( 'saves the retention periods and the uninstall choice', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings(),
			'POST /sortcapy/v1/settings': ( call ) => ( {
				...settings(),
				...call.data,
			} ),
		} );
		render( <App screen="settings" /> );

		const card = await screen.findByTestId( 'sortcapy-data-card' );
		expect(
			within( card ).getByLabelText( 'Your reviews' )
		).toHaveTextContent( 'No limit' );
		await user.click( within( card ).getByLabelText( 'History' ) );
		// Only the reviews can be kept without limit.
		expect(
			screen.getAllByRole( 'option' ).map( ( item ) => item.textContent )
		).toEqual( [ '15 days', '30 days', '90 days', '1 year' ] );
		await user.click( screen.getByRole( 'option', { name: '30 days' } ) );
		await user.click(
			within( card ).getByRole( 'switch', {
				name: /Delete all SortCapy data/,
			} )
		);
		expect( screen.getByTestId( 'sortcapy-save-bar' ) ).toHaveTextContent(
			'2 unsaved changes'
		);
		await user.click( screen.getByRole( 'button', { name: 'Save' } ) );

		await screen.findByText( 'Settings saved.' );
		expect( calls( 'POST', '/sortcapy/v1/settings' )[ 0 ]?.data ).toEqual( {
			retention: { raw_days: 15, decision_days: 30, feedback_days: 0 },
			erase_on_uninstall: false,
		} );
	} );

	it( 'keeps a saved period that is not in the list', () => {
		expect( periodChoices( 45, false ) ).toEqual( [ 15, 30, 45, 90, 365 ] );
		expect( periodChoices( 0, true ) ).toEqual( [ 15, 30, 90, 365, 0 ] );
		expect( periodName( 45 ) ).toBe( '45 days' );
	} );
} );
