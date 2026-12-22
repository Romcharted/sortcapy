/**
 * Integrations screen: list, switches, unavailable sources, thresholds and
 * categories dialog. Only fake keys are used. Set SORTCAPY_SCREENSHOTS_DIR to
 * save the screenshots (for example artifacts/screenshots).
 */
import { test, expect, screenshot, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';

test.use( screenshotOptions );

test.describe( 'SortCapy sources', () => {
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

	test( 'lists the sources and turns one on', async ( { admin, page } ) => {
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
		await expect(
			comments.getByText( 'Off', { exact: true } )
		).toBeVisible();
		await expect( comments ).toContainText( '85%' );
		await expect( comments ).toContainText( 'Spam → Mark as spam' );
		await expect(
			root.getByTestId( 'sortcapy-source-woocommerce_reviews' )
		).toHaveAttribute( 'data-available', 'yes' );

		await comments.getByRole( 'switch' ).click();
		await expect(
			comments.getByText( 'On', { exact: true } )
		).toBeVisible();
		await screenshot( page, '01-sources' );

		await page.reload();
		await expect(
			root.getByTestId( 'sortcapy-source-comments' ).getByRole( 'switch' )
		).toBeChecked();
	} );

	test( 'edits thresholds and categories in a dialog', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
		const comments = page.getByTestId( 'sortcapy-source-comments' );
		await comments.getByRole( 'button', { name: 'Configure' } ).click();

		const dialog = page.getByRole( 'dialog' );
		await expect( dialog ).toBeVisible();
		// Portalled inside the plugin root, so the scoped styles apply.
		await expect(
			page.locator(
				'#sortcapy-root [data-sortcapy-portal] [role="dialog"]'
			)
		).toHaveCount( 1 );

		await dialog.getByLabel( 'Act automatically from (%)' ).fill( '90' );
		await screenshot( page, '02-configure-dialog' );
		await dialog.getByRole( 'button', { name: 'Add a category' } ).click();
		const added = dialog.getByTestId( 'sortcapy-category' ).last();
		await added.getByLabel( 'Name' ).fill( 'Self-promotion' );
		await added
			.getByLabel( 'Description sent to the model' )
			.fill( 'The author mainly promotes their own product or site.' );

		// The action Select opens above the dialog.
		await added.getByRole( 'combobox' ).click();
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

		await dialog.getByRole( 'button', { name: 'Save' } ).click();
		await expect( dialog ).toBeHidden();
		await expect( comments ).toContainText( '90%' );
		await expect( comments ).toContainText(
			'Self-promotion → Hold for moderation'
		);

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

	test( 'greys out the reviews source while WooCommerce is inactive', async ( {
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
			await expect(
				reviews.getByText( 'Unavailable', { exact: true } )
			).toBeVisible();
			await expect( reviews ).toContainText(
				'Requires WooCommerce. Install and activate it to use this source.'
			);
			await expect( reviews.getByRole( 'switch' ) ).toBeDisabled();
			await screenshot( page, '03-reviews-without-woocommerce' );
		} finally {
			await requestUtils.activatePlugin( 'woocommerce' );
		}
	} );

	test( 'warns that sources do nothing without a key', async ( {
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
