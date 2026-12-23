/**
 * SortCapy > Integrations > Add > Plugin by another developer. The shipped
 * catalog is empty; the
 * sortcapy_e2e_catalog cookie of tests/e2e/fixtures/sortcapy-e2e-catalog.php
 * adds entries through the public filter. Installing is intercepted (no
 * download from WordPress.org during the tests); activating the example
 * Source plugin goes through WordPress' real route. Set
 * SORTCAPY_SCREENSHOTS_DIR to save the screenshots
 * (for example artifacts/screenshots), in English then in French.
 */
import type { Locator, Page } from '@playwright/test';

import { test, expect, screenshotOptions } from './fixtures';

const BASE_URL = process.env.WP_BASE_URL ?? 'http://localhost:8889';
const SOURCES = '/wp-admin/admin.php?page=sortcapy-sources';
const CATALOG = `${ SOURCES }&add=plugin`;
const FORMER = '/wp-admin/admin.php?page=sortcapy-catalog';
const EXAMPLE = 'example-source-for-sortcapy';

/**
 * Sets the cookies of the test mu-plugins.
 *
 * @param page    Page.
 * @param catalog Value of sortcapy_e2e_catalog ('' to remove it).
 * @param locale  en_US or fr_FR.
 */
async function cookies( page: Page, catalog: string, locale = 'en_US' ) {
	await page.context().clearCookies( { name: 'sortcapy_e2e_catalog' } );
	const list = [
		{ name: 'sortcapy_e2e_locale', value: locale, url: BASE_URL },
	];
	if ( catalog !== '' ) {
		list.push( {
			name: 'sortcapy_e2e_catalog',
			value: catalog,
			url: BASE_URL,
		} );
	}
	await page.context().addCookies( list );
}

/**
 * Screenshots in English then in French, for the documentation. `open` brings
 * the page back to the state to capture after each reload.
 *
 * @param page    Page.
 * @param name    File name without the language prefix.
 * @param catalog Value of the catalog cookie.
 * @param open    Reaches the state and returns the element to capture.
 */
async function shots(
	page: Page,
	name: string,
	catalog: string,
	open: () => Promise< Locator >
) {
	const dir = process.env.SORTCAPY_SCREENSHOTS_DIR;
	if ( ! dir ) {
		return;
	}
	for ( const locale of [ 'en_US', 'fr_FR' ] ) {
		await cookies( page, catalog, locale );
		const target = await open();
		await target.waitFor();
		await page.waitForTimeout( 300 );
		await target.screenshot( {
			path: `${ dir }/${ locale.slice( 0, 2 ) }-${ name }.png`,
		} );
	}
	// Back to English, in the state `open` left.
	await cookies( page, catalog );
	await open();
}

test.use( screenshotOptions );

