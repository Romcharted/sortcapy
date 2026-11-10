import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type {
	CatalogEntry,
	CatalogPermissions,
	CatalogResponse,
	InstalledPlugin,
} from '@/api/catalog';
import { matches, permissionNote } from '@/screens/CatalogScreen';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

const ALLOWED: CatalogPermissions = {
	can_install: true,
	can_activate: true,
	file_mods_allowed: true,
	multisite: false,
};

function entry( overrides: Partial< CatalogEntry > = {} ): CatalogEntry {
	return {
		slug: 'acme-forms-for-sortcapy',
		name: 'Acme Forms for SortCapy',
		description: 'Sorts Acme Forms entries.',
		author: 'Acme',
		sources: [ 'acme_forms' ],
		integrates_with: [
			{ name: 'Acme Forms', slug: 'acme-forms', state: 'active' },
		],
		min_api: '1.9',
		tags: [ 'forms' ],
		url: 'https://wordpress.org/plugins/acme-forms-for-sortcapy/',
		state: 'not_installed',
		plugin: '',
		api_ok: true,
		...overrides,
	};
}

function catalog(
	overrides: Partial< CatalogResponse > = {}
): CatalogResponse {
	return {
		entries: [],
		installed: [],
		built_in: 15,
		api_version: '1.9',
		permissions: ALLOWED,
		...overrides,
	};
}

/**
 * Answers GET /sortcapy/v1/catalog with the given responses in turn (the
 * last one repeats), and the core plugin routes with a plugin.
 *
 * @param responses Catalog responses.
 */
function respond( ...responses: CatalogResponse[] ) {
	let call = 0;
	mockedApiFetch.mockImplementation( ( options ) => {
		const path = String( options?.path ?? '' );
		if ( path.startsWith( '/wp/v2/plugins' ) ) {
			return Promise.resolve( {
				plugin: 'acme-forms-for-sortcapy/acme-forms-for-sortcapy',
				status: 'inactive',
				name: 'Acme Forms for SortCapy',
			} );
		}
		const response = responses[ Math.min( call, responses.length - 1 ) ];
		call++;
		return Promise.resolve( response );
	} );
}

afterEach( () => {
	mockedApiFetch.mockReset();
} );

