import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type { SourceField, SourceInfo, SourcesResponse } from '@/api/sources';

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
							'Requires WooCommerce. Install and activate it to use this integration.',
					},
				],
			} ),
		],
		rejected: [],
		...overrides,
	};
}

type Call = { path?: string; method?: string; data?: unknown };

/** What the page reads besides the integrations. */
const OTHERS: Record< string, unknown > = {
	'/sortcapy/v1/catalog': {
		entries: [],
		installed: [],
		built_in: 15,
		api_version: '1.9',
		permissions: {
			can_install: true,
			can_activate: true,
			file_mods_allowed: true,
			multisite: false,
		},
	},
	'/sortcapy/v1/stats': {
		sources: [ { id: 'comments', decisions: 1320 } ],
		by_category: [
			{ source: 'comments', category: 'spam', decisions: 40, auto: 34 },
			{ source: 'comments', category: 'ham', decisions: 900, auto: 900 },
		],
	},
};

/**
 * Answers every route; returns the requests that change something.
 *
 * @param initial Answer of GET /sources.
 */
function serve( initial: SourcesResponse ) {
	const writes: Call[] = [];
	mockedApiFetch.mockImplementation( ( async ( options: Call ) => {
		const path = options.path?.split( '?' )[ 0 ] ?? '';
		if ( ! options.method ) {
			return OTHERS[ path ] ?? initial;
		}
		writes.push( options );
		const id = path.split( '/' )[ 4 ] ?? '';
		const current = initial.sources.find( ( item ) => item.id === id )!;
		if ( path.endsWith( '/reset' ) ) {
			return { ...current, settings: current.defaults };
		}
		const { enabled, ...settings } = options.data as Partial< SourceInfo > &
			Partial< SourceInfo[ 'settings' ] >;
		return {
			...current,
			enabled: enabled ?? current.enabled,
			settings: { ...current.settings, ...settings },
		};
	} ) as unknown as typeof apiFetch );
	return writes;
}

/**
 * Opens the page at an address.
 *
 * @param query What follows `page=sortcapy-sources`.
 * @param demo  Whether the demo mode is on.
 */
function visit( query = '', demo = false ) {
	window.history.replaceState(
		null,
		'',
		`/wp-admin/admin.php?page=sortcapy-sources${ query }`
	);
	const user = userEvent.setup();
	render(
		<div id="sortcapy-root">
			<App screen="sources" demo={ demo } />
		</div>
	);
	return user;
}

const several = () =>
	response( {
		sources: [
			source( {
				id: 'wpforms',
				label: 'WPForms',
				group: 'forms',
				available: false,
				missing: [ { plugin: 'WPForms', message: 'Needs WPForms.' } ],
			} ),
			source( { id: 'cf7', label: 'Contact Form 7', group: 'forms' } ),
			source( { id: 'comments', group: 'comments', enabled: true } ),
			source( { id: 'acme', label: 'Évaluations Acme' } ),
		],
	} );

const listed = () =>
	screen
		.queryAllByTestId( /^sortcapy-source-/ )
		.map( ( item ) =>
			item
				.getAttribute( 'data-testid' )!
				.replace( 'sortcapy-source-', '' )
		);

beforeEach( () => {
	mockedApiFetch.mockReset();
	window.localStorage.clear();
} );

afterEach( () => {
	window.history.replaceState( null, '', '/' );
} );

