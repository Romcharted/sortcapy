/**
 * The SortCapy menu and the Overview: menu entries, with and without a key,
 * the status table of Settings, and the dialog animation (on the Integrations
 * screen).
 */
import { test, expect } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';

test.describe( 'SortCapy Overview', () => {
	test.beforeEach( async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		await expect(
			page
				.getByTestId( 'sortcapy-overview' )
				.or( page.getByTestId( 'sortcapy-welcome' ) )
		).toBeVisible();
	} );

	test( 'is reachable from its menu entry, with its sub-pages', async ( {
		page,
	} ) => {
		const item = page.locator( '#adminmenu #toplevel_page_sortcapy' );
		await expect( item ).toHaveClass( /current/ );
		await expect( item.getByRole( 'link' ).first() ).toHaveText(
			'SortCapy'
		);
		await expect( item.locator( '.wp-submenu a' ) ).toHaveText( [
			'Overview',
			/^To review/,
			'Integrations',
			'Existing content',
			'Accuracy',
			'Settings',
		] );
	} );

	test( 'shows Capy in the menu and the page title', async ( { page } ) => {
		// WordPress paints the SVG data URI of the menu icon itself
		// (svg-painter.js): it ends up as a background image.
		const icon = page.locator(
			'#adminmenu #toplevel_page_sortcapy .wp-menu-image'
		);
		await expect( icon ).toHaveCSS(
			'background-image',
			/^url\("data:image\/svg\+xml;base64,/
		);

		const logo = page
			.locator( '#sortcapy-root' )
			.getByRole( 'heading', { level: 1 } )
			.getByTestId( 'sortcapy-logo' );
		await expect( logo ).toBeVisible();
		await expect( logo ).toHaveAttribute( 'alt', '' );
		expect(
			await logo.evaluate(
				( img ) => ( img as HTMLImageElement ).naturalWidth
			)
		).toBeGreaterThan( 0 );
	} );

	test( 'leads to the setup assistant, then shows the figures once there is a key', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const root = page.locator( '#sortcapy-root' );
		const removeKey = () =>
			requestUtils.rest( {
				method: 'DELETE',
				path: '/sortcapy/v1/settings/key',
				params: { provider: 'openrouter' },
			} );

		await removeKey();
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		await expect(
			root
				.getByTestId( 'sortcapy-welcome' )
				.getByRole( 'link', { name: 'Open the setup assistant' } )
		).toHaveAttribute( 'href', 'admin.php?page=sortcapy&setup=1' );
		await expect(
			root.getByRole( 'group', { name: 'Period' } )
		).toHaveCount( 0 );

		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', api_key: VALID_KEY },
		} );
		try {
			await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
			await expect(
				root.getByRole( 'heading', { level: 1, name: 'Overview' } )
			).toBeVisible();
			await expect(
				root
					.getByTestId( 'sortcapy-to-review' )
					.or( root.getByTestId( 'sortcapy-nothing-to-review' ) )
			).toBeVisible();
			await expect(
				root
					.getByTestId( 'sortcapy-stats-empty' )
					.or( root.getByTestId( 'sortcapy-stat-decisions' ) )
			).toBeVisible();
			await expect(
				root.getByRole( 'link', { name: 'Full history' } )
			).toBeVisible();
			await expect(
				root.getByTestId( 'sortcapy-not-protected' )
			).toBeVisible();
			// All is well: not a word about the system.
			await expect(
				root.getByTestId( 'sortcapy-health-notice' )
			).toHaveCount( 0 );

			await root.getByRole( 'button', { name: '7 days' } ).click();
			await expect( page ).toHaveURL( /[?&]days=7(&|$)/ );
			await page.reload();
			await expect(
				root.getByRole( 'button', { name: '7 days' } )
			).toHaveAttribute( 'aria-pressed', 'true' );
		} finally {
			await removeKey();
		}
	} );

	test( 'sorts the status table of Settings', async ( { admin, page } ) => {
		await admin.visitAdminPage(
			'admin.php',
			'page=sortcapy-settings&section=system'
		);
		const table = page.getByRole( 'table', { name: 'System status' } );
		const header = table.getByRole( 'columnheader', { name: 'Name' } );
		const firstName = table
			.locator( 'tbody tr' )
			.first()
			.locator( 'td' )
			.first();

		await expect( header ).toHaveAttribute( 'aria-sort', 'none' );
		await expect( firstName ).toHaveText( 'SortCapy version' );

		await header.getByRole( 'button' ).click();
		await expect( header ).toHaveAttribute( 'aria-sort', 'ascending' );
		await expect( firstName ).toHaveText( 'Action Scheduler' );

		await header.getByRole( 'button' ).click();
		await expect( header ).toHaveAttribute( 'aria-sort', 'descending' );
		await expect( firstName ).toHaveText( 'WordPress version' );
	} );
} );

test.describe( 'Dialog animation', () => {
	// @wordpress/scripts disables motion by default; this test needs it.
	test.use( {
		contextOptions: {
			reducedMotion: 'no-preference',
			strictSelectors: true,
		},
	} );

	test( 'plays the open animation', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
		const add = page.getByTestId( 'sortcapy-add' );
		await expect( add ).toBeVisible();

		await page.evaluate( () => {
			const events: Array< {
				type: string;
				name: string;
				slot?: string;
			} > = [];
			(
				window as unknown as { sortcapyAnimations: typeof events }
			 ).sortcapyAnimations = events;
			for ( const type of [ 'animationstart', 'animationend' ] ) {
				document.addEventListener(
					type,
					( event ) => {
						const animation = event as AnimationEvent;
						events.push( {
							type,
							name: animation.animationName,
							slot: ( animation.target as HTMLElement ).dataset
								.slot,
						} );
					},
					true
				);
			}
		} );

		await add.click();
		await page
			.getByRole( 'menuitem', { name: /^Custom integration/ } )
			.click();
		const dialog = page.getByRole( 'dialog' );

		// tw-animate-css "enter" keyframes, unprefixed and unscoped, run on
		// both the overlay and the content, for 200 ms on the content.
		await expect
			.poll( () =>
				page.evaluate(
					() =>
						(
							window as unknown as {
								sortcapyAnimations: unknown[];
							}
						 ).sortcapyAnimations
				)
			)
			.toEqual(
				expect.arrayContaining( [
					{
						type: 'animationstart',
						name: 'enter',
						slot: 'dialog-overlay',
					},
					{
						type: 'animationstart',
						name: 'enter',
						slot: 'dialog-content',
					},
					{
						type: 'animationend',
						name: 'enter',
						slot: 'dialog-content',
					},
				] )
			);
		expect(
			await dialog.evaluate( ( element ) => {
				const computed = getComputedStyle( element );
				return {
					name: computed.animationName,
					duration: computed.animationDuration,
					opacity: computed.opacity,
				};
			} )
		).toEqual( { name: 'enter', duration: '0.2s', opacity: '1' } );
	} );
} );