describe( 'CatalogScreen', () => {
	it( 'says honestly that no source plugin is listed yet, and points to what works', async () => {
		respond( catalog() );

		render( <App screen="catalog" /> );

		const empty = await screen.findByTestId( 'sortcapy-catalog-empty' );
		expect(
			within( empty ).getByText( 'No source plugin is listed yet' )
		).toBeInTheDocument();
		expect(
			within( empty ).getByRole( 'link', {
				name: 'SortCapy comes with 15 sources: turn them on',
			} )
		).toHaveAttribute( 'href', 'admin.php?page=sortcapy-sources' );
		expect(
			within( empty ).getByRole( 'link', { name: /custom source/ } )
		).toHaveAttribute( 'href', 'admin.php?page=sortcapy-sources#custom' );
		const guide = within( empty ).getByTestId( 'sortcapy-catalog-guide' );
		expect( guide ).toHaveAttribute(
			'href',
			'https://github.com/Romcharted/sortcapy/blob/main/docs/sources.md'
		);
		expect( guide ).toHaveAttribute( 'target', '_blank' );
		expect( guide ).toHaveAttribute( 'rel', 'noopener noreferrer' );
		expect(
			within( empty ).getByTestId( 'sortcapy-catalog-submit' )
		).toHaveAttribute(
			'href',
			'https://github.com/Romcharted/sortcapy/issues/new?template=source-submission.yml'
		);
		expect(
			screen.queryByTestId( 'sortcapy-catalog-search' )
		).not.toBeInTheDocument();
		expect( mockedApiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'filters the entries as the user types', async () => {
		respond(
			catalog( {
				entries: [
					entry(),
					entry( {
						slug: 'shop-reviews-for-sortcapy',
						name: 'Shop reviews for SortCapy',
						description: 'Sorts reviews.',
						author: 'Shop Team',
						tags: [ 'reviews' ],
						integrates_with: [],
					} ),
				],
			} )
		);
		const user = userEvent.setup();

		render( <App screen="catalog" /> );

		const search = await screen.findByTestId( 'sortcapy-catalog-search' );
		expect( screen.getByText( '2 plugins' ) ).toBeInTheDocument();

		await user.type( search, 'acme' );
		expect( screen.getByText( '1 plugin' ) ).toBeInTheDocument();
		expect(
			screen.getByTestId(
				'sortcapy-catalog-entry-acme-forms-for-sortcapy'
			)
		).toBeInTheDocument();
		expect(
			screen.queryByTestId(
				'sortcapy-catalog-entry-shop-reviews-for-sortcapy'
			)
		).not.toBeInTheDocument();

		await user.clear( search );
		await user.type( search, 'nothing like this' );
		expect(
			screen.getByTestId( 'sortcapy-catalog-no-match' )
		).toBeInTheDocument();
	} );

	it( 'installs through WordPress, then activates on a second click', async () => {
		const installed = entry( {
			state: 'inactive',
			plugin: 'acme-forms-for-sortcapy/acme-forms-for-sortcapy',
		} );
		respond(
			catalog( { entries: [ entry() ] } ),
			catalog( { entries: [ installed ] } ),
			catalog( { entries: [ { ...installed, state: 'active' } ] } )
		);
		const user = userEvent.setup();

		render( <App screen="catalog" /> );

		await user.click(
			await screen.findByTestId( 'sortcapy-catalog-install' )
		);

		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/wp/v2/plugins',
			method: 'POST',
			data: { slug: 'acme-forms-for-sortcapy', status: 'inactive' },
		} );
		const card = await screen.findByTestId(
			'sortcapy-catalog-entry-acme-forms-for-sortcapy'
		);
		await waitFor( () =>
			expect( card ).toHaveAttribute( 'data-state', 'inactive' )
		);
		expect(
			screen.queryByTestId( 'sortcapy-catalog-install' )
		).not.toBeInTheDocument();
		expect(
			mockedApiFetch.mock.calls.some(
				( [ options ] ) =>
					options?.data &&
					'status' in options.data &&
					options.data.status === 'active'
			)
		).toBe( false );

		await user.click( screen.getByTestId( 'sortcapy-catalog-activate' ) );

		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/wp/v2/plugins/acme-forms-for-sortcapy/acme-forms-for-sortcapy',
			method: 'POST',
			data: { status: 'active' },
		} );
		await waitFor( () =>
			expect(
				screen.getByTestId(
					'sortcapy-catalog-entry-acme-forms-for-sortcapy'
				)
			).toHaveAttribute( 'data-state', 'active' )
		);
	} );

	it( 'shows the error WordPress returns', async () => {
		mockedApiFetch.mockImplementation( ( options ) =>
			String( options?.path ).startsWith( '/wp/v2/plugins' )
				? Promise.reject( {
						code: 'folder_exists',
						message: 'Destination folder already exists.',
					} )
				: Promise.resolve( catalog( { entries: [ entry() ] } ) )
		);
		const user = userEvent.setup();

		render( <App screen="catalog" /> );
		await user.click(
			await screen.findByTestId( 'sortcapy-catalog-install' )
		);

		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			'Destination folder already exists.'
		);
	} );

	it( 'explains why installation is not offered', async () => {
		respond(
			catalog( {
				entries: [ entry() ],
				permissions: {
					...ALLOWED,
					can_install: false,
					multisite: true,
				},
			} )
		);

		render( <App screen="catalog" /> );

		expect(
			await screen.findByTestId( 'sortcapy-catalog-permission' )
		).toHaveTextContent(
			'Only a network administrator can install plugins'
		);
		expect(
			screen.queryByTestId( 'sortcapy-catalog-install' )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: /View on WordPress.org/ } )
		).toHaveAttribute(
			'href',
			'https://wordpress.org/plugins/acme-forms-for-sortcapy/'
		);
	} );

	it( 'does not offer to install an entry that needs a newer Source API', async () => {
		respond(
			catalog( {
				entries: [ entry( { api_ok: false, min_api: '2.0' } ) ],
			} )
		);

		render( <App screen="catalog" /> );

		expect(
			await screen.findByTestId( 'sortcapy-catalog-api' )
		).toHaveTextContent( 'needs version 2.0' );
		expect(
			screen.getByTestId( 'sortcapy-catalog-install' )
		).toBeDisabled();
	} );

	it( 'lists installed source plugins with what they miss', async () => {
		const plugin: InstalledPlugin = {
			plugin: 'example-source-for-sortcapy/example-source-for-sortcapy',
			name: 'Example Source for SortCapy',
			version: '1.0.0',
			author: 'Romain Sonnet',
			state: 'active',
			listed: false,
			sources: [
				{
					id: 'example_guestbook',
					label: 'Guestbook (example)',
					available: false,
					missing: [
						{ plugin: 'Acme Forms', message: 'Needs Acme Forms.' },
					],
				},
			],
			rejected: [
				{
					id: 'example_guestbook:Other',
					reason: 'Another source already uses the identifier "example_guestbook".',
				},
			],
			dependencies: [
				{
					slug: 'acme-forms',
					name: 'acme-forms',
					state: 'not_installed',
				},
			],
		};
		respond( catalog( { installed: [ plugin ] } ) );

		render( <App screen="catalog" /> );

		const card = await screen.findByTestId(
			'sortcapy-installed-example-source-for-sortcapy'
		);
		expect(
			within( card ).getByText( 'Needs Acme Forms' )
		).toBeInTheDocument();
		expect(
			within( card ).getByTestId( 'sortcapy-installed-rejected' )
		).toHaveTextContent( 'already uses the identifier' );
		expect(
			within( card ).getByTestId( 'sortcapy-installed-dependencies' )
		).toHaveTextContent( 'acme-forms (not installed)' );
	} );
} );

describe( 'matches', () => {
	it( 'needs every word, in any field, whatever the case', () => {
		expect( matches( entry(), 'ACME forms' ) ).toBe( true );
		expect( matches( entry(), 'acme reviews' ) ).toBe( false );
		expect( matches( entry(), '  ' ) ).toBe( true );
	} );
} );

describe( 'permissionNote', () => {
	it( 'names the reason', () => {
		expect( permissionNote( ALLOWED ) ).toBeNull();
		expect(
			permissionNote( {
				...ALLOWED,
				can_install: false,
				file_mods_allowed: false,
			} )
		).toContain( 'DISALLOW_FILE_MODS' );
		expect(
			permissionNote( { ...ALLOWED, can_install: false } )
		).toContain( 'Your account cannot install plugins' );
	} );
} );