describe( 'The list of integrations', () => {
	it( 'shows what sorts first, with one fact each, and folds the missing plugins', async () => {
		serve( several() );
		const user = visit();

		await screen.findByTestId( 'sortcapy-source-comments' );
		expect( listed() ).toEqual( [ 'comments', 'cf7', 'acme' ] );
		const card = screen.getByTestId( 'sortcapy-source-comments' );
		await waitFor( () =>
			expect( card ).toHaveTextContent(
				'1,320 sorted, 34 blocked in 30 days'
			)
		);
		expect( screen.getByTestId( 'sortcapy-source-cf7' ) ).toHaveTextContent(
			'Off, ready to turn on'
		);
		expect(
			screen.queryByTestId( 'sortcapy-sources-no-key' )
		).not.toBeInTheDocument();

		await user.click( screen.getByRole( 'button', { name: 'Show them' } ) );
		expect( listed() ).toEqual( [ 'wpforms' ] );
		expect( window.location.search ).toContain( 'status=missing' );
		const missing = screen.getByTestId( 'sortcapy-source-wpforms' );
		expect( missing ).toHaveTextContent( 'Not installed: WPForms' );
		expect( within( missing ).queryByRole( 'switch' ) ).toBeNull();
		expect(
			within( missing ).getByRole( 'link', { name: 'Install WPForms' } )
		).toHaveAttribute(
			'href',
			'plugin-install.php?tab=search&type=term&s=WPForms'
		);
	} );

	it( 'still lists them when the numbers cannot be loaded', async () => {
		serve( several() );
		const answer = mockedApiFetch.getMockImplementation()!;
		mockedApiFetch.mockImplementation( ( options ) =>
			options?.path?.startsWith( '/sortcapy/v1/stats' )
				? Promise.reject( new Error( 'Away.' ) )
				: answer( options )
		);
		visit();

		expect(
			await screen.findByTestId( 'sortcapy-source-comments' )
		).toBeInTheDocument();
		expect( screen.queryByText( /Away/ ) ).not.toBeInTheDocument();
	} );

	it( 'searches whatever the accents, missing plugins included', async () => {
		serve( several() );
		const user = visit();
		const search = await screen.findByTestId(
			'sortcapy-integrations-search'
		);

		await user.type( search, 'evaluations' );
		expect( listed() ).toEqual( [ 'acme' ] );
		expect( window.location.search ).toContain( 'search=evaluations' );

		await user.clear( search );
		await user.type( search, 'wpforms' );
		expect( listed() ).toEqual( [ 'wpforms' ] );

		await user.clear( search );
		await user.type( search, 'nothing like this' );
		await user.click(
			within(
				screen.getByTestId( 'sortcapy-integrations-empty' )
			).getByRole( 'button', { name: 'Clear the filters' } )
		);
		expect( listed() ).toEqual( [ 'comments', 'cf7', 'acme' ] );
		expect( window.location.search ).toBe( '?page=sortcapy-sources' );
	} );

	it( 'opens on the filters of the address, or on the kind of an anchor', async () => {
		serve( several() );
		visit( '&status=off&kind=forms' );
		await screen.findByTestId( 'sortcapy-source-cf7' );
		expect( listed() ).toEqual( [ 'cf7' ] );
		expect( screen.getByRole( 'radio', { name: 'Off' } ) ).toBeChecked();
	} );

	it( 'reads the anchors the setup assistant links to', async () => {
		serve( several() );
		const user = visit( '#comments' );
		await screen.findByTestId( 'sortcapy-source-comments' );
		expect( listed() ).toEqual( [ 'comments' ] );
		expect( window.location.hash ).toBe( '#comments' );

		await user.type(
			screen.getByTestId( 'sortcapy-integrations-search' ),
			'c'
		);
		expect( window.location.hash ).toBe( '' );
		expect( window.location.search ).toContain( 'kind=comments' );
	} );

	it( 'keeps the view chosen for the next visit', async () => {
		serve( several() );
		const user = visit();
		const list = await screen.findByRole( 'list', {
			name: 'Integrations',
		} );
		expect( list ).toHaveAttribute( 'data-view', 'grid' );

		await user.click( screen.getByRole( 'radio', { name: 'List' } ) );
		expect( list ).toHaveAttribute( 'data-view', 'list' );
		expect(
			window.localStorage.getItem( 'sortcapy-integrations-view' )
		).toBe( 'list' );
	} );

	it( 'turns one on without moving it', async () => {
		const writes = serve( several() );
		const user = visit( '&status=off' );
		const card = await screen.findByTestId( 'sortcapy-source-cf7' );
		await user.click(
			within( card ).getByRole( 'switch', {
				name: 'Sort new items: Contact Form 7',
			} )
		);

		await waitFor( () =>
			expect( card ).toHaveAttribute( 'data-status', 'on' )
		);
		expect( writes ).toEqual( [
			{
				path: '/sortcapy/v1/sources/cf7',
				method: 'POST',
				data: { enabled: true },
			},
		] );
		expect( listed() ).toEqual( [ 'cf7', 'acme' ] );
	} );

	it( 'says why one could not be turned on, on its card', async () => {
		serve( several() );
		const answer = mockedApiFetch.getMockImplementation()!;
		mockedApiFetch.mockImplementation( ( options ) =>
			options?.method
				? Promise.reject( { message: 'Read-only site.' } )
				: answer( options )
		);
		const user = visit();
		const card = await screen.findByTestId( 'sortcapy-source-cf7' );
		await user.click( within( card ).getByRole( 'switch' ) );
		expect( await within( card ).findByRole( 'alert' ) ).toHaveTextContent(
			'Read-only site.'
		);
		expect( within( card ).getByRole( 'switch' ) ).not.toBeChecked();
	} );

	it( 'warns that integrations do nothing without a key', async () => {
		serve( response( { has_key: false } ) );
		visit();
		expect(
			within(
				await screen.findByTestId( 'sortcapy-sources-no-key' )
			).getByRole( 'link', { name: 'Add a key in Settings' } )
		).toHaveAttribute( 'href', 'admin.php?page=sortcapy-settings' );
	} );

	it( 'leaves the missing key to the banner in demo mode', async () => {
		serve( response( { has_key: false } ) );
		visit( '', true );
		await screen.findByTestId( 'sortcapy-source-comments' );
		expect(
			screen.queryByTestId( 'sortcapy-sources-no-key' )
		).not.toBeInTheDocument();
	} );

	it( 'lists the ones that could not be loaded', async () => {
		serve(
			response( {
				rejected: [
					{ id: 'future', reason: 'Future needs version 2.' },
				],
			} )
		);
		visit();
		expect(
			await screen.findByText( /needs version 2/ )
		).toBeInTheDocument();
	} );
} );

