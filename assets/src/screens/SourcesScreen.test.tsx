import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type { SourceInfo, SourcesResponse } from '@/api/sources';
import { slugify } from '@/screens/sources/CategoryEditor';
import { percent } from '@/screens/sources/percent';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

const outcomes = [
	{ id: 'approve', label: 'Approve' },
	{ id: 'hold', label: 'Hold for moderation' },
	{ id: 'spam', label: 'Mark as spam' },
	{ id: 'trash', label: 'Move to trash' },
];

const values: SourceInfo[ 'settings' ] = {
	auto_threshold: 0.85,
	review_floor: 0.6,
	options: {},
	categories: [
		{
			id: 'ham',
			label: 'Legitimate',
			description: 'A genuine comment.',
			action: 'approve',
		},
		{
			id: 'spam',
			label: 'Spam',
			description: 'Advertising.',
			action: 'spam',
		},
		{
			id: 'toxic',
			label: 'Aggressive',
			description: 'Insults.',
			action: 'hold',
		},
	],
};

function source( overrides: Partial< SourceInfo > = {} ): SourceInfo {
	return {
		id: 'comments',
		label: 'Comments',
		description: 'Sorts comments as they are posted.',
		available: true,
		missing: [],
		enabled: false,
		settings: values,
		defaults: values,
		outcomes,
		fields: [],
		category_fields: [],
		categories_editable: true,
		...overrides,
	};
}

function response( overrides: Partial< SourcesResponse > = {} ) {
	return {
		has_key: true,
		sources: [
			source(),
			source( {
				id: 'woocommerce_reviews',
				label: 'WooCommerce product reviews',
				available: false,
				missing: [
					{
						plugin: 'WooCommerce',
						message:
							'Requires WooCommerce. Install and activate it to use this source.',
					},
				],
			} ),
		],
		rejected: [],
		...overrides,
	};
}

type Call = { path?: string; method?: string; data?: unknown };

function serve( initial: SourcesResponse ) {
	const calls: Call[] = [];
	mockedApiFetch.mockImplementation( ( async ( options: Call ) => {
		calls.push( options );
		if ( ! options.method ) {
			return initial;
		}
		const id = options.path?.split( '/' )[ 4 ] ?? '';
		const current = initial.sources.find( ( item ) => item.id === id )!;
		if ( options.path?.endsWith( '/reset' ) ) {
			return { ...current, settings: current.defaults };
		}
		const data = options.data as Partial< SourceInfo > &
			Partial< SourceInfo[ 'settings' ] >;
		return {
			...current,
			enabled: data.enabled ?? current.enabled,
			settings: {
				auto_threshold:
					data.auto_threshold ?? current.settings.auto_threshold,
				review_floor:
					data.review_floor ?? current.settings.review_floor,
				categories: data.categories ?? current.settings.categories,
			},
		};
	} ) as unknown as typeof apiFetch );
	return calls;
}

