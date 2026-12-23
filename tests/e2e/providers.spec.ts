/**
 * Cloudflare as a provider (Jev wrapped in `input`, Clef natively),
 * account ID, price and text limit per model.
 *
 * Every Cloudflare response comes from the mu-plugin
 * tests/e2e/fixtures/sortcapy-e2e-jev-mock.php (tokens starting with
 * "cf-e2e-valid" succeed): no request leaves the test site. Set
 * SORTCAPY_SCREENSHOTS_DIR to save the screenshots
 * (for example artifacts/screenshots).
 */
import type { Locator } from '@playwright/test';

import { execFileSync } from 'node:child_process';

import {
	test,
	expect,
	screenshot,
	screenshotOptions,
	openIntegration,
} from './fixtures';

const TOKEN = 'cf-e2e-valid-token-for-playwright-0001';
const WRONG_TOKEN = 'cf-e2e-wrong-token-for-playwright-0002';
const ACCOUNT = '0123456789abcdef0123456789abcdef';

type Model = { id: string; price: number; text_limit: number };
type Provider = {
	id: string;
	models: Model[];
	account: { account_id: string | null };
	key: { has_key: boolean };
};
type SettingsResponse = {
	provider: string;
	model: string;
	price: number;
	text_limit: number;
	providers: Provider[];
};

/**
 * Runs a WP-CLI command on the test site and returns its output.
 * @param args Command and arguments after `wp`.
 */
function wp( ...args: string[] ): string {
	return execFileSync(
		'npx',
		[ 'wp-env', '--config=.wp-env.test.json', 'run', 'cli', 'wp', ...args ],
		{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] }
	);
}

/**
 * Chooses Cloudflare. The providers are one click away when the site already
 * has a key, left by another spec.
 *
 * @param root The admin app.
 */
async function chooseCloudflare( root: Locator ) {
	await expect(
		root.getByTestId( 'sortcapy-connection-status' )
	).toBeVisible();
	const change = root.getByRole( 'button', { name: 'Change…' } );
	if ( await change.isVisible() ) {
		await change.click();
	}
	await root.getByRole( 'radio', { name: /Cloudflare/ } ).click();
}

test.use( screenshotOptions );