describe( 'The page of an integration', () => {
	it( 'opens from the list, and gives the focus back on return', async () => {
		serve( several() );
		const user = visit( '&kind=comments' );
		await user.click(
			await screen.findByRole( 'link', { name: 'Configure Comments' } )
		);

		const title = screen.getByRole( 'heading', {
			level: 1,
			name: 'Comments',
		} );
		expect( title ).toHaveFocus();
		expect( window.location.search ).toBe(
			'?page=sortcapy-sources&kind=comments&source=comments'
		);
		expect( document.title ).toContain( 'Comments' );

		await user.click(
			screen.getByRole( 'link', { name: 'All integrations' } )
		);
		expect(
			screen.getByRole( 'link', { name: 'Configure Comments' } )
		).toHaveFocus();
		expect( window.location.search ).toBe(
			'?page=sortcapy-sources&kind=comments'
		);
	} );

	it( 'opens the tab named in the address, and keeps it there', async () => {
		serve( several() );
		const user = visit( '&source=comments&tab=sensitivity' );
		expect(
			await screen.findByRole( 'tab', { name: 'Sensitivity' } )
		).toHaveAttribute( 'aria-selected', 'true' );
		// No label for this one.
		expect( screen.queryByRole( 'tab', { name: 'Labels' } ) ).toBeNull();

		await user.click( screen.getByRole( 'tab', { name: 'Advanced' } ) );
		expect( window.location.search ).toContain( 'tab=advanced' );
	} );

	it( 'shows no setting when its plugin is missing', async () => {
		serve( several() );
		visit( '&source=wpforms' );
		expect(
			await screen.findByTestId( 'sortcapy-integration-missing' )
		).toHaveTextContent( 'Needs WPForms.' );
		expect( screen.queryByRole( 'tab' ) ).toBeNull();
		expect( screen.queryByRole( 'switch' ) ).toBeNull();
	} );

	it( 'says when the address names an unknown one', async () => {
		serve( several() );
		const user = visit( '&source=gone' );
		expect(
			await screen.findByTestId( 'sortcapy-integration-unknown' )
		).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'link', { name: 'All integrations' } )
		);
		expect( listed() ).toHaveLength( 3 );
	} );

	it( 'turns it on at once, and leaves the changes to save alone', async () => {
		const writes = serve( several() );
		const user = visit( '&source=cf7&tab=sensitivity' );
		await user.click(
			await screen.findByRole( 'radio', { name: 'Careful' } )
		);
		await user.click(
			screen.getByRole( 'switch', { name: 'Sort new items' } )
		);
		await waitFor( () =>
			expect(
				screen.getByRole( 'switch', { name: 'Sort new items' } )
			).toBeChecked()
		);
		expect( writes ).toHaveLength( 1 );
		expect( writes[ 0 ]!.data ).toEqual( { enabled: true } );
		expect( screen.getByTestId( 'sortcapy-save-bar' ) ).toHaveTextContent(
			'1 unsaved change'
		);
	} );

	it( 'adds a category on the side and saves the four tabs together', async () => {
		const writes = serve( several() );
		const user = visit( '&source=comments' );
		await user.click(
			await screen.findByRole( 'button', { name: 'Add a category' } )
		);

		const panel = await screen.findByRole( 'dialog' );
		expect( panel.closest( '[data-sortcapy-portal]' ) ).not.toBeNull();
		await user.type(
			within( panel ).getByLabelText( 'Name' ),
			'Self-promotion'
		);
		expect( panel ).toHaveTextContent( 'Identifier: self_promotion' );
		expect( panel ).toHaveTextContent( 'Write the sentence' );
		await user.type(
			within( panel ).getByLabelText( 'What belongs in it' ),
			'The author promotes their own product.'
		);
		await user.click(
			within( panel ).getByRole( 'button', { name: 'Done' } )
		);

		await user.click( screen.getByRole( 'tab', { name: 'Sensitivity' } ) );
		await user.click( screen.getByRole( 'radio', { name: 'Careful' } ) );
		expect( screen.getByTestId( 'sortcapy-save-bar' ) ).toHaveTextContent(
			'2 unsaved changes'
		);
		await user.click( screen.getByRole( 'button', { name: 'Save' } ) );

		expect(
			await screen.findByText( 'Changes saved' )
		).toBeInTheDocument();
		expect( screen.queryByTestId( 'sortcapy-save-bar' ) ).toBeNull();
		expect( writes[ 0 ] ).toMatchObject( {
			path: '/sortcapy/v1/sources/comments',
			method: 'POST',
			data: { auto_threshold: 0.95, review_floor: 0.7 },
		} );
		const sent = ( writes[ 0 ]!.data as typeof values ).categories;
		expect( sent ).toHaveLength( 4 );
		expect( sent[ 3 ] ).toEqual( {
			id: 'self_promotion',
			label: 'Self-promotion',
			description: 'The author promotes their own product.',
			action: 'hold',
		} );
	} );

	it( 'drops a new category closed without a word', async () => {
		serve( several() );
		const user = visit( '&source=comments' );
		const add = await screen.findByRole( 'button', {
			name: 'Add a category',
		} );
		await user.click( add );
		await screen.findByRole( 'dialog' );
		await user.keyboard( '{Escape}' );
		await waitFor( () =>
			expect( screen.queryByRole( 'dialog' ) ).toBeNull()
		);
		expect( screen.queryByTestId( 'sortcapy-save-bar' ) ).toBeNull();
		expect( add ).toHaveFocus();
	} );

	it( 'refuses to save an incomplete category, and leads to it', async () => {
		serve( several() );
		const user = visit( '&source=comments' );
		await user.click(
			await screen.findByRole( 'button', { name: 'Edit Spam' } )
		);
		await user.clear( screen.getByLabelText( 'What belongs in it' ) );
		await user.keyboard( '{Escape}' );
		await user.click( screen.getByRole( 'tab', { name: 'Sensitivity' } ) );

		expect( screen.getByRole( 'button', { name: 'Save' } ) ).toBeDisabled();
		await user.click( screen.getByRole( 'button', { name: 'Show it' } ) );
		expect(
			screen.getByRole( 'tab', { name: 'Categories' } )
		).toHaveAttribute( 'aria-selected', 'true' );
		expect(
			screen.getByText( 'Write the sentence the model reads.' )
		).toBeInTheDocument();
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
		const user = visit( '&source=comments' );
		await user.click(
			await screen.findByRole( 'button', { name: 'Edit Spam' } )
		);
		expect(
			screen.getByRole( 'button', { name: 'Remove' } )
		).toBeDisabled();
	} );

	it( 'shows the message of the server next to Save, and keeps the changes', async () => {
		serve( several() );
		const answer = mockedApiFetch.getMockImplementation()!;
		mockedApiFetch.mockImplementation( ( options ) =>
			options?.method
				? Promise.reject( { message: 'Not a valid address.' } )
				: answer( options )
		);
		const user = visit( '&source=comments&tab=sensitivity' );
		await user.click(
			await screen.findByRole( 'radio', { name: 'Autonomous' } )
		);
		await user.click( screen.getByRole( 'button', { name: 'Save' } ) );
		const bar = screen.getByTestId( 'sortcapy-save-bar' );
		expect( await within( bar ).findByRole( 'alert' ) ).toHaveTextContent(
			'Not a valid address.'
		);
		expect(
			screen.getByRole( 'radio', { name: 'Autonomous' } )
		).toBeChecked();
	} );

	it( 'asks before unsaved changes are lost', async () => {
		serve( several() );
		const user = visit( '&source=comments&tab=sensitivity' );
		await user.click(
			await screen.findByRole( 'radio', { name: 'Careful' } )
		);
		const back = screen.getByRole( 'link', { name: 'All integrations' } );
		await user.click( back );
		await user.click(
			await screen.findByRole( 'button', { name: 'Keep editing' } )
		);
		expect(
			screen.getByRole( 'radio', { name: 'Careful' } )
		).toBeChecked();

		await user.click( back );
		await user.click(
			await screen.findByRole( 'button', { name: 'Discard changes' } )
		);
		expect( listed() ).toHaveLength( 3 );
	} );

	it( 'asks on the Back button of the browser too', async () => {
		serve( several() );
		const user = visit();
		await user.click(
			await screen.findByRole( 'link', { name: 'Configure Comments' } )
		);
		await user.click( screen.getByRole( 'tab', { name: 'Sensitivity' } ) );
		await user.click( screen.getByRole( 'radio', { name: 'Careful' } ) );

		act( () => window.history.back() );
		const discard = await screen.findByRole( 'button', {
			name: 'Discard changes',
		} );
		expect( window.location.search ).toContain( 'source=comments' );
		await user.click( discard );
		await screen.findByTestId( 'sortcapy-source-comments' );
		expect( window.location.search ).toBe( '?page=sortcapy-sources' );
	} );

	it( 'gives up the changes with Discard', async () => {
		serve( several() );
		const user = visit( '&source=comments&tab=sensitivity' );
		await user.click(
			await screen.findByRole( 'radio', { name: 'Careful' } )
		);
		await user.click( screen.getByRole( 'button', { name: 'Discard' } ) );
		expect(
			screen.getByRole( 'radio', { name: 'Balanced' } )
		).toBeChecked();
		expect( screen.queryByTestId( 'sortcapy-save-bar' ) ).toBeNull();
	} );

	it( 'restores the defaults after a confirmation', async () => {
		const writes = serve( several() );
		const user = visit( '&source=comments&tab=advanced' );
		await user.click(
			await screen.findByRole( 'button', {
				name: 'Restore the defaults',
			} )
		);
		expect( writes ).toHaveLength( 0 );
		await user.click(
			within( await screen.findByTestId( 'sortcapy-reset' ) ).getByRole(
				'button',
				{ name: 'Restore the defaults' }
			)
		);
		await waitFor( () =>
			expect( writes[ 0 ]?.path ).toBe(
				'/sortcapy/v1/sources/comments/reset'
			)
		);
	} );
} );

