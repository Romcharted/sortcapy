import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type { Health } from '@/api/health';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const health: Health = {
	plugin_version: '0.1.0',
	api_version: '1',
	wordpress_version: '7.1.4',
	php_version: '8.3.6',
	requirements: { wordpress: '6.9', php: '8.1' },
	action_scheduler: {
		ready: true,
		version: '4.2.0',
		source: 'SortCapy',
		copies: 2,
	},
};

const mockedApiFetch = vi.mocked( apiFetch );

describe( 'WelcomeScreen', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
	} );

	it( 'shows the ready card, the version and the status table', async () => {
		mockedApiFetch.mockResolvedValue( health );
		render( <App /> );

		expect(
			screen.getByRole( 'heading', { level: 1, name: 'SortCapy' } )
		).toBeInTheDocument();
		expect( screen.getByText( 'SortCapy is ready' ) ).toBeInTheDocument();
		expect(
			await screen.findByText( 'Version 0.1.0' )
		).toBeInTheDocument();
		expect( screen.getByText( 'Requirements met' ) ).toBeInTheDocument();
		expect(
			screen.getByText( 'Action Scheduler ready' )
		).toBeInTheDocument();
		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: '/sortcapy/v1/health',
		} );

		const table = screen.getByRole( 'table', { name: 'System status' } );
		const wordpressRow = within( table )
			.getByText( 'WordPress version' )
			.closest( 'tr' )!;
		expect(
			within( wordpressRow ).getByText( '7.1.4' )
		).toBeInTheDocument();
		expect( within( wordpressRow ).getByText( 'OK' ) ).toBeInTheDocument();
		expect(
			within( table ).getByText( 'Ready (4.2.0)' )
		).toBeInTheDocument();
	} );

	it( 'flags unmet requirements', async () => {
		mockedApiFetch.mockResolvedValue( {
			...health,
			wordpress_version: '6.8.2',
			action_scheduler: { ...health.action_scheduler, ready: false },
		} );
		render( <App /> );

		expect(
			await screen.findByText( 'Requirements not met' )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Action Scheduler not ready' )
		).toBeInTheDocument();
		expect( screen.getAllByText( 'Error' ) ).toHaveLength( 2 );
	} );

	it( 'shows the error when the status cannot be loaded', async () => {
		mockedApiFetch.mockRejectedValue( {
			code: 'rest_forbidden',
			message: 'Sorry, you are not allowed to view the SortCapy status.',
		} );
		render( <App /> );

		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			'Status unavailable: Sorry, you are not allowed to view the SortCapy status.'
		);
	} );

	it( 'opens the demo dialog inside the app container', async () => {
		const user = userEvent.setup();
		mockedApiFetch.mockResolvedValue( health );
		const { container } = render( <App /> );

		await user.click(
			screen.getByRole( 'button', { name: 'Open demo dialog' } )
		);

		const dialog = screen.getByRole( 'dialog', {
			name: 'Dialogs stay styled',
		} );
		expect( container ).toContainElement( dialog );
		expect( dialog.closest( '[data-sortcapy-portal]' ) ).not.toBeNull();

		await user.click( screen.getByRole( 'button', { name: 'Got it' } ) );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );
} );
