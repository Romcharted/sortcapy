import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type { NetworkSite, NetworkSitesResponse } from '@/api/network';
import { providerText } from '@/screens/NetworkScreen';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

function site( overrides: Partial< NetworkSite > = {} ): NetworkSite {
	return {
		id: 2,
		name: 'Shop',
		url: 'http://localhost:8890/shop/',
		admin_url:
			'http://localhost:8890/shop/wp-admin/admin.php?page=sortcapy',
		active: true,
		installed: true,
		provider: { id: 'openrouter', label: 'OpenRouter' },
		demo: false,
		has_key: true,
		network_key: false,
		key_source: 'database',
		cost_nanos: 0,
		sources: 3,
		decisions: 1250,
		to_review: 4,
		...overrides,
	};
}

function respond( sites: NetworkSite[], total = sites.length ) {
	const response: NetworkSitesResponse = { sites, total, days: 30 };
	mockedApiFetch.mockResolvedValue( response );
}

afterEach( () => {
	mockedApiFetch.mockReset();
} );

describe( 'NetworkScreen', () => {
	it( 'lists the sites with what each one uses and its counts', async () => {
		respond( [
			site(),
			site( {
				id: 3,
				name: 'Blog',
				url: 'http://localhost:8890/blog/',
				active: false,
				installed: false,
				provider: null,
			} ),
		] );

		render( <App screen="network" canManage={ false } /> );

		const table = await screen.findByRole( 'table', {
			name: 'Sites of the network',
		} );
		const rows = within( table ).getAllByRole( 'row' );
		expect( rows ).toHaveLength( 3 );
		const shop = rows[ 1 ] as HTMLElement;
		const blog = rows[ 2 ] as HTMLElement;
		expect( within( shop ).getByText( 'Shop' ) ).toBeInTheDocument();
		expect( within( shop ).getByText( 'Active' ) ).toBeInTheDocument();
		expect( within( shop ).getByText( '1,250' ) ).toBeInTheDocument();
		expect(
			within( shop ).getByRole( 'link', { name: /Open SortCapy/ } )
		).toHaveAttribute( 'href', site().admin_url );
		expect( within( blog ).getByText( 'Not active' ) ).toBeInTheDocument();
		expect(
			within( blog ).queryByRole( 'link', { name: /Open SortCapy/ } )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'columnheader', { name: 'Decisions (30 days)' } )
		).toBeInTheDocument();
		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/network/sites?page=1&per_page=50',
		} );
	} );

	it( 'never offers to change a site', async () => {
		respond( [ site() ] );

		render( <App screen="network" canManage={ false } /> );

		await screen.findByRole( 'table', { name: 'Sites of the network' } );
		expect(
			screen.queryByRole( 'checkbox', { name: /select/i } )
		).not.toBeInTheDocument();
		expect(
			screen
				.getAllByRole( 'button' )
				.map( ( button ) => button.textContent )
		).not.toContain( 'Save' );
	} );

	it( 'searches the sites by address', async () => {
		respond( [ site() ] );
		render( <App screen="network" canManage={ false } /> );
		await screen.findByRole( 'table', { name: 'Sites of the network' } );

		await userEvent.type(
			screen.getByRole( 'searchbox', { name: 'Search sites' } ),
			'shop'
		);
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Search sites' } )
		);

		await waitFor( () =>
			expect( mockedApiFetch ).toHaveBeenLastCalledWith( {
				path: '/sortcapy/v1/network/sites?page=1&per_page=50&search=shop',
			} )
		);
	} );

	it( 'shows what each site spent and opens the tab named in the address', async () => {
		respond( [ site( { cost_nanos: 12_340_000 } ) ] );
		window.history.replaceState( null, '', '?page=sortcapy-network' );

		render( <App screen="network" canManage={ false } /> );

		const table = await screen.findByRole( 'table', {
			name: 'Sites of the network',
		} );
		expect(
			within( table ).getByRole( 'columnheader', {
				name: 'Cost (30 days)',
			} )
		).toBeInTheDocument();
		expect( within( table ).getByText( '$0.0123' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'tab', { name: 'Sites', selected: true } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'tab', { name: 'Shared key' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'tab', { name: 'Existing content' } )
		).toBeInTheDocument();
	} );

	it( 'says when the sites cannot be loaded', async () => {
		mockedApiFetch.mockRejectedValue( {
			code: 'rest_forbidden',
			message:
				'Sorry, you are not allowed to view the SortCapy network overview.',
		} );

		render( <App screen="network" canManage={ false } /> );

		expect(
			await screen.findByText(
				'Sorry, you are not allowed to view the SortCapy network overview.'
			)
		).toBeInTheDocument();
	} );
} );

describe( 'providerText', () => {
	it( 'names the provider, the demo mode, a missing key or a network key', () => {
		expect( providerText( site() ) ).toBe( 'OpenRouter (own key)' );
		expect( providerText( site( { key_source: 'network' } ) ) ).toBe(
			'OpenRouter (network key)'
		);
		expect(
			providerText(
				site( {
					key_source: 'connector',
					has_key: false,
					provider: {
						id: 'wp_ai_client',
						label: 'WordPress AI connector',
					},
				} )
			)
		).toBe( 'WordPress AI connector' );
		expect( providerText( site( { demo: true } ) ) ).toBe( 'Demo mode' );
		expect( providerText( site( { has_key: false } ) ) ).toBe( 'No key' );
		expect( providerText( site( { network_key: true } ) ) ).toBe(
			'OpenRouter (key in wp-config.php)'
		);
		expect(
			providerText( site( { provider: null, installed: false } ) )
		).toBe( 'Set up on its first visit' );
		expect(
			providerText( site( { provider: null, active: false } ) )
		).toBe( '—' );
	} );
} );
