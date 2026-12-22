import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { App, type Screen } from '@/App';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

const pages: [ Screen, string ][] = [
	[ 'home', 'Overview' ],
	[ 'review', 'To review' ],
	[ 'sources', 'Integrations' ],
	[ 'catalog', 'Catalog' ],
	[ 'bulk', 'Existing content' ],
	[ 'quality', 'Accuracy' ],
	[ 'settings', 'Settings' ],
];

describe( 'Pages', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
	} );

	it.each( pages )(
		'%s keeps its title "%s" while it loads and offers to try again',
		async ( name, title ) => {
			mockedApiFetch.mockRejectedValue(
				new Error( 'The site is away.' )
			);
			render( <App screen={ name } /> );
			const heading = { level: 1, name: title };

			expect(
				screen.getByRole( 'heading', heading )
			).toBeInTheDocument();
			const error = await screen.findByTestId( 'sortcapy-load-error' );
			expect( error ).toHaveTextContent( 'The site is away.' );
			expect(
				screen.getByRole( 'heading', heading )
			).toBeInTheDocument();

			const before = mockedApiFetch.mock.calls.length;
			await userEvent.click(
				screen.getAllByRole( 'button', { name: 'Try again' } )[ 0 ]!
			);
			expect( mockedApiFetch.mock.calls.length ).toBeGreaterThan(
				before
			);
		}
	);
} );
