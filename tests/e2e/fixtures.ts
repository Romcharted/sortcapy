/**
 * Shared E2E fixtures: every test fails if the browser logs an error.
 */
import type { Locator, Page } from '@playwright/test';
import {
	test as base,
	expect,
	type Admin,
} from '@wordpress/e2e-test-utils-playwright';

export const test = base.extend< { consoleErrors: string[] } >( {
	consoleErrors: [
		async ( { page }, use ) => {
			const errors: string[] = [];
			page.on( 'console', ( message ) => {
				// Sandboxed frames without scripts (the weekly summary preview
				// and the dev mailbox) refuse the script Playwright
				// injects in every frame: that refusal is the point.
				if (
					message.type() === 'error' &&
					! message
						.text()
						.startsWith(
							"Blocked script execution in 'about:srcdoc' because the document's frame is sandboxed"
						)
				) {
					errors.push( message.text() );
				}
			} );
			page.on( 'pageerror', ( error ) => {
				errors.push( error.message );
			} );
			await use( errors );
			expect( errors, 'errors in the browser console' ).toEqual( [] );
		},
		{ auto: true },
	],
} );

export { expect };

/**
 * Opens a tab of an integration's own page, by its address: the names of the
 * tabs change with the language.
 *
 * @param admin Admin utils.
 * @param page  Page.
 * @param id    Source identifier.
 * @param tab   Tab.
 */
export async function openIntegration(
	admin: Admin,
	page: Page,
	id: string,
	tab: 'categories' | 'sensitivity' | 'labels' | 'advanced' = 'categories'
): Promise< Locator > {
	// Tall enough for a plain screenshot.
	await page.setViewportSize( { width: 1440, height: 1600 } );
	await admin.visitAdminPage(
		'admin.php',
		`page=sortcapy-sources&source=${ id }&tab=${ tab }`
	);
	const root = page.locator( '#sortcapy-root' );
	await expect( root.getByRole( 'tabpanel' ) ).toBeVisible();
	return root;
}

/**
 * Saves the changes of an integration, and waits until they are.
 *
 * @param page Page.
 */
export async function saveIntegration( page: Page ) {
	const bar = page.getByTestId( 'sortcapy-save-bar' );
	await bar.getByRole( 'button', { name: 'Save' } ).click();
	await expect( bar ).toHaveCount( 0 );
}

/**
 * Saves a screenshot of the whole page when SORTCAPY_SCREENSHOTS_DIR is set.
 * The window is grown to the page height instead of using fullPage, which
 * draws wp-admin's fixed admin bar in the middle of long pages.
 *
 * @param page Page.
 * @param name File name, without extension.
 */
export async function screenshot( page: Page, name: string ) {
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

/** Retina screenshots when they are saved. */
export const screenshotOptions = process.env.SORTCAPY_SCREENSHOTS_DIR
	? { viewport: { width: 1440, height: 900 }, deviceScaleFactor: 2 }
	: {};