test.describe( 'Plugins by other developers', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.deactivatePlugin( EXAMPLE );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.deactivatePlugin( EXAMPLE );
	} );

	test( 'the empty catalog says so and points to what already works', async ( {
		page,
	} ) => {
		await cookies( page, '' );
		await page.goto( SOURCES );
		await page.getByTestId( 'sortcapy-add' ).click();
		await page
			.getByRole( 'menuitem', { name: /^Plugin by another developer/ } )
			.click();
		const empty = page.getByTestId( 'sortcapy-catalog-empty' );
		await expect( empty ).toContainText( 'No plugin is listed yet' );
		await expect(
			page.getByTestId( 'sortcapy-catalog-search' )
		).toHaveCount( 0 );
		await empty
			.getByRole( 'button', { name: 'Create a custom integration' } )
			.click();
		await expect(
			page.getByTestId( 'sortcapy-custom-source-dialog' )
		).toBeVisible();

		// The page the catalog had leads here, without a menu item.
		await page.goto( FORMER );
		await expect( page ).toHaveURL( /page=sortcapy-sources&add=plugin/ );
		await expect( empty ).toBeVisible();
		const menu = page.locator( '#toplevel_page_sortcapy .wp-submenu a' );
		expect( await menu.allTextContents() ).not.toContain( 'Catalog' );
		await expect(
			page.locator( '#toplevel_page_sortcapy .wp-submenu li.current' )
		).toHaveText( 'Integrations' );

		await shots( page, '02-catalog-empty', '', async () => {
			await page.goto( CATALOG );
			return page.getByTestId( 'sortcapy-catalog' );
		} );
	} );

	test( 'search, install through WordPress, then activate', async ( {
		page,
	} ) => {
		await cookies( page, 'entries' );
		await page.goto( CATALOG );

		const search = page.getByTestId( 'sortcapy-catalog-search' );
		await expect( page.getByText( '3 plugins' ) ).toBeVisible();
		await search.fill( 'acme forms' );
		await expect(
			page.getByText( '1 plugin', { exact: true } )
		).toBeVisible();
		await expect(
			page.getByTestId( 'sortcapy-catalog-entry-acme-forms-for-sortcapy' )
		).toBeVisible();
		await shots( page, '03-catalog-search', 'entries', async () => {
			await page.goto( CATALOG );
			await page.getByTestId( 'sortcapy-catalog-search' ).fill( 'forms' );
			return page.getByTestId( 'sortcapy-catalog' );
		} );
		await search.fill( '' );

		// An entry that needs a newer Source API cannot be installed.
		const future = page.getByTestId(
			'sortcapy-catalog-entry-future-reviews-for-sortcapy'
		);
		await expect(
			future.getByTestId( 'sortcapy-catalog-api' )
		).toBeVisible();
		await expect(
			future.getByTestId( 'sortcapy-catalog-install' )
		).toBeDisabled();

		// Install: WordPress' route, with the slug only, and never activated.
		const acme = page.getByTestId(
			'sortcapy-catalog-entry-acme-forms-for-sortcapy'
		);
		await expect( acme ).toHaveAttribute( 'data-state', 'not_installed' );
		await expect(
			acme.getByRole( 'link', { name: /View on WordPress.org/ } )
		).toHaveAttribute(
			'href',
			'https://wordpress.org/plugins/acme-forms-for-sortcapy/'
		);
		const bodies: unknown[] = [];
		await page.route( /\/wp\/v2\/plugins(\?|$)/, async ( route ) => {
			bodies.push( route.request().postDataJSON() );
			await route.fulfill( {
				status: 201,
				contentType: 'application/json',
				body: JSON.stringify( {
					plugin: 'acme-forms-for-sortcapy/acme-forms-for-sortcapy',
					status: 'inactive',
					name: 'Acme Forms for SortCapy',
				} ),
			} );
		} );
		await acme.getByTestId( 'sortcapy-catalog-install' ).click();
		await expect.poll( () => bodies.length ).toBe( 1 );
		expect( bodies[ 0 ] ).toEqual( {
			slug: 'acme-forms-for-sortcapy',
			status: 'inactive',
		} );
		await page.unroute( /\/wp\/v2\/plugins(\?|$)/ );

		await shots( page, '04-catalog-entries', 'entries', async () => {
			await page.goto( CATALOG );
			return page.getByTestId( 'sortcapy-catalog' );
		} );

		// Activate: the example Source plugin is installed and inactive.
		const example = page.getByTestId(
			'sortcapy-catalog-entry-example-source-for-sortcapy'
		);
		await expect( example ).toHaveAttribute( 'data-state', 'inactive' );
		await expect(
			page.getByTestId( 'sortcapy-installed-example-source-for-sortcapy' )
		).toContainText( 'Its integrations appear once the plugin is active.' );
		await example.getByTestId( 'sortcapy-catalog-activate' ).click();
		await expect( example ).toHaveAttribute( 'data-state', 'active' );

		const installed = page.getByTestId(
			'sortcapy-installed-example-source-for-sortcapy'
		);
		await expect(
			installed.getByTestId(
				'sortcapy-installed-source-example_guestbook'
			)
		).toContainText( 'Guestbook (example)' );
		await shots( page, '05-catalog-installed', 'entries', async () => {
			await page.goto( CATALOG );
			return page.getByTestId( 'sortcapy-catalog-installed' );
		} );

		// Its Source now appears on SortCapy > Integrations.
		await page.goto( SOURCES );
		await expect(
			page.getByTestId( 'sortcapy-source-example_guestbook' )
		).toBeVisible();
	} );

	test( 'without the right to install, the reason is given', async ( {
		page,
	} ) => {
		await cookies( page, 'readonly' );
		await page.goto( CATALOG );

		await expect(
			page.getByTestId( 'sortcapy-catalog-permission' )
		).toContainText( 'DISALLOW_FILE_MODS' );
		await expect(
			page.getByTestId( 'sortcapy-catalog-install' )
		).toHaveCount( 0 );
		await shots( page, '06-catalog-no-install', 'readonly', async () => {
			await page.goto( CATALOG );
			return page.getByTestId( 'sortcapy-catalog-available' );
		} );
		await cookies( page, '' );
	} );
} );
