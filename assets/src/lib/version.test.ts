import { describe, expect, it } from 'vitest';

import { compareVersions } from './version';

describe( 'compareVersions', () => {
	it.each( [
		[ '7.1.4', '6.9', 1 ],
		[ '6.9', '6.9.0', 0 ],
		[ '6.8.3', '6.9', -1 ],
		[ '8.3.6-1ubuntu1', '8.1', 1 ],
		[ '8.1.0', '8.1', 0 ],
		[ '10.0', '9.9', 1 ],
	] )( 'compares %s with %s', ( a, b, sign ) => {
		expect( Math.sign( compareVersions( a, b ) ) ).toBe( sign );
	} );
} );
