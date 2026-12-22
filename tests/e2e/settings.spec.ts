/**
 * Settings screen: its sections and save bar, provider, key, model, privacy
 * and connection test.
 *
 * Every provider response comes from the mu-plugin
 * tests/e2e/fixtures/sortcapy-e2e-jev-mock.php: no request leaves the test
 * site, and only fake keys are used. Set SORTCAPY_SCREENSHOTS_DIR to save the
 * screenshots (for example artifacts/screenshots).
 */
import { test, expect, screenshot, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';
const WRONG_KEY = 'sk-e2e-wrong-key-for-playwright-0002';

interface SettingsResponse {
	key: { fingerprint: string | null };
}

test.use( screenshotOptions );

test.describe( 'SortCapy settings', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		for ( const provider of [
			'openrouter',
			'typesafe',
			'vercel',
			'cloudflare',
			'google',
		] ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: '/sortcapy/v1/settings/key',
				params: { provider },
			} );
		}
		// The default models, whatever this site stored before.
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'vercel', model: 'typesafe-ai/jev-1.16.0' },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: {
				provider: 'openrouter',
				model: 'typesafe/jev-1.16',
				privacy: {
					openrouter_zdr: true,
					openrouter_deny_data_collection: true,
					vercel_disallow_prompt_training: true,
					vercel_zero_data_retention: false,
					cloudflare_skip_payload_logs: true,
				},
			},
		} );
	} );

	test( 'is a sub-page of the SortCapy menu', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );

		await expect(
			page.locator( '#sortcapy-root' ).getByRole( 'heading', {
				level: 1,
				name: 'Settings',
			} )
		).toBeVisible();
		const submenu = page.locator( '#toplevel_page_sortcapy .wp-submenu' );
		await expect(
			submenu.getByRole( 'link', { name: 'Overview' } )
		).toBeVisible();
		await expect(
			submenu.locator( 'li.current' ).getByRole( 'link' )
		).toHaveText( 'Settings' );
	} );

	test( 'saves a key, shows only its fingerprint and tests it', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );
		await screenshot( page, '01-settings-empty' );

		const input = root.getByLabel( 'API key', { exact: true } );
		await expect( input ).toHaveAttribute( 'type', 'password' );
		await input.fill( VALID_KEY );
		await root.getByRole( 'button', { name: 'Save', exact: true } ).click();

		await expect( root.getByText( 'Settings saved.' ) ).toBeVisible();
		// The saved connection is one line; changing it opens the form again.
		await expect(
			root.getByTestId( 'sortcapy-connection-status' )
		).toContainText( 'Key saved' );
		await root.getByRole( 'button', { name: 'Change…' } ).click();
		const fingerprint = root.getByTestId( 'sortcapy-key-fingerprint' );
		await expect( fingerprint ).toHaveText( /fingerprint [0-9a-f]{8}$/ );
		await expect( root.getByLabel( 'Replace the API key' ) ).toHaveValue(
			''
		);
		expect( await page.content() ).not.toContain( VALID_KEY );

		// The REST response has the fingerprint, never the key.
		const settings = await requestUtils.rest< SettingsResponse >( {
			path: '/sortcapy/v1/settings',
		} );
		expect( JSON.stringify( settings ) ).not.toContain( VALID_KEY );
		await expect( fingerprint ).toContainText(
			settings.key.fingerprint ?? 'missing'
		);

		// A reload shows the saved state, still without the key.
		await page.reload();
		await expect(
			root.getByTestId( 'sortcapy-connection-status' )
		).toContainText( settings.key.fingerprint ?? 'missing' );
		await expect(
			root.getByRole( 'button', { name: 'Save', exact: true } )
		).toHaveCount( 0 );

		await root.getByRole( 'button', { name: 'Test connection' } ).click();
		const result = root.getByTestId( 'sortcapy-test-result' );
		await expect( result ).toContainText( 'Connected to the model' );
		await expect( result ).toContainText(
			'Answered by typesafe/jev-1.16-20261216'
		);
		await expect(
			root.getByTestId( 'sortcapy-connection-status' )
		).toContainText( 'Connected' );
		await screenshot( page, '02-key-saved-and-tested' );
	} );

	test( 'a wrong key gets a clear message and is not saved', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );

		await root.getByLabel( 'API key', { exact: true } ).fill( WRONG_KEY );
		await root.getByRole( 'button', { name: 'Test connection' } ).click();

		const result = root.getByTestId( 'sortcapy-test-result' );
		await expect( result ).toContainText( 'Connection failed' );
		await expect( result ).toContainText(
			'OpenRouter rejected this API key. Check that you copied the whole key'
		);
		await expect( result ).toContainText( 'HTTP 401' );
		await screenshot( page, '03-wrong-key' );

		const settings = await requestUtils.rest< SettingsResponse >( {
			path: '/sortcapy/v1/settings',
		} );
		expect( settings.key.fingerprint ).toBeNull();
	} );

	test( 'a key defined in wp-config.php makes the field read-only', async ( {
		admin,
		context,
		page,
	} ) => {
		await context.addCookies( [
			{
				name: 'sortcapy_e2e_constant',
				value: '1',
				url: process.env.WP_BASE_URL ?? 'http://localhost:8889',
			},
		] );
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );

		await root.getByRole( 'radio', { name: /Vercel AI Gateway/ } ).click();

		const field = root.getByTestId( 'sortcapy-key-readonly' );
		await expect( field ).toHaveValue( 'Defined in wp-config.php' );
		await expect( field ).toHaveAttribute( 'readonly', '' );
		await expect(
			root.getByText( /SORTCAPY_VERCEL_API_KEY constant/ )
		).toBeVisible();
		await expect(
			root.getByTestId( 'sortcapy-key-fingerprint' )
		).toBeVisible();
		await root
			.getByRole( 'button', { name: /^Privacy at the provider/ } )
			.click();
		await expect(
			root.getByRole( 'switch', { name: 'Disallow prompt training' } )
		).toBeChecked();

		await root.getByRole( 'button', { name: 'Test connection' } ).click();
		await expect(
			root.getByTestId( 'sortcapy-test-result' )
		).toContainText( 'Answered by typesafe-ai/jev-1.16.0' );
		await screenshot( page, '04-key-in-wp-config' );
	} );

	test( 'the models table selects a model with the keyboard and saves it', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );
		await root
			.getByRole( 'button', { name: 'Compare all models' } )
			.click();
		const models = root.getByRole( 'table', {
			name: 'Models available on OpenRouter',
		} );

		await expect( models.locator( 'tbody code' ) ).toHaveText( [
			'typesafe/jev-1.16',
			'typesafe/jev-1.14',
			'typesafe/jev-1.13',
			'google/gemini-decision-2',
			'google/gemini-decision-1',
		] );
		const current = models.getByRole( 'radio', { name: /^Jev 1\.16/ } );
		await expect( current ).toBeChecked();

		// A radio group: the arrow keys move the choice, as in any form. The
		// key is held as a person holds it: Radix checks the radio that gets
		// the focus while an arrow key is down, and press() releases it first.
		await current.click();
		await page.keyboard.down( 'ArrowDown' );
		await expect(
			models.getByRole( 'radio', { name: /^Jev 1\.14/ } )
		).toBeChecked();
		await page.keyboard.up( 'ArrowDown' );
		await root.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( root.getByText( 'Settings saved.' ) ).toBeVisible();

		const settings = await requestUtils.rest< { model: string } >( {
			path: '/sortcapy/v1/settings',
		} );
		expect( settings.model ).toBe( 'typesafe/jev-1.14' );
	} );

	test( 'removes a saved key after confirmation', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { api_key: VALID_KEY },
		} );
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );

		await root.getByRole( 'button', { name: 'Change…' } ).click();
		await root.getByRole( 'button', { name: 'Remove key' } ).click();
		const dialog = page.getByTestId( 'sortcapy-remove-key-dialog' );
		await expect( dialog ).toBeVisible();
		expect(
			await dialog.evaluate(
				( element ) => element.closest( '#sortcapy-root' ) !== null
			)
		).toBe( true );
		await dialog.getByRole( 'button', { name: 'Remove key' } ).click();

		await expect( root.getByText( 'Key removed.' ) ).toBeVisible();
		await expect(
			root.getByLabel( 'API key', { exact: true } )
		).toBeFocused();
	} );

	test( 'one section at a time, kept in the address', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );
		const nav = root.getByRole( 'navigation', {
			name: 'Settings sections',
		} );
		await expect(
			root.getByTestId( 'sortcapy-connection-status' )
		).toBeVisible();

		await nav.getByRole( 'link', { name: 'System' } ).click();
		await expect( page ).toHaveURL( /&section=system$/ );
		await expect( root.getByTestId( 'sortcapy-version' ) ).toHaveText(
			/^SortCapy \d+\.\d+/
		);
		await expect(
			root.getByRole( 'link', { name: 'Run the setup assistant again' } )
		).toHaveAttribute( 'href', 'admin.php?page=sortcapy&setup=1' );
		await expect(
			root.getByTestId( 'sortcapy-connection-status' )
		).toBeHidden();

		await page.reload();
		await expect(
			nav.getByRole( 'link', { name: 'System' } )
		).toHaveAttribute( 'aria-current', 'page' );

		// A link to a field of the page, from before it had sections.
		await page.goto( 'about:blank' );
		await page.goto(
			new URL(
				'/wp-admin/admin.php?page=sortcapy-settings#sortcapy-digest-enabled',
				process.env.WP_BASE_URL ?? 'http://localhost:8889'
			).toString()
		);
		await expect(
			root.getByRole( 'switch', { name: 'Send the weekly summary' } )
		).toBeInViewport();
	} );

	test( 'one bar saves the changes of every section', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { retention: { decision_days: 90 } },
		} );
		await admin.visitAdminPage(
			'admin.php',
			'page=sortcapy-settings&section=data'
		);
		const root = page.locator( '#sortcapy-root' );
		const nav = root.getByRole( 'navigation', {
			name: 'Settings sections',
		} );
		const bar = root.getByTestId( 'sortcapy-save-bar' );

		await root.getByRole( 'combobox', { name: 'History' } ).click();
		await root.getByRole( 'option', { name: '30 days' } ).click();
		await expect( bar ).toContainText( '1 unsaved change' );

		await nav.getByRole( 'link', { name: 'Connection' } ).click();
		await root
			.getByRole( 'button', { name: /^Privacy at the provider/ } )
			.click();
		await root
			.getByRole( 'switch', { name: 'Deny data collection' } )
			.click();
		await expect( bar ).toContainText( '2 unsaved changes' );
		await expect( bar ).toContainText( 'Connection, Data and privacy' );
		await screenshot( page, '05-save-bar' );

		await bar.getByRole( 'button', { name: 'Save' } ).click();
		await expect( root.getByText( 'Settings saved.' ) ).toBeVisible();
		await expect( bar ).toHaveCount( 0 );
		const saved = await requestUtils.rest< {
			retention: { decision_days: number };
			privacy: { openrouter_deny_data_collection: boolean };
		} >( { path: '/sortcapy/v1/settings' } );
		expect( saved.retention.decision_days ).toBe( 30 );
		expect( saved.privacy.openrouter_deny_data_collection ).toBe( false );

		// Discarding asks first, then goes back to what is saved.
		await nav.getByRole( 'link', { name: 'Data and privacy' } ).click();
		await root.getByRole( 'combobox', { name: 'History' } ).click();
		await root.getByRole( 'option', { name: '1 year' } ).click();
		await bar.getByRole( 'button', { name: 'Discard' } ).click();
		await page
			.getByTestId( 'sortcapy-discard' )
			.getByRole( 'button', { name: 'Discard changes' } )
			.click();
		await expect( bar ).toHaveCount( 0 );
		await expect(
			root.getByRole( 'combobox', { name: 'History' } )
		).toHaveText( '30 days' );

		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { retention: { decision_days: 90 } },
		} );
	} );
} );
