/**
 * Network Admin > SortCapy on the multisite network (:8891): the network
 * key, then a bulk run on several sites, estimated and run by each site's
 * own queue. Needs `npm run env:multisite:start`, then:
 *
 *     SORTCAPY_E2E_MULTISITE=1 WP_BASE_URL=http://localhost:8891 \
 *     STORAGE_STATE_PATH=artifacts/storage-states/multisite-admin.json \
 *     npx wp-scripts test-playwright --wp-env-config=.wp-env.multisite.json \
 *     tests/e2e/network-bulk.spec.ts
 *
 * Skipped otherwise: `npm run check` runs on the single site of :8889. Fake
 * keys and the mocked Jev answers of sortcapy-e2e-jev-mock.php only.
 */
import {
	test,
	expect as baseExpect,
	screenshot,
	screenshotOptions,
} from './fixtures';

// Sites wake up through WP-Cron, at most once a minute each.
const expect = baseExpect.configure( { timeout: 30_000 } );

const NETWORK_KEY = 'sk-e2e-valid-network-key-0001';

const NETWORK_SCREEN = '/wp-admin/network/admin.php?page=sortcapy-network';

test.use( screenshotOptions );
test.describe.configure( { mode: 'serial', timeout: 300_000 } );

test.describe( 'Network key and network bulk', () => {
	test.skip(
		! process.env.SORTCAPY_E2E_MULTISITE,
		'Runs on the multisite network: SORTCAPY_E2E_MULTISITE=1'
	);

	test.beforeAll( async ( { requestUtils } ) => {
		// A run left by an earlier pass would block a new one.
		const bulk = await requestUtils.rest< {
			latest: { id: number; state: string } | null;
		} >( { path: '/sortcapy/v1/network/bulk' } );
		if (
			bulk.latest &&
			! [ 'done', 'cancelled' ].includes( bulk.latest.state )
		) {
			await requestUtils.rest( {
				method: 'POST',
				path: `/sortcapy/v1/network/bulk/runs/${ bulk.latest.id }/cancel`,
			} );
		}
		await requestUtils.rest( {
			method: 'DELETE',
			path: '/sortcapy/v1/network/settings/key',
			params: { provider: 'openrouter' },
		} );
	} );

	test( 'a super admin saves a network key that sites without one use', async ( {
		page,
	} ) => {
		await page.goto( `${ NETWORK_SCREEN }&tab=key` );

		await expect( page.getByText( 'No network key yet' ) ).toBeVisible();
		await page.getByLabel( 'API key', { exact: true } ).fill( NETWORK_KEY );
		await page.getByRole( 'button', { name: 'Save' } ).click();

		await expect(
			page.getByText(
				'Sites without a key of their own use the network key for OpenRouter'
			)
		).toBeVisible();
		await expect(
			page.getByTestId( 'sortcapy-key-fingerprint' )
		).toBeVisible();
		await expect( page.getByLabel( 'Replace the API key' ) ).toHaveValue(
			''
		);
		await expect( page.locator( 'body' ) ).not.toContainText( NETWORK_KEY );

		await page.getByRole( 'button', { name: 'Test connection' } ).click();
		await expect(
			page.getByText( 'Connected to the model' )
		).toBeVisible();
		await screenshot( page, 'network-key' );

		await page.getByRole( 'tab', { name: 'Sites' } ).click();
		const community = page
			.getByRole( 'row' )
			.filter( { hasText: 'Capy Community' } );
		await expect( community ).toContainText( 'OpenRouter (network key)' );
		await expect(
			page.getByRole( 'row' ).filter( { hasText: 'Capy Shop' } )
		).toContainText( 'OpenRouter (own key)' );
		await screenshot( page, 'network-settings' );
	} );

	test( 'a run is estimated on each site, started, followed and badged on the site', async ( {
		page,
	} ) => {
		await page.goto( `${ NETWORK_SCREEN }&tab=bulk` );

		const form = page.getByTestId( 'sortcapy-network-run-form' );
		await expect( form ).toBeVisible();
		await form.getByLabel( 'Integration' ).click();
		await page
			.getByRole( 'option', { name: 'Comments', exact: true } )
			.click();
		await form.getByLabel( 'Which items' ).click();
		await page
			.getByRole( 'option', { name: 'Waiting and approved' } )
			.click();
		await form.getByLabel( 'Skip what SortCapy already checked' ).uncheck();

		const sites = form.getByRole( 'table', { name: 'Sites to clean up' } );
		await expect(
			sites.getByRole( 'checkbox', { name: 'Include Capy Community' } )
		).toBeChecked();
		const shop = sites.getByRole( 'checkbox', {
			name: 'Include Capy Shop',
		} );
		await expect( shop ).not.toBeChecked();
		await shop.check();
		await expect(
			form.getByTestId( 'sortcapy-network-own-keys' )
		).toContainText( '1 chosen site uses its own key' );

		await form
			.getByRole( 'button', { name: 'Estimate on 2 sites' } )
			.click();

		const run = page.getByTestId( 'sortcapy-network-run' );
		await expect(
			run.getByTestId( 'sortcapy-network-run-state' )
		).toHaveText( 'Ready to start', { timeout: 180_000 } );
		// Each site counted its own comments, with its own plugins.
		const rows = run.getByRole( 'row' );
		await expect(
			rows.filter( { hasText: 'Capy Community' } )
		).toContainText( 'Estimated' );
		await expect( rows.filter( { hasText: 'Capy Shop' } ) ).toContainText(
			'Estimated'
		);
		await expect(
			run.getByTestId( 'sortcapy-network-run-total' )
		).toContainText(
			/Estimated cost: \$[\d.]+ – \$[\d.]+ for \d+ items\./
		);
		await screenshot( page, 'network-bulk' );

		await run.getByRole( 'button', { name: 'Start on 2 sites' } ).click();
		const dialog = page.getByTestId( 'sortcapy-network-run-confirm' );
		await expect( dialog ).toContainText( 'Estimated cost' );
		await dialog.getByRole( 'button', { name: 'Start' } ).click();

		await expect(
			run.getByTestId( 'sortcapy-network-run-state' )
		).toHaveText( 'Done', { timeout: 180_000 } );
		await expect(
			run.getByTestId( 'sortcapy-network-run-progress' )
		).toHaveText( /^(\d+) of \1 items handled, \$[\d.]+ spent\.$/ );

		// On the site, an ordinary job of its own, badged.
		await page.goto( '/shop/wp-admin/admin.php?page=sortcapy-bulk' );
		await expect(
			page.getByTestId( 'sortcapy-bulk-from-network' ).first()
		).toBeVisible();
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'DELETE',
			path: '/sortcapy/v1/network/settings/key',
			params: { provider: 'openrouter' },
		} );
	} );
} );
