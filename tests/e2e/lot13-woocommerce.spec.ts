/**
 * Lot 13: WooCommerce orders (risk score) and products (terms), and
 * Formidable Forms messages, end to end.
 *
 * Orders, products and the Formidable form come from
 * tests/e2e/fixtures/lot13-woocommerce.php; one order goes through the real
 * Store API checkout (cash on delivery). Model answers come from
 * tests/e2e/fixtures/sortcapy-e2e-jev-mock.php (an order with a throwaway
 * e-mail domain or countries that differ is suspicious; a product gets the
 * category whose name is in its text; "backlink" is spam). Background
 * classifications are run at once with WP-CLI. Set SORTCAPY_SCREENSHOTS_DIR
 * to save the screenshots of the lot report (docs/screenshots/lot-13), in
 * English then in French.
 */
import { execFileSync } from 'node:child_process';
import type { Page } from '@playwright/test';
import type { Admin, RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshot, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';
const FIXTURE =
	'wp-content/plugins/sortcapy/tests/e2e/fixtures/lot13-woocommerce.php';
const SITE = process.env.WP_BASE_URL ?? 'http://localhost:8889';

/**
 * Runs a WP-CLI command on the test site and returns its output.
 *
 * @param args Command and arguments after `wp`.
 */
function wp( ...args: string[] ): string {
	return execFileSync(
		'npx',
		[ 'wp-env', '--config=.wp-env.test.json', 'run', 'cli', 'wp', ...args ],
		{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] }
	).trim();
}

/**
 * Runs the fixture script and reads the JSON it prints.
 *
 * @param args Task and its arguments.
 */
function fixture< T >( ...args: string[] ): T {
	return JSON.parse(
		wp( 'eval-file', FIXTURE, ...args ).replace( /^[^{]*/, '' )
	) as T;
}

/**
 * Runs the background classification of an object now.
 *
 * @param source Source identifier.
 * @param id     Object identifier.
 */
function classify( source: string, id: number ) {
	wp( 'eval', `do_action( 'sortcapy_classify', '${ source }', ${ id } );` );
}

/**
 * Notes of an order, newest first.
 * @param id
 */
function notes( id: number ): string {
	return wp(
		'eval',
		`foreach ( wc_get_order_notes( array( 'order_id' => ${ id } ) ) as $note ) { echo $note->content, "\\n"; }`
	);
}

/** What the dev mailbox caught, as JSON ('' when nothing was sent). */
function mailbox(): string {
	try {
		return wp( 'option', 'get', 'sortcapy_dev_mailbox', '--format=json' );
	} catch {
		// No e-mail yet: the option does not exist.
		return '';
	}
}

function status( id: number ): string {
	return wp( 'eval', `echo wc_get_order( ${ id } )->get_status();` );
}

async function reset(
	requestUtils: RequestUtils,
	id: string,
	data: Record< string, unknown >
) {
	await requestUtils.rest( {
		method: 'POST',
		path: `/sortcapy/v1/sources/${ id }/reset`,
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: `/sortcapy/v1/sources/${ id }`,
		data,
	} );
}

/**
 * Opens the Configure dialog of a Source, tall enough for a plain screenshot.
 *
 * @param admin Admin utils.
 * @param page  Page.
 * @param id    Source identifier.
 */
async function openConfigure( admin: Admin, page: Page, id: string ) {
	await page.setViewportSize( { width: 1440, height: 1600 } );
	await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
	await page
		.getByTestId( `sortcapy-source-${ id }` )
		.getByRole( 'button', { name: /Configure|Configurer/ } )
		.click();
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog ).toBeVisible();
	return dialog;
}

async function shot( page: Page, name: string ) {
	if ( process.env.SORTCAPY_SCREENSHOTS_DIR ) {
		// Let the open animations finish.
		await page.waitForTimeout( 400 );
		await page.screenshot( {
			path: `${ process.env.SORTCAPY_SCREENSHOTS_DIR }/${ name }.png`,
		} );
	}
}

test.use( screenshotOptions );

