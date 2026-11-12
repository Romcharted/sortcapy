import { describe, expect, it } from 'vitest';

import type { Health } from '@/api/health';
import { healthRows } from '@/screens/healthRows';

function health( breaker: Partial< Health[ 'breaker' ] > = {} ): Health {
	return {
		plugin_version: '0.1.0',
		api_version: '1.1',
		wordpress_version: '7.1.4',
		php_version: '8.3.6',
		requirements: { wordpress: '6.9', php: '8.1' },
		action_scheduler: {
			ready: true,
			version: '4.2.0',
			source: 'SortCapy',
			copies: 1,
		},
		breaker: {
			open: false,
			until: null,
			reason: null,
			provider: null,
			key_refused: false,
			...breaker,
		},
	};
}

function providerRow( report: Health ) {
	return healthRows( report ).find( ( row ) => row.id === 'provider' );
}

describe( 'healthRows', () => {
	it( 'shows the provider calls running', () => {
		expect( providerRow( health() ) ).toMatchObject( {
			name: 'Provider calls',
			value: 'Running',
			status: 'ok',
		} );
	} );

	it( 'says when a refused key paused the calls', () => {
		const row = providerRow(
			health( {
				open: true,
				until: 1_800_000_300,
				reason: 'payment_required',
				provider: 'OpenRouter',
				key_refused: true,
			} )
		);

		expect( row?.status ).toBe( 'error' );
		expect( row?.value ).toMatch(
			/^Paused until .+: OpenRouter refused the API key\. Fix it in Settings\.$/
		);
	} );

	it( 'tells provider errors apart from a refused key', () => {
		const row = providerRow(
			health( {
				open: true,
				until: 1_800_000_060,
				reason: 'rate_limited',
				provider: 'Vercel AI Gateway',
			} )
		);

		expect( row?.status ).toBe( 'warning' );
		expect( row?.value ).toMatch( /after provider errors$/ );
	} );
} );
