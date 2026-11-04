/**
 * Shared E2E fixtures: every test fails if the browser logs an error.
 */
import { test as base, expect } from '@wordpress/e2e-test-utils-playwright';

export const test = base.extend< { consoleErrors: string[] } >( {
	consoleErrors: [
		async ( { page }, use ) => {
			const errors: string[] = [];
			page.on( 'console', ( message ) => {
				if ( message.type() === 'error' ) {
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
