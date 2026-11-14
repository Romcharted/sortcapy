/**
 * Shared E2E fixtures: every test fails if the browser logs an error.
 */
import type { Page } from '@playwright/test';
import { test as base, expect } from '@wordpress/e2e-test-utils-playwright';

export const test = base.extend< { consoleErrors: string[] } >( {
	consoleErrors: [
		async ( { page }, use ) => {
			const errors: string[] = [];
			page.on( 'console', ( message ) => {
				// Sandboxed frames without scripts (the weekly summary preview
				// and the dev mailbox, lot 20.5) refuse the script Playwright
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

/** Retina screenshots when they are saved for a lot report. */
export const screenshotOptions = process.env.SORTCAPY_SCREENSHOTS_DIR
	? { viewport: { width: 1440, height: 900 }, deviceScaleFactor: 2 }
	: {};