test.describe( 'Lot 13: WooCommerce and Formidable Forms', () => {
	let form: { form: number; page: number };

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', api_key: VALID_KEY },
		} );
		wp(
			'option',
			'update',
			'woocommerce_cod_settings',
			'{"enabled":"yes","title":"Cash on delivery"}',
			'--format=json'
		);
		// The products list shows WooCommerce's own placeholder image (the
		// uploaded one does not exist on the test site).
		wp( 'option', 'update', 'woocommerce_placeholder_image', '0' );
		// Decisions of earlier runs would fill the review queue.
		wp(
			'eval',
			"global $wpdb; $wpdb->query( \"DELETE FROM {$wpdb->prefix}sortcapy_decisions WHERE source IN ( 'orders', 'products', 'formidable' )\" );"
		);
		form = fixture( 'form' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		wp(
			'eval-file',
			FIXTURE,
			'delete-form',
			String( form.form ),
			String( form.page )
		);
		for ( const id of [ 'orders', 'products', 'formidable' ] ) {
			await reset( requestUtils, id, { enabled: false } );
		}
	} );

	test( 'the new Sources are listed and the orders one is set up in its dialog', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await reset( requestUtils, 'orders', { enabled: true } );
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
		for ( const id of [ 'orders', 'products', 'formidable' ] ) {
			await expect(
				page.getByTestId( `sortcapy-source-${ id }` )
			).toBeVisible();
		}
		await screenshot( page, 'en-01-sources' );

		const dialog = await openConfigure( admin, page, 'orders' );
		await expect(
			dialog.getByText( 'Put risky paid orders on hold' )
		).toBeVisible();
		await expect(
			dialog.getByText( /never cancels or refunds an order/ )
		).toBeVisible();
		await shot( page, 'en-02-configure-orders' );
	} );

	test( 'a risky order paid online is held, noted and listed for review', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await reset( requestUtils, 'orders', { enabled: true } );
		const { order, status: created } = fixture< {
			order: number;
			status: string;
		} >( 'paid-order', 'jeanne@mailinator.com' );
		// As paid: the queued classification may already have run in a cron
		// request, so the status is the one the fixture read.
		expect( created ).toBe( 'processing' );

		classify( 'orders', order );

		expect( status( order ) ).toBe( 'on-hold' );
		expect( notes( order ) ).toMatch(
			/Suspicious, risk 9\d% \(throwaway e-mail domain, countries differ.*\)\. Put on hold/
		);

		await admin.visitAdminPage(
			'admin.php',
			`page=wc-orders&action=edit&id=${ order }`
		);
		await expect(
			page.locator( '#woocommerce-order-notes' )
		).toContainText( 'Put on hold until someone checks it' );
		await screenshot( page, 'en-03-order-held' );

		await admin.visitAdminPage( 'admin.php', 'page=wc-orders' );
		await expect( page.locator( `#order-${ order }` ) ).toContainText(
			'Suspicious'
		);
		await screenshot( page, 'en-04-orders-column' );

		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-review' );
		await expect( page.getByText( `Order #${ order }` ) ).toBeVisible();
		await screenshot( page, 'en-05-review-queue' );
	} );

	test( 'an order through the Store API checkout, unpaid, only gets a note', async ( {
		playwright,
		requestUtils,
	} ) => {
		await reset( requestUtils, 'orders', { enabled: true } );
		const { product } = fixture< { product: number } >(
			'paid-order',
			'jeanne@mailinator.com'
		);
		// A guest: the admin session would be the shop's staff, never classified.
		const shopper = await playwright.request.newContext( {
			baseURL: SITE,
			storageState: { cookies: [], origins: [] },
		} );
		const cart = await shopper.get( '/wp-json/wc/store/v1/cart' );
		const headers = {
			Nonce: cart.headers().nonce ?? '',
			'Cart-Token': cart.headers()[ 'cart-token' ] ?? '',
		};
		const added = await shopper.post(
			'/wp-json/wc/store/v1/cart/add-item',
			{
				headers,
				data: { id: product, quantity: 2 },
			}
		);
		expect( added.ok() ).toBeTruthy();
		const address = {
			first_name: 'Paul',
			last_name: 'Durand',
			address_1: '3 place Bellecour',
			city: 'Lyon',
			postcode: '69002',
			country: 'FR',
			email: 'paul.durand@yopmail.com',
			phone: '0612345678',
		};
		const checkout = await shopper.post( '/wp-json/wc/store/v1/checkout', {
			headers,
			data: {
				billing_address: address,
				shipping_address: address,
				payment_method: 'cod',
			},
		} );
		const placed = ( await checkout.json() ) as { order_id?: number };
		expect( checkout.ok(), JSON.stringify( placed ) ).toBeTruthy();
		const order = Number( placed.order_id );
		await shopper.dispose();

		classify( 'orders', order );

		expect( status( order ) ).toBe( 'processing' );
		expect( notes( order ) ).toContain(
			'Not paid online, so the status is unchanged'
		);
	} );

	test( 'a new product gets its category from its description', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await reset( requestUtils, 'products', {
			enabled: true,
			options: { mode: 'assign' },
		} );
		const dialog = await openConfigure( admin, page, 'products' );
		await expect(
			dialog.getByRole( 'checkbox', { name: /Product categories/ } )
		).toBeChecked();
		await shot( page, 'en-06-configure-products' );

		const { product } = fixture< { product: number } >( 'product' );
		classify( 'products', product );

		await admin.visitAdminPage( 'edit.php', 'post_type=product' );
		const row = page.locator( `#post-${ product }` );
		await expect( row ).toContainText( 'Running' );
		await screenshot( page, 'en-07-products-column' );
	} );

	test( 'a Formidable spam is kept in its Spam tab, without e-mail', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await reset( requestUtils, 'formidable', { enabled: true } );
		wp( 'option', 'delete', 'sortcapy_dev_mailbox' );

		await page.goto( `${ SITE }/?page_id=${ form.page }` );
		await page.getByLabel( 'Your name' ).fill( 'Spam Bot' );
		await page.getByLabel( 'Email' ).fill( 'bot@example.org' );
		await page
			.getByLabel( 'Message' )
			.fill( 'Cheap backlink packages for your website, reply now.' );
		await page.getByRole( 'button', { name: /Submit/ } ).click();
		await expect(
			page.getByText( /successfully submitted/ )
		).toBeVisible();

		const stored = wp(
			'eval',
			`global $wpdb; echo (int) $wpdb->get_var( "SELECT is_draft FROM {$wpdb->prefix}frm_items WHERE form_id = ${ form.form } ORDER BY id DESC LIMIT 1" );`
		);
		expect( stored ).toBe( '4' );
		expect( mailbox() ).not.toContain( 'lot 13' );

		await admin.visitAdminPage(
			'admin.php',
			`page=formidable-entries&form=${ form.form }&entry_status=spam`
		);
		await expect( page.getByText( 'Spam Bot' ).first() ).toBeVisible();
		await screenshot( page, 'en-08-formidable-spam' );
	} );

	test( 'order labels are set from the customer note, shown and filtered', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await reset( requestUtils, 'orders', { enabled: true, flags: [] } );
		const dialog = await openConfigure( admin, page, 'orders' );
		const labels = dialog.getByTestId( 'sortcapy-flags' );
		await labels.getByRole( 'button', { name: 'Gift' } ).click();
		await labels.getByRole( 'button', { name: 'Urgent' } ).click();
		await expect( labels.getByTestId( 'sortcapy-flag' ) ).toHaveCount( 2 );
		await expect(
			labels.getByTestId( 'sortcapy-flags-cost' )
		).toContainText( '2 labels of 10.' );
		await labels
			.getByTestId( 'sortcapy-flag' )
			.first()
			.getByRole( 'checkbox', { name: 'Send an e-mail' } )
			.check();
		await labels.getByLabel( 'Send to' ).fill( 'shop@example.com' );
		await labels.scrollIntoViewIfNeeded();
		await shot( page, 'en-09-configure-labels' );
		await dialog.getByRole( 'button', { name: 'Save' } ).click();
		await expect( dialog ).toHaveCount( 0 );

		const saved = await requestUtils.rest< {
			sources: Array< {
				id: string;
				settings: { flags: Array< { id: string; actions: string[] } > };
			} >;
		} >( { path: '/sortcapy/v1/sources' } );
		const orders = saved.sources.find( ( item ) => item.id === 'orders' );
		expect( orders?.settings.flags.map( ( flag ) => flag.id ) ).toEqual( [
			'gift',
			'urgent',
		] );
		expect( orders?.settings.flags[ 0 ]?.actions ).toEqual( [
			'note',
			'email',
		] );

		const { order: gift } = fixture< { order: number } >(
			'paid-order',
			'paul@example.org',
			'It is a gift for my sister, please hurry!'
		);
		const { order: plain } = fixture< { order: number } >(
			'paid-order',
			'anne@example.org'
		);
		classify( 'orders', gift );
		classify( 'orders', plain );
		expect( notes( gift ) ).toContain(
			'SortCapy labels: Gift (94 %), Urgent (94 %).'
		);
		expect( notes( plain ) ).not.toContain( 'SortCapy labels' );

		await page.setViewportSize( { width: 1440, height: 900 } );
		await admin.visitAdminPage(
			'admin.php',
			'page=wc-orders&sortcapy_flag=gift'
		);
		await expect( page.locator( '#sortcapy_flag' ) ).toHaveValue( 'gift' );
		await expect( page.locator( `#order-${ gift }` ) ).toContainText(
			'Urgent'
		);
		await expect( page.locator( `#order-${ plain }` ) ).toHaveCount( 0 );
		await screenshot( page, 'en-10-orders-labels' );
	} );

	test( 'the new settings are in French', async ( {
		admin,
		context,
		page,
		requestUtils,
	} ) => {
		await reset( requestUtils, 'orders', {
			enabled: true,
			flags: [
				{
					id: 'gift',
					label: 'Cadeau',
					description: 'The customer says the order is a gift.',
					threshold: 0.85,
					actions: [ 'note', 'email' ],
					options: { notify_to: 'boutique@example.com' },
				},
			],
		} );
		await context.addCookies( [
			{ name: 'sortcapy_e2e_locale', value: 'fr_FR', url: SITE },
		] );
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
		await expect(
			page.getByTestId( 'sortcapy-source-orders' )
		).toContainText( 'Commandes WooCommerce' );
		await expect(
			page.getByTestId( 'sortcapy-source-products' )
		).toContainText( 'Produits WooCommerce' );
		await screenshot( page, 'fr-01-sources' );

		const dialog = await openConfigure( admin, page, 'orders' );
		await expect(
			dialog.getByText(
				'Mettre en attente les commandes payées risquées'
			)
		).toBeVisible();
		await shot( page, 'fr-02-configure-orders' );
		await expect(
			dialog.getByText( 'Étiquettes', { exact: true } )
		).toBeVisible();
		await dialog.getByTestId( 'sortcapy-flags' ).scrollIntoViewIfNeeded();
		await shot( page, 'fr-04-configure-labels' );

		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-review' );
		await expect( page.getByText( /Commande n°/ ).first() ).toBeVisible();
		await screenshot( page, 'fr-03-review-queue' );
	} );
} );
