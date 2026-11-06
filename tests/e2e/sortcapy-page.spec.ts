/**
 * The SortCapy admin page: welcome screen, dialog, status table.
 */
import { test, expect } from './fixtures';

interface Health {
	plugin_version: string;
}

test.describe( 'SortCapy admin page', () => {
	test.beforeEach( async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		await expect( page.getByTestId( 'sortcapy-version' ) ).toBeVisible();
	} );

	test( 'is reachable from its menu entry', async ( { page } ) => {
		const item = page.locator( '#adminmenu #toplevel_page_sortcapy' );
		await expect( item ).toHaveClass( /current/ );
		await expect( item.getByRole( 'link' ).first() ).toHaveText(
			'SortCapy'
		);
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

	test( 'shows the welcome screen and the plugin version', async ( {
		page,
		requestUtils,
	} ) => {
		const health = await requestUtils.rest< Health >( {
			path: '/sortcapy/v1/health',
		} );
		const root = page.locator( '#sortcapy-root' );

		await expect(
			root.getByRole( 'heading', { level: 1, name: 'SortCapy' } )
		).toBeVisible();
		await expect( root.getByText( 'SortCapy is ready' ) ).toBeVisible();
		await expect( root.getByTestId( 'sortcapy-version' ) ).toHaveText(
			`Version ${ health.plugin_version }`
		);
		await expect( root.getByText( 'Requirements met' ) ).toBeVisible();
		await expect(
			root.getByText( 'Action Scheduler ready' )
		).toBeVisible();

		const table = root.getByRole( 'table', { name: 'System status' } );
		await expect( table.locator( 'tbody tr' ) ).toHaveCount( 6 );
	} );

	test( 'opens a styled dialog inside #sortcapy-root', async ( { page } ) => {
		await page.getByRole( 'button', { name: 'Open demo dialog' } ).click();

		const dialog = page.getByRole( 'dialog', {
			name: 'Dialogs stay styled',
		} );
		await expect( dialog ).toBeVisible();

		// The portal lives inside the plugin root, not in <body>.
		expect(
			await dialog.evaluate(
				( element ) => element.closest( '#sortcapy-root' ) !== null
			)
		).toBe( true );
		await expect( page.locator( 'body > [role="dialog"]' ) ).toHaveCount(
			0
		);

		// shadcn/ui styles are applied to the portalled content. The radius and
		// padding follow the design tokens (rounded-lg is --radius, p-6 is six
		// --density units), so they are measured rather than hard-coded.
		const styles = await dialog.evaluate( ( element ) => {
			const computed = getComputedStyle( element );
			const probe = document.createElement( 'div' );
			probe.style.cssText =
				'position:absolute;visibility:hidden;width:var(--radius);height:calc(var(--density) * 6)';
			element.closest( '#sortcapy-root' )?.appendChild( probe );
			const tokens = getComputedStyle( probe );
			const expected = { radius: tokens.width, padding: tokens.height };
			probe.remove();
			return {
				expected,
				position: computed.position,
				backgroundColor: computed.backgroundColor,
				borderRadius: computed.borderTopLeftRadius,
				borderStyle: computed.borderTopStyle,
				boxShadow: computed.boxShadow,
				paddingTop: computed.paddingTop,
				zIndex: computed.zIndex,
			};
		} );
		expect( styles ).toMatchObject( {
			position: 'fixed',
			borderRadius: styles.expected.radius,
			borderStyle: 'solid',
			zIndex: '100001',
		} );
		// Layout rounds the probe's height to 1/64 px: compare as numbers.
		expect( parseFloat( styles.paddingTop ) ).toBeCloseTo(
			parseFloat( styles.expected.padding ),
			1
		);
		expect( styles.borderRadius ).not.toBe( '0px' );
		expect( styles.backgroundColor ).not.toBe( 'rgba(0, 0, 0, 0)' );
		expect( styles.boxShadow ).not.toBe( 'none' );

		// The overlay is dimmed and covers the admin bar.
		const overlay = page.locator( '[data-slot="dialog-overlay"]' );
		expect(
			await overlay.evaluate(
				( element ) => getComputedStyle( element ).backgroundColor
			)
		).not.toBe( 'rgba(0, 0, 0, 0)' );
		expect(
			await page.evaluate( () => {
				const element = document.elementFromPoint( 400, 10 );
				return element?.getAttribute( 'data-slot' );
			} )
		).toBe( 'dialog-overlay' );

		await dialog.getByRole( 'button', { name: 'Got it' } ).click();
		await expect( dialog ).toBeHidden();
	} );

	test( 'sorts the status table', async ( { page } ) => {
		const table = page.getByRole( 'table', { name: 'System status' } );
		const header = table.getByRole( 'columnheader', { name: 'Name' } );
		const firstName = table
			.locator( 'tbody tr' )
			.first()
			.locator( 'td' )
			.nth( 1 );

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
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		await expect( page.getByTestId( 'sortcapy-version' ) ).toBeVisible();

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

		await page.getByRole( 'button', { name: 'Open demo dialog' } ).click();
		const dialog = page.getByRole( 'dialog', {
			name: 'Dialogs stay styled',
		} );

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