describe( 'A form integration', () => {
	const field = ( overrides: Partial< SourceField > ): SourceField => ( {
		id: 'forms',
		type: 'multiselect',
		label: 'Forms',
		description: 'The others are left alone.',
		default: [ 'all' ],
		choices: [],
		depends_on: null,
		min: null,
		max: null,
		...overrides,
	} );
	const forms = () => {
		const settings: SourceInfo[ 'settings' ] = {
			auto_threshold: 0.85,
			review_floor: 0.6,
			options: { forms: [ 'all' ] },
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
		return response( {
			sources: [
				source( {
					id: 'cf7',
					label: 'Contact Form 7',
					group: 'forms',
					settings,
					defaults: settings,
					outcomes: [
						{ id: 'deliver', label: 'Deliver' },
						{ id: 'spam', label: 'Block as spam' },
					],
					fields: [
						field( {
							choices: [
								{ value: 'all', label: 'All forms' },
								{ value: '4', label: 'Contact' },
								{ value: '9', label: 'Quote' },
							],
						} ),
					],
					category_fields: [
						field( {
							id: 'route_to',
							type: 'email',
							label: 'Send to',
							description: 'Addresses that receive it.',
							default: '',
						} ),
						field( {
							id: 'webhook',
							type: 'url',
							label: 'Webhook',
							description: 'Called after delivery.',
							default: '',
						} ),
					],
				} ),
			],
		} );
	};

	it( 'routes a category to an address and a webhook', async () => {
		const writes = serve( forms() );
		const user = visit( '&source=cf7' );
		await user.click(
			await screen.findByRole( 'button', { name: 'Edit Quote request' } )
		);
		await user.type(
			screen.getByLabelText( 'Send to' ),
			'sales@example.org'
		);
		await user.type(
			screen.getByLabelText( 'Webhook' ),
			'https://hooks.example.com/quote'
		);
		expect(
			screen.getByLabelText( 'Send to' )
		).toHaveAccessibleDescription( 'Addresses that receive it.' );
		await user.keyboard( '{Escape}' );

		expect(
			await screen.findByRole( 'cell', { name: 'sales@example.org' } )
		).toBeInTheDocument();
		expect( screen.getByTestId( 'sortcapy-save-bar' ) ).toHaveTextContent(
			'1 unsaved change'
		);
		await user.click( screen.getByRole( 'button', { name: 'Save' } ) );
		await waitFor( () => expect( writes ).toHaveLength( 1 ) );
		const sent = ( writes[ 0 ]!.data as typeof values ).categories;
		expect( sent[ 0 ]!.options ).toEqual( {
			route_to: 'sales@example.org',
			webhook: 'https://hooks.example.com/quote',
		} );
		expect( sent[ 1 ]!.options ).toEqual( {} );
	} );

	it( 'starts a new category with the first action', async () => {
		serve( forms() );
		const user = visit( '&source=cf7' );
		await user.click(
			await screen.findByRole( 'button', { name: 'Add a category' } )
		);
		expect(
			within( await screen.findByRole( 'dialog' ) ).getByRole(
				'combobox'
			)
		).toHaveTextContent( 'Deliver' );
	} );

	it( 'says which forms are sorted, and needs at least one', async () => {
		const writes = serve( forms() );
		const user = visit( '&source=cf7' );
		expect(
			await screen.findByText( /All its forms are sorted/ )
		).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'button', { name: 'Choose the forms' } )
		);
		await user.click(
			screen.getByRole( 'radio', { name: 'Only these:' } )
		);
		expect( screen.getByRole( 'button', { name: 'Save' } ) ).toBeDisabled();

		await user.click( screen.getByRole( 'checkbox', { name: 'Quote' } ) );
		expect( screen.getByText( /1 form is sorted/ ) ).toBeInTheDocument();
		await user.click( screen.getByRole( 'button', { name: 'Save' } ) );
		await waitFor( () =>
			expect( writes[ 0 ]?.data ).toMatchObject( {
				options: { forms: [ '9' ] },
			} )
		);
	} );
} );