describe( 'SourcesScreen', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
	} );

	it( 'lists the sources with their thresholds and categories', async () => {
		serve( response() );
		render( <App screen="sources" /> );

		const card = await screen.findByTestId( 'sortcapy-source-comments' );
		expect( within( card ).getByText( 'Comments' ) ).toBeInTheDocument();
		expect( within( card ).getByText( 'Off' ) ).toBeInTheDocument();
		expect( card ).toHaveTextContent( '85%' );
		expect( card ).toHaveTextContent( '60%' );
		expect(
			within( card ).getByText( 'Spam → Mark as spam' )
		).toBeInTheDocument();
		expect(
			within( card ).getByText( 'Aggressive → Hold for moderation' )
		).toBeInTheDocument();
		expect(
			screen.queryByTestId( 'sortcapy-sources-no-key' )
		).not.toBeInTheDocument();
	} );

	it( 'greys out a source whose plugin is missing and explains why', async () => {
		serve( response() );
		render( <App screen="sources" /> );

		const card = await screen.findByTestId(
			'sortcapy-source-woocommerce_reviews'
		);
		expect( card ).toHaveAttribute( 'data-available', 'no' );
		expect( within( card ).getByText( 'Unavailable' ) ).toBeInTheDocument();
		expect(
			within( card ).getByText( /Requires WooCommerce/ )
		).toBeInTheDocument();
		expect( within( card ).getByRole( 'switch' ) ).toBeDisabled();
		expect(
			within( card ).getByRole( 'button', { name: 'Configure' } )
		).toBeDisabled();
	} );

	it( 'turns a source on', async () => {
		const calls = serve( response() );
		const user = userEvent.setup();
		render( <App screen="sources" /> );

		const card = await screen.findByTestId( 'sortcapy-source-comments' );
		await user.click( within( card ).getByRole( 'switch' ) );

		await waitFor( () =>
			expect( within( card ).getByText( 'On' ) ).toBeInTheDocument()
		);
		expect( calls.at( -1 ) ).toMatchObject( {
			path: '/sortcapy/v1/sources/comments',
			method: 'POST',
			data: { enabled: true },
		} );
	} );

	it( 'warns that sources do nothing without a key', async () => {
		serve( response( { has_key: false } ) );
		render( <App screen="sources" /> );

		const alert = await screen.findByTestId( 'sortcapy-sources-no-key' );
		expect(
			within( alert ).getByRole( 'link', {
				name: 'Add a key in Settings',
			} )
		).toHaveAttribute( 'href', 'admin.php?page=sortcapy-settings' );
	} );

	it( 'lists rejected sources', async () => {
		serve(
			response( {
				rejected: [
					{
						id: 'future',
						reason: 'Future needs version 2 of the SortCapy source API.',
					},
				],
			} )
		);
		render( <App screen="sources" /> );

		expect(
			await screen.findByText( /needs version 2/ )
		).toBeInTheDocument();
	} );

	it( 'edits thresholds and adds a category in a dialog rendered in the portal container', async () => {
		const calls = serve( response() );
		const user = userEvent.setup();
		render( <App screen="sources" /> );

		const card = await screen.findByTestId( 'sortcapy-source-comments' );
		await user.click(
			within( card ).getByRole( 'button', { name: 'Configure' } )
		);

		const dialog = await screen.findByRole( 'dialog' );
		expect( dialog.closest( '[data-sortcapy-portal]' ) ).not.toBeNull();

		const auto = within( dialog ).getByLabelText(
			'Act automatically from (%)'
		);
		await user.clear( auto );
		await user.type( auto, '90' );

		await user.click(
			within( dialog ).getByRole( 'button', { name: 'Add a category' } )
		);
		const rows = within( dialog ).getAllByTestId( 'sortcapy-category' );
		const added = rows[ rows.length - 1 ]!;
		await user.type(
			within( added ).getByLabelText( 'Name' ),
			'Self-promotion'
		);
		await user.type(
			within( added ).getByLabelText( 'Description sent to the model' ),
			'The author promotes their own product.'
		);
		expect( added ).toHaveTextContent( 'Identifier: self_promotion' );

		await user.click(
			within( dialog ).getByRole( 'button', { name: 'Save' } )
		);

		await waitFor( () =>
			expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument()
		);
		expect( calls.at( -1 ) ).toMatchObject( {
			method: 'POST',
			data: {
				auto_threshold: 0.9,
				review_floor: 0.6,
			},
		} );
		const sent = ( calls.at( -1 )!.data as typeof values ).categories;
		expect( sent ).toHaveLength( 4 );
		expect( sent[ 3 ] ).toEqual( {
			id: 'self_promotion',
			label: 'Self-promotion',
			description: 'The author promotes their own product.',
			action: 'hold',
		} );
		expect(
			within( card ).getByText( 'Self-promotion → Hold for moderation' )
		).toBeInTheDocument();
	} );

	it( 'routes a form category to an address and a webhook', async () => {
		const formValues: SourceInfo[ 'settings' ] = {
			auto_threshold: 0.85,
			review_floor: 0.6,
			options: {},
			categories: [
				{
					id: 'quote',
					label: 'Quote request',
					description: 'Asks for a price.',
					action: 'deliver',
					options: {},
				},
				{
					id: 'spam',
					label: 'Spam',
					description: 'Advertising.',
					action: 'spam',
					options: {},
				},
			],
		};
		const calls = serve(
			response( {
				sources: [
					source( {
						id: 'cf7',
						label: 'Contact Form 7',
						settings: formValues,
						defaults: formValues,
						outcomes: [
							{ id: 'deliver', label: 'Deliver' },
							{ id: 'spam', label: 'Block as spam' },
						],
						category_fields: [
							{
								id: 'route_to',
								type: 'email',
								label: 'Send to',
								description: 'Addresses that receive it.',
								default: '',
								choices: [],
								depends_on: null,
								min: null,
								max: null,
							},
							{
								id: 'webhook',
								type: 'url',
								label: 'Webhook',
								description: 'Called after delivery.',
								default: '',
								choices: [],
								depends_on: null,
								min: null,
								max: null,
							},
						],
					} ),
				],
			} )
		);
		const user = userEvent.setup();
		render( <App screen="sources" /> );

		const card = await screen.findByTestId( 'sortcapy-source-cf7' );
		await user.click(
			within( card ).getByRole( 'button', { name: 'Configure' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		const quote =
			within( dialog ).getAllByTestId( 'sortcapy-category' )[ 0 ]!;
		await user.type(
			within( quote ).getByLabelText( 'Send to' ),
			'sales@example.org'
		);
		await user.type(
			within( quote ).getByLabelText( 'Webhook' ),
			'https://hooks.example.com/quote'
		);
		expect(
			within( quote ).getByLabelText( 'Send to' )
		).toHaveAccessibleDescription( 'Addresses that receive it.' );

		await user.click(
			within( dialog ).getByRole( 'button', { name: 'Save' } )
		);

		await waitFor( () => expect( calls.at( -1 )?.method ).toBe( 'POST' ) );
		const sent = ( calls.at( -1 )!.data as typeof formValues ).categories;
		expect( sent[ 0 ] ).toEqual( {
			id: 'quote',
			label: 'Quote request',
			description: 'Asks for a price.',
			action: 'deliver',
			options: {
				route_to: 'sales@example.org',
				webhook: 'https://hooks.example.com/quote',
			},
		} );
		expect( sent[ 1 ]!.options ).toEqual( {} );
	} );

	it( 'starts a new form category with the Source’s first action', async () => {
		serve(
			response( {
				sources: [
					source( {
						id: 'wpforms',
						outcomes: [
							{ id: 'deliver', label: 'Deliver' },
							{ id: 'spam', label: 'Block as spam' },
						],
					} ),
				],
			} )
		);
		const user = userEvent.setup();
		render( <App screen="sources" /> );

		const card = await screen.findByTestId( 'sortcapy-source-wpforms' );
		await user.click(
			within( card ).getByRole( 'button', { name: 'Configure' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		await user.click(
			within( dialog ).getByRole( 'button', { name: 'Add a category' } )
		);
		const rows = within( dialog ).getAllByTestId( 'sortcapy-category' );
		expect(
			within( rows[ rows.length - 1 ]! ).getByRole( 'combobox' )
		).toHaveTextContent( 'Deliver' );
	} );

	it( 'refuses a review threshold above the automatic one', async () => {
		serve( response() );
		const user = userEvent.setup();
		render( <App screen="sources" /> );

		const card = await screen.findByTestId( 'sortcapy-source-comments' );
		await user.click(
			within( card ).getByRole( 'button', { name: 'Configure' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		const floor = within( dialog ).getByLabelText(
			'Hold for review below (%)'
		);
		await user.clear( floor );
		await user.type( floor, '95' );

		expect( within( dialog ).getByRole( 'alert' ) ).toBeInTheDocument();
		expect(
			within( dialog ).getByRole( 'button', { name: 'Save' } )
		).toBeDisabled();
	} );

	it( 'keeps at least two categories', async () => {
		serve(
			response( {
				sources: [
					source( {
						settings: {
							...values,
							categories: values.categories.slice( 0, 2 ),
						},
					} ),
				],
			} )
		);
		const user = userEvent.setup();
		render( <App screen="sources" /> );

		await user.click(
			await screen.findByRole( 'button', { name: 'Configure' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		for ( const button of within( dialog ).getAllByRole( 'button', {
			name: /^Remove/,
		} ) ) {
			expect( button ).toBeDisabled();
		}
	} );

	it( 'restores the defaults', async () => {
		const calls = serve( response() );
		const user = userEvent.setup();
		render( <App screen="sources" /> );

		await user.click(
			within(
				await screen.findByTestId( 'sortcapy-source-comments' )
			).getByRole( 'button', { name: 'Configure' } )
		);
		await user.click(
			within( await screen.findByRole( 'dialog' ) ).getByRole( 'button', {
				name: 'Restore defaults',
			} )
		);

		await waitFor( () =>
			expect( calls.at( -1 )?.path ).toBe(
				'/sortcapy/v1/sources/comments/reset'
			)
		);
	} );
} );

describe( 'Source groups', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
		window.location.hash = '';
	} );

	it( 'lists contact forms first and the rest under More sources', async () => {
		serve(
			response( {
				sources: [
					source( { id: 'posts', label: 'Posts', group: 'more' } ),
					source( { id: 'comments', group: 'comments' } ),
					source( {
						id: 'cf7',
						label: 'Contact Form 7',
						group: 'forms',
					} ),
					source( { id: 'custom', label: 'A Source of a plugin' } ),
				],
			} )
		);
		render( <App screen="sources" /> );

		await screen.findByTestId( 'sortcapy-source-cf7' );
		expect(
			screen
				.getAllByRole( 'heading', { level: 2 } )
				.map( ( heading ) => heading.textContent )
		).toEqual( [
			'Contact forms',
			'Comments and reviews',
			'More sources',
			// Always there, with its "New custom source" button (lot 18 bis).
			'Custom sources',
		] );
		const more = screen.getByTestId( 'sortcapy-group-more' );
		expect(
			within( more ).getByTestId( 'sortcapy-source-posts' )
		).toBeInTheDocument();
		expect(
			within( more ).getByTestId( 'sortcapy-source-custom' )
		).toBeInTheDocument();
		expect(
			screen.queryByTestId( 'sortcapy-group-community' )
		).not.toBeInTheDocument();
	} );

	it( 'goes to the group named in the address once the sources are loaded', async () => {
		window.location.hash = '#comments';
		const scroll = vi.fn();
		Element.prototype.scrollIntoView = scroll;
		serve(
			response( {
				sources: [
					source( { id: 'cf7', label: 'CF7', group: 'forms' } ),
					source( { id: 'comments', group: 'comments' } ),
				],
			} )
		);
		render( <App screen="sources" /> );

		await waitFor( () => expect( scroll ).toHaveBeenCalled() );
		expect( scroll.mock.contexts[ 0 ] ).toBe(
			screen.getByTestId( 'sortcapy-group-comments' )
		);
		expect(
			screen.getByRole( 'heading', { name: 'Comments and reviews' } )
		).toHaveFocus();
	} );
} );

describe( 'helpers', () => {
	it( 'formats confidences and identifiers', () => {
		expect( percent( 0.85 ) ).toBe( '85%' );
		expect( percent( 0.6 ) ).toBe( '60%' );
		expect( slugify( 'Publicité déguisée !' ) ).toBe(
			'publicite_deguisee'
		);
		expect( slugify( 'x'.repeat( 40 ) ) ).toHaveLength( 32 );
	} );
} );
