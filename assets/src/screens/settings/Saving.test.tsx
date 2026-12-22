import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { App } from '@/App';
import type { DigestSettings } from '@/api/digest';
import { sectionOfField } from '@/screens/settings/sections';
import { calls, routeApi, type Call } from '@/test/api';
import { provider, savedKey, settings } from '@/test/settings';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const SETTINGS = '/sortcapy/v1/settings';
const DIGEST = '/sortcapy/v1/digest';

const digest: DigestSettings = {
	enabled: true,
	day: 1,
	hour: 8,
	recipients: [ 1 ],
	candidates: [ { id: 1, name: 'Ada', current: true } ],
	max: 10,
	demo: false,
	next: null,
	next_label: null,
	last: null,
};

/**
 * Opens the page of a connected site.
 *
 * @param end      What follows the page in the address.
 * @param handlers Answers that differ.
 */
function openPage(
	end = '',
	handlers: Record< string, ( call: Call ) => unknown > = {}
) {
	window.history.replaceState(
		null,
		'',
		`/wp-admin/admin.php?page=sortcapy-settings${ end }`
	);
	const saved = settings( [ provider( 'openrouter', { key: savedKey } ) ] );
	routeApi( {
		[ `GET ${ SETTINGS }` ]: () => saved,
		[ `POST ${ SETTINGS }` ]: ( call ) =>
			Object.assign( saved, { ...saved, ...call.data } ) && { ...saved },
		[ `GET ${ DIGEST }` ]: () => digest,
		[ `POST ${ DIGEST }` ]: ( call ) => ( { ...digest, ...call.data } ),
		'GET /sortcapy/v1/health': () => {
			throw new Error( 'No health in this test.' );
		},
		...handlers,
	} );
	return render( <App screen="settings" /> );
}

const section = ( name: RegExp ) =>
	within(
		screen.getByRole( 'navigation', { name: 'Settings sections' } )
	).getByRole( 'link', { name } );
const bar = () => screen.queryByTestId( 'sortcapy-save-bar' );
const button = ( name: string ) => screen.getByRole( 'button', { name } );

/** Changes one setting of the e-mail section, once it is open. */
async function changeDay() {
	await userEvent.click( await screen.findByLabelText( 'Day' ) );
	await userEvent.click( screen.getByRole( 'option', { name: 'Friday' } ) );
}

/** Changes one setting of the data section, once it is open. */
async function changeErase() {
	await userEvent.click(
		await screen.findByRole( 'switch', {
			name: /Delete all SortCapy data/,
		} )
	);
}

beforeEach( () => {
	vi.mocked( apiFetch ).mockReset();
} );

describe( 'Sections', () => {
	it( 'shows one section at a time and keeps it in the address', async () => {
		openPage();

		expect( section( /Connection/ ) ).toHaveAttribute(
			'aria-current',
			'page'
		);
		await screen.findByTestId( 'sortcapy-connection-status' );
		await userEvent.click( section( /Data and privacy/ ) );

		expect(
			await screen.findByRole( 'heading', { name: 'Data and privacy' } )
		).toBeVisible();
		expect(
			screen.getByTestId( 'sortcapy-connection-status' )
		).not.toBeVisible();
		expect( section( /Data and privacy/ ) ).toHaveAttribute(
			'aria-current',
			'page'
		);
		expect( window.location.search ).toBe(
			'?page=sortcapy-settings&section=data'
		);
	} );

	it( 'opens the section of the address, and loads nothing of the others', async () => {
		openPage( '&section=data' );

		expect( await screen.findByLabelText( 'History' ) ).toBeVisible();
		expect( calls( 'GET', DIGEST ) ).toHaveLength( 0 );
	} );

	it( 'opens the connection for a section that does not exist', async () => {
		openPage( '&section=billing' );

		expect(
			await screen.findByTestId( 'sortcapy-connection-status' )
		).toBeVisible();
	} );

	it( 'opens the right section for a link to a field of the former page', async () => {
		openPage( '#sortcapy-digest-enabled' );

		expect(
			await screen.findByRole( 'switch', {
				name: 'Send the weekly summary',
			} )
		).toBeVisible();
	} );

	it( 'opens the closed options that hold the field of a link', async () => {
		openPage( '#sortcapy-shadow-enabled' );

		expect(
			await screen.findByRole( 'switch', {
				name: 'Compare with a shadow model',
			} )
		).toBeVisible();
	} );

	it( 'knows the section of each field', () => {
		expect( sectionOfField( 'sortcapy-digest-day' ) ).toBe( 'email' );
		expect( sectionOfField( 'sortcapy-raw_days' ) ).toBe( 'data' );
		expect( sectionOfField( 'sortcapy-erase' ) ).toBe( 'data' );
		expect( sectionOfField( 'sortcapy-demo' ) ).toBe( 'system' );
		expect( sectionOfField( 'sortcapy-api-key' ) ).toBe( 'connection' );
		expect( sectionOfField( 'wpbody' ) ).toBeNull();
	} );
} );

