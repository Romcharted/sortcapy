/**
 * A custom Source created in the admin, then fed through REST
 * and the sortcapy/submit ability; its doubts reach SortCapy > To review. The
 * provider answers come from the E2E Jev mock. Set SORTCAPY_SCREENSHOTS_DIR
 * to save the screenshots (for example artifacts/screenshots).
 */
import type { Locator, Page } from '@playwright/test';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';
const BASE_URL = process.env.WP_BASE_URL ?? 'http://localhost:8889';
const ID = 'custom_support_tickets';
const SOURCES = '/wp-admin/admin.php?page=sortcapy-sources';

/**
 * A REST nonce of the logged-in administrator.
 *
 * @param page Page.
 */
async function restNonce( page: Page ): Promise< string > {
	const nonce = await (
		await page.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' )
	).text();
	expect( nonce ).toMatch( /^[0-9a-f]{10}$/ );
	return nonce;
}

/**
 * Deletes every custom Source of the test site.
 *
 * @param requestUtils Request utilities.
 */
async function deleteCustomSources( requestUtils: RequestUtils ) {
	const data = ( await requestUtils.rest( {
		path: '/sortcapy/v1/sources',
	} ) ) as { sources: Array< { id: string; group?: string } > };
	for ( const source of data.sources ) {
		if ( source.group === 'custom' ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/sortcapy/v1/custom-sources/${ source.id }`,
			} );
		}
	}
}

/**
 * Screenshots in English then in French (the Jev mock's sortcapy_e2e_locale
 * cookie), for the documentation. `open` brings the page back to the state to
 * capture after each reload.
 *
 * @param page Page.
 * @param name File name without the language prefix.
 * @param open Reaches the state and returns the element to capture.
 */
async function shots(
	page: Page,
	name: string,
	open: () => Promise< Locator >
) {
	const dir = process.env.SORTCAPY_SCREENSHOTS_DIR;
	if ( ! dir ) {
		return;
	}
	for ( const locale of [ 'en_US', 'fr_FR' ] ) {
		await page
			.context()
			.addCookies( [
				{ name: 'sortcapy_e2e_locale', value: locale, url: BASE_URL },
			] );
		await page.goto( SOURCES );
		const target = await open();
		await target.waitFor();
		await page.waitForTimeout( 300 );
		await target.screenshot( {
			path: `${ dir }/${ locale.slice( 0, 2 ) }-${ name }.png`,
		} );
	}
	await page
		.context()
		.addCookies( [
			{ name: 'sortcapy_e2e_locale', value: 'en_US', url: BASE_URL },
		] );
}

test.use( screenshotOptions );

test.describe( 'Custom integrations', () => {
	test.describe.configure( { mode: 'serial', timeout: 120_000 } );

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', api_key: VALID_KEY, demo: false },
		} );
		await deleteCustomSources( requestUtils );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await deleteCustomSources( requestUtils );
	} );

	test( 'an admin creates a custom integration and turns it on', async ( {
		page,
	} ) => {
		await page.goto( SOURCES );
		await page.getByTestId( 'sortcapy-add' ).click();
		await page
			.getByRole( 'menuitem', { name: /^Custom integration/ } )
			.click();

		const dialog = page.getByTestId( 'sortcapy-custom-source-dialog' );
		await dialog.getByLabel( 'Name' ).fill( 'Support tickets' );
		await dialog
			.getByLabel( 'Description (optional)' )
			.fill( 'Tickets from the help desk.' );
		await dialog
			.getByLabel( 'What should SortCapy decide?' )
			.fill( 'Sort this support ticket by topic.' );
		await expect(
			dialog.getByTestId( 'sortcapy-custom-id' )
		).toContainText( ID );
		await dialog
			.getByRole( 'button', { name: 'Create and configure' } )
			.click();

		// Its page opens, with a webhook for the whole integration.
		await expect(
			page.getByRole( 'heading', { level: 1, name: 'Support tickets' } )
		).toBeVisible();
		await expect( page ).toHaveURL( new RegExp( `source=${ ID }` ) );
		await expect(
			page.getByRole( 'row', { name: /Important.*Accept/ } )
		).toBeVisible();
		await page.getByRole( 'tab', { name: 'Advanced' } ).click();
		await expect( page.getByLabel( 'Webhook' ) ).toHaveAttribute(
			'type',
			'url'
		);
		const sorting = page.getByRole( 'switch', { name: 'Sort new items' } );
		await sorting.click();
		await expect( sorting ).toBeChecked();

		await page.goto( SOURCES );
		await expect(
			page.getByTestId( `sortcapy-source-${ ID }` )
		).toHaveAttribute( 'data-status', 'on' );

		const root = page.locator( '#sortcapy-root' );
		await shots( page, '01-sources', async () => {
			await page.getByTestId( `sortcapy-source-${ ID }` ).waitFor();
			return root;
		} );
		await shots( page, '02-new-source', async () => {
			await page.goto( `${ SOURCES }&add=custom` );
			const created = page.getByTestId( 'sortcapy-custom-source-dialog' );
			await created
				.locator( '#sortcapy-custom-name' )
				.fill( 'Chat messages' );
			await created
				.locator( '#sortcapy-custom-instructions' )
				.fill( 'Sort this chat message by topic.' );
			return created;
		} );
		await shots( page, '03-configure', async () => {
			await page.goto( `${ SOURCES }&source=${ ID }` );
			await page.getByRole( 'tabpanel' ).waitFor();
			return root;
		} );
		await shots( page, '04-how-to-send', async () => {
			await page
				.getByTestId( `sortcapy-source-${ ID }` )
				.locator( 'button[aria-haspopup="menu"]' )
				.click();
			await page.getByRole( 'menuitem' ).first().click();
			return page.getByTestId( 'sortcapy-send-items-dialog' );
		} );
	} );

	test( 'items sent through REST and the ability are decided, doubts reach Review', async ( {
		page,
	} ) => {
		const headers = { 'X-WP-Nonce': await restNonce( page ) };
		const items = `/wp-json/sortcapy/v1/sources/${ ID }/items`;

		const sync = await page.request.post( items, {
			headers,
			data: {
				text: 'Hello, my invoice is wrong, write to ada@example.org.',
				reference: 'ticket-1',
				context: { channel: 'chat' },
			},
		} );
		expect( sync.status() ).toBe( 200 );
		const decided = await sync.json();
		expect( decided ).toMatchObject( {
			source: ID,
			reference: 'ticket-1',
			status: 'auto',
			category: { id: 'important' },
			action: 'accept',
			done: { review: false },
		} );

		const queued = await page.request.post( items, {
			headers,
			data: { text: 'Later please.', mode: 'async' },
		} );
		expect( queued.status() ).toBe( 202 );
		expect( ( await queued.json() ).status ).toBe( 'queued' );

		const anonymous = await page.request.post( items, {
			headers: { Cookie: '' },
			data: { text: 'Hi' },
		} );
		expect( [ 401, 403 ] ).toContain( anonymous.status() );

		const ability = await page.request.post(
			'/wp-json/wp-abilities/v1/abilities/sortcapy/submit/run',
			{
				headers,
				data: {
					input: {
						source: ID,
						text: 'Not sure what this is sortcapy-e2e-unsure',
						reference: 'zap-42',
					},
				},
			}
		);
		expect( ability.status() ).toBe( 200 );
		const doubt = await ability.json();
		expect( doubt ).toMatchObject( {
			status: 'pending_review',
			action: 'review',
			done: { review: true },
		} );

		const read = await page.request.get(
			`${ items }/${ decided.item_id }`,
			{ headers }
		);
		expect( ( await read.json() ).status ).toBe( 'auto' );

		// The doubt waits for a human on SortCapy > To review, its reference as title.
		await page.goto( '/wp-admin/admin.php?page=sortcapy-review' );
		await expect( page.getByText( 'zap-42' ).first() ).toBeVisible();
	} );

	test( 'a custom integration is deleted after a confirmation', async ( {
		page,
	} ) => {
		await page.goto( SOURCES );
		const card = page.getByTestId( `sortcapy-source-${ ID }` );
		await card.getByRole( 'button', { name: /^More actions/ } ).click();
		await page.getByRole( 'menuitem', { name: 'Delete' } ).click();
		const confirm = page.getByTestId(
			'sortcapy-delete-custom-source-dialog'
		);
		await expect( confirm ).toContainText( 'This cannot be undone.' );
		await confirm
			.getByRole( 'button', { name: 'Delete the integration' } )
			.click();
		await expect( card ).toHaveCount( 0 );

		const headers = { 'X-WP-Nonce': await restNonce( page ) };
		const gone = await page.request.post(
			`/wp-json/sortcapy/v1/sources/${ ID }/items`,
			{ headers, data: { text: 'Hello' } }
		);
		expect( gone.status() ).toBe( 404 );
	} );
} );
