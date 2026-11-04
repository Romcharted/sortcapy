/**
 * Settings screen: provider, key, model, privacy and connection test.
 *
 * Every provider response comes from the mu-plugin
 * tests/e2e/fixtures/sortcapy-e2e-jev-mock.php: no request leaves the test
 * site, and only fake keys are used. Set SORTCAPY_SCREENSHOTS_DIR to save the
 * screenshots of the lot report (docs/screenshots/lot-3).
 */
import type { Page } from '@playwright/test';

import { test, expect } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';
const WRONG_KEY = 'sk-e2e-wrong-key-for-playwright-0002';

interface SettingsResponse {
	key: { fingerprint: string | null };
}

/**
 * Saves a screenshot of the whole page when SORTCAPY_SCREENSHOTS_DIR is set.
 * The window is grown to the page height instead of using fullPage, which
 * draws wp-admin's fixed admin bar in the middle of long pages.
 *
 * @param page Page.
 * @param name File name, without extension.
 */
async function screenshot( page: Page, name: string ) {
	const dir = process.env.SORTCAPY_SCREENSHOTS_DIR;
	if ( ! dir ) {
		return;
	}
	const viewport = page.viewportSize() ?? { width: 1440, height: 900 };
	const height = await page.evaluate(
		() => document.documentElement.scrollHeight
	);
	await page.setViewportSize( { width: viewport.width, height } );
	await page.screenshot( { path: `${ dir }/${ name }.png` } );
	await page.setViewportSize( viewport );
}

if ( process.env.SORTCAPY_SCREENSHOTS_DIR ) {
	test.use( {
		viewport: { width: 1440, height: 900 },
		deviceScaleFactor: 2,
	} );
}

test.describe( 'SortCapy settings', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		for ( const provider of [ 'openrouter', 'typesafe', 'vercel' ] ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: '/sortcapy/v1/settings/key',
				params: { provider },
			} );
		}
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: {
				provider: 'openrouter',
				model: 'typesafe/jev-1.14',
				privacy: {
					openrouter_zdr: true,
					openrouter_deny_data_collection: true,
					vercel_disallow_prompt_training: true,
					vercel_zero_data_retention: false,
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
			submenu.getByRole( 'link', { name: 'Dashboard' } )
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
		await root.getByRole( 'button', { name: 'Save settings' } ).click();

		await expect( root.getByText( 'Settings saved.' ) ).toBeVisible();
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
			root.getByTestId( 'sortcapy-key-fingerprint' )
		).toBeVisible();
		await expect( root.getByLabel( 'Replace the API key' ) ).toHaveValue(
			''
		);

		await root.getByRole( 'button', { name: 'Test connection' } ).click();
		const result = root.getByTestId( 'sortcapy-test-result' );
		await expect( result ).toContainText( 'Connected to Jev' );
		await expect( result ).toContainText(
			'Answered by typesafe/jev-1.14-20261014'
		);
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
				url: 'http://localhost:8889',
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
		await expect(
			root.getByRole( 'switch', { name: 'Disallow prompt training' } )
		).toBeChecked();

		await root.getByRole( 'button', { name: 'Test connection' } ).click();
		await expect(
			root.getByTestId( 'sortcapy-test-result' )
		).toContainText( 'Answered by typesafe-ai/jev-1.14.0' );
		await screenshot( page, '04-key-in-wp-config' );
	} );

	test( 'the model select opens inside #sortcapy-root, above the admin bar', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );

		await root.getByTestId( 'sortcapy-model' ).click();
		const listbox = page.getByRole( 'listbox' );
		await expect( listbox ).toBeVisible();
		expect(
			await listbox.evaluate(
				( element ) => element.closest( '#sortcapy-root' ) !== null
			)
		).toBe( true );
		const zIndex = await listbox.evaluate( ( element ) => {
			let node: Element | null = element;
			let highest = 0;
			while ( node ) {
				const value = parseInt( getComputedStyle( node ).zIndex, 10 );
				if ( ! Number.isNaN( value ) ) {
					highest = Math.max( highest, value );
				}
				node = node.parentElement;
			}
			return highest;
		} );
		expect( zIndex ).toBeGreaterThanOrEqual( 100000 );
		await expect( listbox.getByRole( 'option' ) ).toHaveText( [
			'typesafe/jev-1.14 (recommended)',
			'typesafe/jev-1.13',
		] );

		await listbox
			.getByRole( 'option', { name: 'typesafe/jev-1.13' } )
			.click();
		await root.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( root.getByText( 'Settings saved.' ) ).toBeVisible();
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
		).toBeVisible();
	} );
} );