describe( 'Save bar', () => {
	it( 'appears with the first change and goes away when it is undone', async () => {
		openPage( '&section=data' );

		await screen.findByLabelText( 'History' );
		expect( bar() ).toBeNull();
		await changeErase();
		expect( bar() ).toHaveTextContent( '1 unsaved change' );
		await changeErase();
		expect( bar() ).toBeNull();
	} );

	it( 'keeps the changes of every section and saves each through its route', async () => {
		openPage( '&section=data' );

		await changeErase();
		await userEvent.click( section( /Weekly e-mail/ ) );
		await changeDay();
		expect( bar() ).toHaveTextContent( '2 unsaved changes' );
		expect( bar() ).toHaveTextContent( 'Weekly e-mail, Data and privacy' );
		expect( section( /Data and privacy/ ) ).toHaveAccessibleName(
			/unsaved changes/
		);
		expect( section( /System/ ) ).not.toHaveAccessibleName(
			/unsaved changes/
		);

		await userEvent.click( button( 'Save' ) );
		expect( await screen.findByText( 'Settings saved.' ) ).toBeVisible();
		expect( calls( 'POST', DIGEST )[ 0 ]?.data ).toEqual( {
			enabled: true,
			day: 5,
			recipients: [ 1 ],
		} );
		expect( calls( 'POST', SETTINGS )[ 0 ]?.data ).toEqual( {
			retention: { raw_days: 15, decision_days: 90, feedback_days: 0 },
			erase_on_uninstall: false,
		} );
		await waitFor( () => expect( bar() ).toBeNull() );
		// The bar took the focused button away.
		await waitFor( () =>
			expect(
				screen.getByRole( 'heading', { name: 'Weekly e-mail' } )
			).toHaveFocus()
		);
	} );

	it( 'says which part was saved and which was not, and keeps the latter', async () => {
		openPage( '&section=data', {
			[ `POST ${ DIGEST }` ]: () => {
				throw { message: 'The day could not be stored.' };
			},
		} );

		await changeErase();
		await userEvent.click( section( /Weekly e-mail/ ) );
		await changeDay();
		await userEvent.click( button( 'Save' ) );

		const error = await screen.findByTestId( 'sortcapy-save-error' );
		expect( error ).toHaveTextContent( 'Not saved: Weekly e-mail' );
		expect( error ).toHaveTextContent( 'The day could not be stored.' );
		expect( error ).toHaveTextContent( 'Saved: Data and privacy' );
		expect( bar() ).toHaveTextContent( '1 unsaved change' );
		expect( screen.getByLabelText( 'Day' ) ).toHaveTextContent( 'Friday' );
		expect( screen.queryByText( 'Settings saved.' ) ).toBeNull();
		expect( button( 'Save' ) ).toHaveFocus();
	} );

	it( 'does not save a value that is wrong, and leads to it', async () => {
		openPage( '&section=email' );

		await userEvent.click(
			await screen.findByRole( 'checkbox', { name: 'Ada (you)' } )
		);
		await userEvent.click( section( /Data and privacy/ ) );
		expect( bar() ).toHaveTextContent(
			'Weekly e-mail: choose at least one person.'
		);
		expect( button( 'Save' ) ).toBeDisabled();

		await userEvent.click( button( 'Show it' ) );
		expect(
			screen.getByText( 'Choose at least one person.' )
		).toBeVisible();
	} );

	it( 'asks before it discards the changes', async () => {
		openPage( '&section=data' );

		await changeErase();
		await userEvent.click( button( 'Discard' ) );
		await userEvent.click(
			await screen.findByRole( 'button', { name: 'Keep editing' } )
		);
		expect( bar() ).not.toBeNull();

		await userEvent.click( button( 'Discard' ) );
		await userEvent.click(
			await screen.findByRole( 'button', { name: 'Discard changes' } )
		);
		await waitFor( () => expect( bar() ).toBeNull() );
		expect(
			screen.getByRole( 'switch', { name: /Delete all SortCapy data/ } )
		).toBeChecked();
		expect( calls( 'POST', SETTINGS ) ).toHaveLength( 0 );
	} );

	it( 'asks before the page is left with unsaved changes only', async () => {
		const leave = () => {
			const event = new Event( 'beforeunload', { cancelable: true } );
			window.dispatchEvent( event );
			return event.defaultPrevented;
		};
		openPage( '&section=data' );

		await screen.findByLabelText( 'History' );
		expect( leave() ).toBe( false );
		await changeErase();
		expect( leave() ).toBe( true );
	} );
} );
