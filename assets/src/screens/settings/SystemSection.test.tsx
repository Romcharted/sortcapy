import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type { Health } from '@/api/health';
import { page } from '@/lib/page';
import { calls, routeApi } from '@/test/api';
import { provider, savedKey, settings } from '@/test/settings';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const health: Health = {
	plugin_version: '0.1.0',
	api_version: '1.10',
	wordpress_version: '7.2',
	php_version: '8.3.38',
	requirements: { wordpress: '6.9', php: '8.1' },
	action_scheduler: {
		ready: true,
		version: '4.2.0',
		source: 'sortcapy',
		copies: 1,
	},
	breaker: settings().breaker,
};

describe( 'SystemSection', () => {
	beforeEach( () => {
		vi.mocked( apiFetch ).mockReset();
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=sortcapy-settings&section=system'
		);
	} );

	it( 'shows the version and the status, and copies them for support', async () => {
		const user = userEvent.setup();
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings(),
			'GET /sortcapy/v1/health': () => health,
		} );
		render( <App screen="settings" /> );

		expect( await screen.findByText( 'SortCapy 0.1.0' ) ).toBeVisible();
		expect( screen.getByRole( 'table' ) ).toHaveTextContent( '8.3.38' );
		await user.click(
			screen.getByRole( 'button', { name: 'Copy the diagnostics' } )
		);
		expect(
			await screen.findByText( 'Diagnostics copied.' )
		).toBeVisible();
		expect( await navigator.clipboard.readText() ).toContain( '8.3.38' );
	} );

	it( 'leads to the setup assistant', async () => {
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings(),
			'GET /sortcapy/v1/health': () => health,
		} );
		render( <App screen="settings" /> );

		expect(
			await screen.findByRole( 'link', {
				name: 'Run the setup assistant again',
			} )
		).toHaveAttribute( 'href', 'admin.php?page=sortcapy&setup=1' );
	} );

	it( 'works when the settings do not load, and tries the status again', async () => {
		const user = userEvent.setup();
		let attempts = 0;
		routeApi( {
			'GET /sortcapy/v1/settings': () => {
				throw { message: 'No settings.' };
			},
			'GET /sortcapy/v1/health': () => {
				attempts++;
				if ( attempts === 1 ) {
					throw { message: 'The site did not answer.' };
				}
				return health;
			},
		} );
		render( <App screen="settings" /> );

		expect(
			await screen.findByText( /The site did not answer\./ )
		).toBeVisible();
		await user.click( screen.getByRole( 'button', { name: 'Try again' } ) );
		expect( await screen.findByText( 'SortCapy 0.1.0' ) ).toBeVisible();
	} );

	it( 'turns the demo mode on at once, without the save bar', async () => {
		const user = userEvent.setup();
		const reload = vi.spyOn( page, 'reload' ).mockReturnValue();
		routeApi( {
			'GET /sortcapy/v1/settings': () => settings(),
			'POST /sortcapy/v1/settings': () => ( {
				...settings(),
				demo: true,
			} ),
			'GET /sortcapy/v1/health': () => health,
		} );
		render( <App screen="settings" /> );

		await user.click(
			await screen.findByRole( 'switch', { name: 'Show sample data' } )
		);
		expect( calls( 'POST', '/sortcapy/v1/settings' )[ 0 ]?.data ).toEqual( {
			demo: true,
		} );
		expect( reload ).toHaveBeenCalled();
		// Still usable when the user chose to stay on the page.
		const toggle = screen.getByRole( 'switch', {
			name: 'Show sample data',
		} );
		expect( toggle ).toBeChecked();
		expect( toggle ).toBeEnabled();
		expect( screen.queryByTestId( 'sortcapy-save-bar' ) ).toBeNull();
		reload.mockRestore();
	} );

	it( 'locks the demo switch while a key exists', async () => {
		routeApi( {
			'GET /sortcapy/v1/settings': () => ( {
				...settings( [ provider( 'openrouter', { key: savedKey } ) ] ),
				demo_available: false,
			} ),
			'GET /sortcapy/v1/health': () => health,
		} );
		render( <App screen="settings" /> );

		const card = await screen.findByTestId( 'sortcapy-demo-card' );
		expect(
			within( card ).getByRole( 'switch', { name: 'Show sample data' } )
		).toBeDisabled();
		expect(
			within( card ).getByText( /an API key is set/ )
		).toBeInTheDocument();
	} );
} );
