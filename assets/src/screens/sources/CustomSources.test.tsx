import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent, { type UserEvent } from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type { SourceInfo, SourcesResponse } from '@/api/sources';
import { customId } from './CustomSourceDialog';
import { snippets } from './SendItemsDialog';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

const values: SourceInfo[ 'settings' ] = {
	auto_threshold: 0.85,
	review_floor: 0.6,
	options: { webhook: '', text_max: 4000, hourly_cap: 500 },
	categories: [
		{
			id: 'important',
			label: 'Important',
			description: 'The text needs the attention of the site owner.',
			action: 'accept',
			options: { notify_to: '' },
		},
		{
			id: 'other',
			label: 'Other',
			description: 'Any other text.',
			action: 'accept',
			options: { notify_to: '' },
		},
	],
	flags: [],
};

function custom(
	id: string,
	name: string,
	overrides: Partial< SourceInfo > = {}
): SourceInfo {
	return {
		id,
		label: name,
		description: '',
		group: 'custom',
		available: true,
		missing: [],
		enabled: false,
		settings: values,
		defaults: values,
		outcomes: [
			{ id: 'accept', label: 'Accept' },
			{ id: 'reject', label: 'Reject' },
			{ id: 'review', label: 'Ask a human' },
		],
		fields: [
			{
				id: 'webhook',
				type: 'url',
				label: 'Webhook',
				description: 'Called after every decision.',
				default: '',
				choices: [],
				depends_on: null,
				min: null,
				max: null,
			},
		],
		category_fields: [
			{
				id: 'notify_to',
				type: 'email',
				label: 'Send to',
				description: 'Addresses.',
				default: '',
				choices: [],
				depends_on: null,
				min: null,
				max: null,
			},
		],
		categories_editable: true,
		flag_actions: [
			{ id: 'email', label: 'Send an e-mail' },
			{ id: 'webhook', label: 'Call the webhook' },
		],
		flag_fields: [],
		flag_examples: [],
		max_flags: 10,
		custom: {
			instructions: 'Sort this support ticket.',
			items_url: `http://localhost:8888/wp-json/sortcapy/v1/sources/${ id }/items`,
			ability: 'sortcapy/submit',
		},
		...overrides,
	};
}

type Call = {
	path?: string;
	method?: string;
	data?: Record< string, unknown >;
};

function serve( initial: SourcesResponse ) {
	const calls: Call[] = [];
	mockedApiFetch.mockImplementation( ( async ( options: Call ) => {
		if ( options.path === '/sortcapy/v1/catalog' ) {
			throw new Error( 'Not needed here.' );
		}
		if ( options.path?.startsWith( '/sortcapy/v1/stats' ) ) {
			return { sources: [] };
		}
		calls.push( options );
		if ( ! options.method ) {
			return initial;
		}
		if ( options.path === '/sortcapy/v1/custom-sources' ) {
			return custom(
				customId( String( options.data?.name ) ),
				String( options.data?.name ),
				{
					custom: {
						instructions: String( options.data?.instructions ),
						items_url: '',
						ability: 'sortcapy/submit',
					},
				}
			);
		}
		const id = options.path?.split( '/' )[ 4 ] ?? '';
		const current = initial.sources.find( ( item ) => item.id === id )!;
		if ( options.method === 'DELETE' ) {
			return { deleted: true, id };
		}
		if ( options.path?.startsWith( '/sortcapy/v1/custom-sources/' ) ) {
			return {
				...current,
				label: String( options.data?.name ?? current.label ),
			};
		}
		return {
			...current,
			enabled: ( options.data?.enabled as boolean ) ?? current.enabled,
		};
	} ) as unknown as typeof apiFetch );
	return calls;
}

/**
 * Opens the "⋯" menu of a card and chooses an action.
 *
 * @param user   User.
 * @param name   Name of the integration.
 * @param action Action.
 */
async function choose( user: UserEvent, name: string, action: string ) {
	await user.click(
		await screen.findByRole( 'button', {
			name: `More actions: ${ name }`,
		} )
	);
	await user.click( await screen.findByRole( 'menuitem', { name: action } ) );
}

