/**
 * Lot 2 mood tour: walks every SortCapy screen and saves one screenshot per
 * state, so the moods can be compared on the same pages. Only runs from
 * `node tools/mood-tour.mjs`, which builds the admin with a mood and sets
 * SORTCAPY_MOOD and SORTCAPY_SCREENSHOTS_DIR. Fake keys and the mocked Jev
 * responses of tests/e2e/fixtures/sortcapy-e2e-jev-mock.php only.
 */
import {
	test,
	expect as baseExpect,
	screenshot,
	screenshotOptions,
} from './fixtures';

// wp-env on Windows serves pages from a slow 9p mount: allow 30 s per check.
const expect = baseExpect.configure( { timeout: 30_000 } );

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';
const WRONG_KEY = 'sk-e2e-wrong-key-for-playwright-0002';

test.use( screenshotOptions );
test.describe.configure( { mode: 'serial', timeout: 180_000 } );

test.describe( 'Mood tour', () => {
	test.skip(
		! process.env.SORTCAPY_MOOD || ! process.env.SORTCAPY_SCREENSHOTS_DIR,
		'Run through tools/mood-tour.mjs'
	);

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'woocommerce' );
		for ( const id of [ 'comments', 'woocommerce_reviews' ] ) {
			await requestUtils.rest( {
				method: 'POST',
				path: `/sortcapy/v1/sources/${ id }/reset`,
			} );
		}
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/comments',
			data: { enabled: true },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: {
				provider: 'openrouter',
				model: 'typesafe/jev-1.14',
				api_key: VALID_KEY,
			},
		} );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'woocommerce' );
	} );

	test( 'dashboard', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		// Wait for the health data, not just the empty table.
		await expect( page.getByTestId( 'sortcapy-version' ) ).toBeVisible();
		await expect(
			page
				.locator( '#sortcapy-root' )
				.getByRole( 'table', { name: 'System status' } )
		).not.toContainText( 'Loading' );
		await screenshot( page, '01-dashboard' );
	} );

	test( 'sources, one greyed out', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await requestUtils.deactivatePlugin( 'woocommerce' );
		try {
			await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
			const reviews = page.getByTestId(
				'sortcapy-source-woocommerce_reviews'
			);
			await expect( reviews ).toHaveAttribute( 'data-available', 'no' );
			await screenshot( page, '02-sources' );
		} finally {
			await requestUtils.activatePlugin( 'woocommerce' );
		}
	} );

	test( 'configure dialog with an open select', async ( { admin, page } ) => {
		// A plain screenshot: resizing the window would close the Select.
		await page.setViewportSize( { width: 1440, height: 1500 } );
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
		await page
			.getByTestId( 'sortcapy-source-comments' )
			.getByRole( 'button', { name: 'Configure' } )
			.click();
		const dialog = page.getByRole( 'dialog' );
		await expect( dialog ).toBeVisible();
		await dialog
			.getByTestId( 'sortcapy-category' )
			.nth( 1 )
			.getByRole( 'combobox' )
			.click();
		await expect( page.getByRole( 'listbox' ) ).toBeVisible();
		// Let the open animations finish.
		await page.waitForTimeout( 400 );
		await page.screenshot( {
			path: `${ process.env.SORTCAPY_SCREENSHOTS_DIR }/03-configure-select.png`,
		} );
	} );

	test( 'settings, key saved and tested', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );
		await expect(
			root.getByTestId( 'sortcapy-key-fingerprint' )
		).toBeVisible();
		await root.getByRole( 'button', { name: 'Test connection' } ).click();
		await expect(
			root.getByTestId( 'sortcapy-test-result' )
		).toContainText( 'Connected to Jev' );
		await screenshot( page, '04-settings-tested' );
	} );

	test( 'settings, wrong key', async ( { admin, page, requestUtils } ) => {
		await requestUtils.rest( {
			method: 'DELETE',
			path: '/sortcapy/v1/settings/key',
			params: { provider: 'openrouter' },
		} );
		try {
			await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
			const root = page.locator( '#sortcapy-root' );
			await root
				.getByLabel( 'API key', { exact: true } )
				.fill( WRONG_KEY );
			await root
				.getByRole( 'button', { name: 'Test connection' } )
				.click();
			await expect(
				root.getByTestId( 'sortcapy-test-result' )
			).toContainText( 'Connection failed' );
			await screenshot( page, '05-settings-wrong-key' );

			// Without a key, the Sources screen warns about it.
			await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
			await expect(
				page.getByTestId( 'sortcapy-sources-no-key' )
			).toBeVisible();
			await screenshot( page, '06-sources-no-key' );
		} finally {
			await requestUtils.rest( {
				method: 'POST',
				path: '/sortcapy/v1/settings',
				data: { provider: 'openrouter', api_key: VALID_KEY },
			} );
		}
	} );
} );
