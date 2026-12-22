/**
 * Integrations: the list and its switches, missing plugins, and the page of an
 * integration (categories, sensitivity, unsaved changes). Only fake keys are
 * used. Set SORTCAPY_SCREENSHOTS_DIR to save the screenshots (for example
 * artifacts/screenshots).
 */
import {
	test,
	expect,
	screenshot,
	screenshotOptions,
	saveIntegration,
} from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';

test.use( screenshotOptions );

test.describe( 'SortCapy integrations', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', api_key: VALID_KEY },
		} );
		for ( const id of [ 'comments', 'woocommerce_reviews' ] ) {
			await requestUtils.rest( {
				method: 'POST',
				path: `/sortcapy/v1/sources/${ id }/reset`,
			} );
			await requestUtils.rest( {
				method: 'POST',
				path: `/sortcapy/v1/sources/${ id }`,
				data: { enabled: false },
			} );
		}
	} );

	test( 'lists them and turns one on', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );

		const root = page.locator( '#sortcapy-root' );
		await expect(
			root.getByRole( 'heading', { level: 1, name: 'Integrations' } )
		).toBeVisible();
		await expect(
			page.locator(
				'#adminmenu a[href="admin.php?page=sortcapy-sources"]'
			)
		).toHaveText( 'Integrations' );

		const comments = root.getByTestId( 'sortcapy-source-comments' );
		await expect( comments ).toHaveAttribute( 'data-status', 'off' );
		await expect(
			root.getByTestId( 'sortcapy-source-woocommerce_reviews' )
		).toHaveAttribute( 'data-status', 'off' );

		await comments.getByRole( 'switch' ).click();
		await expect( comments ).toHaveAttribute( 'data-status', 'on' );
		await screenshot( page, '01-sources' );

		await page.reload();
		await expect(
			root.getByTestId( 'sortcapy-source-comments' ).getByRole( 'switch' )
		).toBeChecked();
	} );

	test( 'edits categories and sensitivity on its own page', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
		const root = page.locator( '#sortcapy-root' );
		await root.getByRole( 'link', { name: 'Configure Comments' } ).click();
		await expect( page ).toHaveURL( /&source=comments/ );
		await expect(
			root.getByRole( 'heading', { level: 1, name: 'Comments' } )
		).toBeFocused();
		await screenshot( page, '02-integration' );

		await root.getByRole( 'button', { name: 'Add a category' } ).click();
		const panel = page.getByRole( 'dialog' );
		// Portalled inside the plugin root, so the scoped styles apply.
		await expect(
			page.locator(
				'#sortcapy-root [data-sortcapy-portal] [role="dialog"]'
			)
		).toHaveCount( 1 );
		await panel.getByLabel( 'Name' ).fill( 'Self-promotion' );
		await panel
			.getByLabel( 'What belongs in it' )
			.fill( 'The author mainly promotes their own product or site.' );

		// The action Select opens above the panel.
		await panel.getByRole( 'combobox' ).click();
		const listbox = page.getByRole( 'listbox' );
		await expect( listbox ).toBeVisible();
		const zIndex = await listbox.evaluate( ( element ) =>
			Number(
				getComputedStyle(
					element.closest( '[data-radix-popper-content-wrapper]' ) ??
						element
				).zIndex
			)
		);
		expect( zIndex ).toBeGreaterThan( 100001 );
		await page
			.getByRole( 'option', { name: 'Hold for moderation' } )
			.click();
		await panel.getByRole( 'button', { name: 'Done' } ).click();
		await expect(
			root.getByRole( 'row', {
				name: /Self-promotion.*Hold for moderation/,
			} )
		).toBeVisible();

		// Five steps of 1% from the default, with the keyboard.
		await root.getByRole( 'tab', { name: 'Sensitivity' } ).click();
		const auto = root.getByRole( 'slider', { name: 'On its own from' } );
		await expect( auto ).toHaveAttribute( 'aria-valuenow', '85' );
		for ( let step = 0; step < 5; step++ ) {
			await auto.press( 'ArrowRight' );
		}
		await expect( auto ).toHaveAttribute( 'aria-valuenow', '90' );
		await expect(
			root.getByTestId( 'sortcapy-custom-level' )
		).toBeVisible();
		await screenshot( page, '03-sensitivity' );

		// Leaving asks first.
		await root.getByRole( 'link', { name: 'All integrations' } ).click();
		await page.getByRole( 'button', { name: 'Keep editing' } ).click();
		await saveIntegration( page );

		const saved = await requestUtils.rest< {
			sources: Array< {
				id: string;
				settings: {
					auto_threshold: number;
					categories: Array< { id: string } >;
				};
			} >;
		} >( { path: '/sortcapy/v1/sources' } );
		const source = saved.sources.find( ( item ) => item.id === 'comments' );
		expect( source?.settings.auto_threshold ).toBe( 0.9 );
		expect(
			source?.settings.categories.map( ( item ) => item.id )
		).toEqual( [ 'ham', 'spam', 'toxic', 'self_promotion' ] );
	} );

	test( 'folds the reviews while WooCommerce is inactive', async ( {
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
			await page.getByRole( 'button', { name: 'Show them' } ).click();
			await expect( reviews ).toHaveAttribute( 'data-status', 'missing' );
			await expect( reviews ).toContainText(
				'Not installed: WooCommerce'
			);
			await expect( reviews.getByRole( 'switch' ) ).toHaveCount( 0 );
			await screenshot( page, '04-reviews-without-woocommerce' );

			await admin.visitAdminPage(
				'admin.php',
				'page=sortcapy-sources&source=woocommerce_reviews'
			);
			await expect(
				page.getByTestId( 'sortcapy-integration-missing' )
			).toContainText(
				'Requires WooCommerce. Install and activate it to use this integration.'
			);
		} finally {
			await requestUtils.activatePlugin( 'woocommerce' );
		}
	} );

	test( 'warns that integrations do nothing without a key', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'DELETE',
			path: '/sortcapy/v1/settings/key',
			params: { provider: 'openrouter' },
		} );

		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );

		const alert = page.getByTestId( 'sortcapy-sources-no-key' );
		await expect( alert ).toContainText( 'No API key yet' );
		await expect(
			page.locator( '#sortcapy-root [data-illustration="api-error"]' )
		).toBeVisible();
		await expect(
			alert.getByRole( 'link', { name: 'Add a key in Settings' } )
		).toHaveAttribute( 'href', 'admin.php?page=sortcapy-settings' );
	} );
} );