test.describe( 'Cloudflare and model limits', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'DELETE',
			path: '/sortcapy/v1/settings/key',
			params: { provider: 'cloudflare' },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: {
				provider: 'cloudflare',
				model: 'typesafe/jev-1.14.0',
				account_id: '',
			},
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', model: 'typesafe/jev-1.16' },
		} );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'DELETE',
			path: '/sortcapy/v1/settings/key',
			params: { provider: 'cloudflare' },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', model: 'typesafe/jev-1.16' },
		} );
	} );

	test( 'connects Cloudflare with an account ID and a Clef model', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );

		await chooseCloudflare( root );
		const account = root.getByLabel( 'Account ID', { exact: true } );
		await expect( account ).toBeVisible();
		await expect(
			root.getByTestId( 'sortcapy-key-cloudflare-hint' )
		).toContainText( 'Account › Workers AI › Read' );
		await root
			.getByRole( 'button', { name: /^Privacy at the provider/ } )
			.click();
		await expect(
			root.getByRole( 'switch', {
				name: 'Keep content out of gateway logs',
			} )
		).toBeChecked();

		// A malformed account ID is refused before anything is sent.
		await account.fill( 'not-my-account' );
		await expect(
			root.getByText(
				'An account ID has 32 characters, digits and letters a to f.'
			)
		).toBeVisible();
		await expect(
			root.getByRole( 'button', { name: 'Save', exact: true } )
		).toBeDisabled();

		await account.fill( ACCOUNT );
		await root.getByLabel( 'API key', { exact: true } ).fill( TOKEN );

		// The models side by side, with their prices.
		await root
			.getByRole( 'button', { name: 'Compare all models' } )
			.click();
		const models = root.getByRole( 'table', {
			name: 'Models available on Cloudflare',
		} );
		await expect( models.getByRole( 'radio' ) ).toHaveCount( 4 );
		await expect( models.locator( 'tbody code' ) ).toHaveText( [
			'typesafe/jev-1.14.0',
			'@cf/cloudflare/clef-flash',
			'@cf/cloudflare/clef',
			'@cf/cloudflare/clef-omni',
		] );
		await models.getByRole( 'radio', { name: /^Clef Flash/ } ).click();
		const flash = models.locator( 'tr', {
			has: page.getByText( '@cf/cloudflare/clef-flash' ),
		} );
		await expect( flash ).toContainText( '$0.038' );
		await expect( flash ).toContainText( '24,576 tokens' );
		await expect(
			root.getByTestId( 'sortcapy-model-facts' )
		).toContainText(
			'SortCapy sends Clef Flash at most 22,000 characters of text per object'
		);
		await expect(
			root.getByText( /Cloudflare publishes Clef without a version/ )
		).toBeVisible();
		await root
			.getByRole( 'button', { name: /^Price used for estimates/ } )
			.click();
		await expect(
			root.getByLabel(
				'Price of Clef Flash per million input tokens (USD)'
			)
		).toHaveValue( '0.038' );
		await screenshot( page, '01-cloudflare-settings' );

		await root.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( root.getByText( 'Settings saved.' ) ).toBeVisible();
		expect( await page.content() ).not.toContain( TOKEN );

		const settings = await requestUtils.rest< SettingsResponse >( {
			path: '/sortcapy/v1/settings',
		} );
		expect( JSON.stringify( settings ) ).not.toContain( TOKEN );
		expect( settings ).toMatchObject( {
			provider: 'cloudflare',
			model: '@cf/cloudflare/clef-flash',
			price: 0.038,
			text_limit: 22000,
		} );
		const cloudflare = settings.providers.find(
			( provider ) => provider.id === 'cloudflare'
		);
		expect( cloudflare?.account.account_id ).toBe( ACCOUNT );
		expect( cloudflare?.key.has_key ).toBe( true );

		await root.getByRole( 'button', { name: 'Test connection' } ).click();
		const result = root.getByTestId( 'sortcapy-test-result' );
		await expect( result ).toContainText( 'Connected to the model' );
		await expect( result ).toContainText( 'Answered by clef-flash' );
		await screenshot( page, '02-clef-tested' );

		// Jev through Cloudflare: the body is wrapped in `input`.
		await root
			.getByRole( 'table', { name: 'Models available on Cloudflare' } )
			.getByRole( 'radio', { name: /^Jev 1\.14/ } )
			.click();
		await root.getByRole( 'button', { name: 'Test connection' } ).click();
		await expect(
			root.getByTestId( 'sortcapy-test-result' )
		).toContainText( 'Answered by jev-1.14.0' );
	} );

	test( 'a wrong Cloudflare token gets a clear message', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );

		await chooseCloudflare( root );
		await root.getByLabel( 'Account ID', { exact: true } ).fill( ACCOUNT );
		await root.getByLabel( 'API key', { exact: true } ).fill( WRONG_TOKEN );
		await root.getByRole( 'button', { name: 'Test connection' } ).click();

		const result = root.getByTestId( 'sortcapy-test-result' );
		await expect( result ).toContainText( 'Connection failed' );
		await expect( result ).toContainText(
			'Cloudflare rejected this API key'
		);
		await expect( result ).toContainText( 'HTTP 401' );
		await screenshot( page, '03-wrong-token' );
	} );

	test( 'the selected model caps the text length of every source', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: {
				provider: 'cloudflare',
				model: '@cf/cloudflare/clef-flash',
				account_id: ACCOUNT,
				api_key: TOKEN,
			},
		} );
		const root = await openIntegration(
			admin,
			page,
			'comments',
			'advanced'
		);
		await expect(
			root.getByRole( 'spinbutton', { name: 'Maximum text length' } )
		).toHaveAttribute( 'max', '58000' );
		await expect(
			root.getByText( /the selected model reads at most 22,000/ )
		).toBeVisible();
		await screenshot( page, '04-text-limit-per-model' );
	} );

	test( 'WP-CLI lists the models and tests the Cloudflare token', async ( {
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: {
				provider: 'cloudflare',
				model: '@cf/cloudflare/clef',
				account_id: ACCOUNT,
				api_key: TOKEN,
			},
		} );

		const list = JSON.parse(
			wp( 'sortcapy', 'provider', 'list', '--format=json' )
		) as Array< Record< string, string | number > >;
		expect(
			list.filter( ( row ) => row.provider === 'cloudflare' )
		).toHaveLength( 4 );
		expect( list.find( ( row ) => row.selected === 'yes' ) ).toMatchObject(
			{
				provider: 'cloudflare',
				model: '@cf/cloudflare/clef',
				context: 65536,
				text_limit: 58000,
				price: 0.24,
			}
		);

		const output = wp( 'sortcapy', 'key', 'test', '--provider=cloudflare' );
		expect( output ).toContain( 'Served by:   clef' );
		expect( output ).not.toContain( TOKEN );

		expect( wp( 'sortcapy', 'provider', 'use', 'openrouter' ) ).toContain(
			'SortCapy now uses OpenRouter with typesafe/jev-1.16.'
		);
	} );
} );
