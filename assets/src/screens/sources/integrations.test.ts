/**
 * External dependencies
 */
import { describe, expect, it } from 'vitest';

/**
 * Internal dependencies
 */
import { initials, installUrl } from './integrations';
import { usageText } from './usage';

describe( 'initials', () => {
	it( 'takes two words when both have a capital, else two letters', () => {
		expect( initials( 'Contact Form 7' ) ).toBe( 'CF' );
		expect( initials( 'WPForms' ) ).toBe( 'WP' );
		expect( initials( 'Avis produits' ) ).toBe( 'Av' );
		expect( initials( 'élèves' ) ).toBe( 'Él' );
		expect( initials( '' ) ).toBe( '' );
	} );
} );

describe( 'installUrl', () => {
	it( 'searches the plugin by its name', () => {
		expect( installUrl( 'Contact Form 7' ) ).toBe(
			'plugin-install.php?tab=search&type=term&s=Contact+Form+7'
		);
	} );
} );

describe( 'usageText', () => {
	it( 'only counts what was blocked when something was', () => {
		expect( usageText( undefined ) ).toBe( 'Nothing sorted in 30 days' );
		expect( usageText( { sorted: 8, blocked: 0 } ) ).toBe(
			'8 sorted in 30 days'
		);
		expect( usageText( { sorted: 1320, blocked: 34 } ) ).toBe(
			'1,320 sorted, 34 blocked in 30 days'
		);
	} );
} );