describe( 'Custom integrations', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
		window.history.replaceState( null, '', '/?page=sortcapy-sources' );
	} );

	it( 'creates one from the Add menu, then opens its page', async () => {
		const calls = serve( { has_key: true, sources: [], rejected: [] } );
		const user = userEvent.setup();
		render( <App screen="sources" /> );

		await user.click( await screen.findByTestId( 'sortcapy-add' ) );
		await user.click(
			await screen.findByRole( 'menuitem', {
				name: /^Custom integration/,
			} )
		);

		const dialog = await screen.findByTestId(
			'sortcapy-custom-source-dialog'
		);
		const create = within( dialog ).getByRole( 'button', {
			name: 'Create and configure',
		} );
		expect( create ).toBeDisabled();
		await user.type(
			within( dialog ).getByLabelText( 'Name' ),
			'Support tickets'
		);
		expect(
			within( dialog ).getByTestId( 'sortcapy-custom-id' )
		).toHaveTextContent( 'custom_support_tickets' );
		await user.type(
			within( dialog ).getByLabelText( 'What should SortCapy decide?' ),
			'Sort this support ticket.'
		);
		await user.click( create );

		await waitFor( () =>
			expect( calls.at( -1 ) ).toMatchObject( {
				path: '/sortcapy/v1/custom-sources',
				method: 'POST',
				data: {
					name: 'Support tickets',
					description: '',
					instructions: 'Sort this support ticket.',
				},
			} )
		);
		expect(
			await screen.findByRole( 'heading', {
				level: 1,
				name: 'Support tickets',
			} )
		).toBeInTheDocument();
		expect( window.location.search ).toContain(
			'source=custom_support_tickets'
		);
		// The webhook is a setting of the integration, typed as an address.
		await user.click( screen.getByRole( 'tab', { name: 'Advanced' } ) );
		expect( screen.getByLabelText( 'Webhook' ) ).toHaveAttribute(
			'type',
			'url'
		);
	} );

	it( 'opens the form when the address asks for it', async () => {
		window.history.replaceState(
			null,
			'',
			'/?page=sortcapy-sources&add=custom'
		);
		serve( { has_key: true, sources: [], rejected: [] } );
		const user = userEvent.setup();
		render( <App screen="sources" /> );
		await screen.findByTestId( 'sortcapy-custom-source-dialog' );
		await user.keyboard( '{Escape}' );
		await waitFor( () =>
			expect( window.location.search ).toBe( '?page=sortcapy-sources' )
		);
	} );

	it( 'renames and deletes one', async () => {
		const calls = serve( {
			has_key: true,
			sources: [ custom( 'custom_tickets', 'Tickets' ) ],
			rejected: [],
		} );
		const user = userEvent.setup();
		render( <App screen="sources" /> );

		const card = await screen.findByTestId(
			'sortcapy-source-custom_tickets'
		);
		expect( card ).toHaveTextContent( 'Custom' );

		await choose( user, 'Tickets', 'Edit the name and instructions' );
		const dialog = await screen.findByTestId(
			'sortcapy-custom-source-dialog'
		);
		expect(
			within( dialog ).getByTestId( 'sortcapy-custom-id' )
		).toHaveTextContent( 'it never changes' );
		const name = within( dialog ).getByLabelText( 'Name' );
		await user.clear( name );
		await user.type( name, 'Help desk' );
		await user.click(
			within( dialog ).getByRole( 'button', { name: 'Save' } )
		);
		await waitFor( () =>
			expect(
				within( card ).getByText( 'Help desk' )
			).toBeInTheDocument()
		);
		expect( calls.at( -1 ) ).toMatchObject( {
			path: '/sortcapy/v1/custom-sources/custom_tickets',
			method: 'POST',
		} );

		await choose( user, 'Help desk', 'Delete' );
		const confirm = await screen.findByTestId(
			'sortcapy-delete-custom-source-dialog'
		);
		expect( confirm ).toHaveTextContent( 'This cannot be undone.' );
		await user.click(
			within( confirm ).getByRole( 'button', {
				name: 'Delete the integration',
			} )
		);
		await waitFor( () =>
			expect(
				screen.queryByTestId( 'sortcapy-source-custom_tickets' )
			).not.toBeInTheDocument()
		);
		expect( calls.at( -1 ) ).toMatchObject( {
			path: '/sortcapy/v1/custom-sources/custom_tickets',
			method: 'DELETE',
		} );
	} );

	it( 'deletes one from its own page, back to the list', async () => {
		window.history.replaceState(
			null,
			'',
			'/?page=sortcapy-sources&source=custom_tickets'
		);
		serve( {
			has_key: true,
			sources: [ custom( 'custom_tickets', 'Tickets' ) ],
			rejected: [],
		} );
		const user = userEvent.setup();
		render( <App screen="sources" /> );
		await choose( user, 'Tickets', 'Delete' );
		await user.click(
			await screen.findByRole( 'button', {
				name: 'Delete the integration',
			} )
		);
		expect(
			await screen.findByRole( 'heading', {
				level: 1,
				name: 'Integrations',
			} )
		).toBeInTheDocument();
		expect(
			screen.queryByTestId( 'sortcapy-source-custom_tickets' )
		).toBeNull();
	} );

	it( 'shows how to send items, from a tool, REST and PHP', async () => {
		serve( {
			has_key: true,
			sources: [ custom( 'custom_tickets', 'Tickets' ) ],
			rejected: [],
		} );
		const user = userEvent.setup();
		render( <App screen="sources" /> );

		await choose( user, 'Tickets', 'How to send items' );
		const dialog = await screen.findByTestId(
			'sortcapy-send-items-dialog'
		);
		expect(
			within( dialog ).getByTestId( 'sortcapy-snippet-ability-url' )
		).toHaveTextContent(
			'http://localhost:8888/wp-json/wp-abilities/v1/abilities/sortcapy/submit/run'
		);
		expect(
			within( dialog ).getByTestId( 'sortcapy-snippet-ability' )
		).toHaveTextContent( '"source": "custom_tickets"' );
		await user.click(
			within( dialog ).getByRole( 'tab', { name: 'REST API' } )
		);
		expect(
			within( dialog ).getByTestId( 'sortcapy-snippet-rest' )
		).toHaveTextContent(
			'http://localhost:8888/wp-json/sortcapy/v1/sources/custom_tickets/items'
		);
		await user.click(
			within( dialog ).getByRole( 'tab', { name: 'PHP' } )
		);
		expect(
			within( dialog ).getByTestId( 'sortcapy-snippet-php' )
		).toHaveTextContent( "'custom_tickets'" );
		expect(
			within( dialog ).getByRole( 'link', {
				name: 'Create an application password',
			} )
		).toHaveAttribute(
			'href',
			'profile.php#application-passwords-section'
		);
	} );
} );

describe( 'Custom integration helpers', () => {
	it( 'makes the identifier the server makes', () => {
		expect( customId( 'Support tickets' ) ).toBe(
			'custom_support_tickets'
		);
		expect( customId( 'Demandes à traiter !' ) ).toBe(
			'custom_demandes_a_traiter'
		);
		expect( customId( '!!!' ) ).toBe( 'custom_source' );
		expect( customId( 'a'.repeat( 40 ) ) ).toBe(
			'custom_' + 'a'.repeat( 25 )
		);
	} );

	it( 'builds the ability address with or without pretty permalinks', () => {
		const plain = custom( 'custom_x', 'X', {
			custom: {
				instructions: 'Sort.',
				items_url:
					'http://example.com/?rest_route=/sortcapy/v1/sources/custom_x/items',
				ability: 'sortcapy/submit',
			},
		} );
		expect( snippets( plain ).abilityUrl ).toBe(
			'http://example.com/?rest_route=/wp-abilities/v1/abilities/sortcapy/submit/run'
		);
		expect( snippets( plain ).ability ).toContain( '"source": "custom_x"' );
	} );
} );
