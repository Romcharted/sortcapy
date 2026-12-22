import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { DigestPreview, DigestSettings } from '@/api/digest';
import {
	digestChanges,
	digestForm,
	lastSendText,
	WeeklySummaryCard,
} from '@/screens/settings/WeeklySummaryCard';

import { renderInPage } from '@/test/page';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const mockedApiFetch = vi.mocked( apiFetch );

function digest( changes: Partial< DigestSettings > = {} ): DigestSettings {
	return {
		enabled: false,
		day: 1,
		hour: 8,
		recipients: [],
		candidates: [
			{ id: 1, name: 'Ada', current: true },
			{ id: 2, name: 'Grace', current: false },
		],
		max: 10,
		demo: false,
		next: null,
		next_label: null,
		last: null,
		...changes,
	};
}

const PREVIEW: DigestPreview = {
	subject: '[Shop] SortCapy, your week: 12 spam stopped, 3 to review',
	preheader: '40 decisions from November 9 – November 15, 2026.',
	html: '<!DOCTYPE html><html><body><p>Your week with SortCapy</p><script>parent.hacked=1</script></body></html>',
	text: 'Your week with SortCapy\nSpam stopped: 12\n',
	sample: false,
};

/**
 * Answers the REST calls of the card.
 *
 * @param settings Saved setting.
 * @param test     Answer of the test send.
 */
function routes(
	settings: DigestSettings,
	test: () => Promise< unknown > = () =>
		Promise.resolve( { sent: true, to: 'ada@example.org' } )
) {
	mockedApiFetch.mockImplementation( ( options ) => {
		const {
			path = '',
			method = 'GET',
			data,
		} = options as {
			path?: string;
			method?: string;
			data?: Partial< DigestSettings >;
		};
		if ( path === '/sortcapy/v1/digest' && method === 'GET' ) {
			return Promise.resolve( settings );
		}
		if ( path === '/sortcapy/v1/digest' && method === 'POST' ) {
			return Promise.resolve( {
				...settings,
				...data,
				next: '2026-11-23T07:00:00+00:00',
				next_label: 'November 23, 2026 8:00 am',
			} );
		}
		if ( path === '/sortcapy/v1/digest/preview' ) {
			return Promise.resolve( PREVIEW );
		}
		if ( path === '/sortcapy/v1/digest/test' ) {
			return test();
		}
		return Promise.reject(
			new Error( `Unexpected ${ method } ${ path }` )
		);
	} );
}

describe( 'helpers', () => {
	it( 'counts the changes, whatever the order of the recipients', () => {
		const saved = digest( { enabled: true, recipients: [ 1, 2 ] } );
		const form = digestForm( saved );
		expect( digestChanges( form, saved ) ).toBe( 0 );
		expect(
			digestChanges( { ...form, recipients: [ 2, 1 ] }, saved )
		).toBe( 0 );
		expect( digestChanges( { ...form, day: 3 }, saved ) ).toBe( 1 );
		expect(
			digestChanges(
				{ enabled: false, day: 3, recipients: [ 1 ] },
				saved
			)
		).toBe( 3 );
	} );

	it( 'describes the last send', () => {
		const sent = {
			week: '2026-11-09',
			sent_at: '2026-11-16T07:00:05+00:00',
			sent_label: 'November 16, 2026 8:00 am',
			sent: 2,
			failed: 0,
			skipped: '',
		};
		expect( lastSendText( digest( { last: sent } ) ) ).toBe(
			'Last sent November 16, 2026 8:00 am to 2 people.'
		);
		expect(
			lastSendText( digest( { last: { ...sent, sent: 1, failed: 1 } } ) )
		).toContain( '1 e-mail could not be sent' );
		expect(
			lastSendText( digest( { last: { ...sent, skipped: 'demo' } } ) )
		).toBe( 'No summary is sent while SortCapy is in demo mode.' );
		expect(
			lastSendText( digest( { last: { ...sent, skipped: 'sending' } } ) )
		).toBeNull();
	} );
} );

describe( 'WeeklySummaryCard', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
	} );

	it( 'turns the summary on with yourself, then saves the day and the people', async () => {
		const user = userEvent.setup();
		routes( digest() );
		renderInPage( <WeeklySummaryCard />, 'email' );

		const toggle = await screen.findByRole( 'switch', {
			name: 'Send the weekly summary',
		} );
		expect(
			screen.queryByRole( 'button', { name: 'Save' } )
		).not.toBeInTheDocument();

		await user.click( toggle );
		expect(
			screen.getByRole( 'checkbox', { name: 'Ada (you)' } )
		).toBeChecked();
		expect(
			screen.getByRole( 'checkbox', { name: 'Grace' } )
		).not.toBeChecked();

		await user.click( screen.getByRole( 'checkbox', { name: 'Grace' } ) );
		await user.click( screen.getByRole( 'button', { name: 'Save' } ) );

		await waitFor( () =>
			expect( mockedApiFetch ).toHaveBeenCalledWith( {
				path: '/sortcapy/v1/digest',
				method: 'POST',
				data: { enabled: true, day: 1, recipients: [ 1, 2 ] },
			} )
		);
		expect( await screen.findByText( 'Settings saved.' ) ).toBeVisible();
		expect(
			screen.getByText(
				'Next summary: November 23, 2026 8:00 am (site time).'
			)
		).toBeVisible();
	} );

	it( 'needs someone on the list while it is on', async () => {
		const user = userEvent.setup();
		routes( digest( { enabled: true, recipients: [ 1 ] } ) );
		renderInPage( <WeeklySummaryCard />, 'email' );

		await user.click(
			await screen.findByRole( 'checkbox', { name: 'Ada (you)' } )
		);
		expect(
			screen.getByText( 'Choose at least one person.' )
		).toBeVisible();
		expect( screen.getByRole( 'button', { name: 'Save' } ) ).toBeDisabled();
		expect( screen.getByTestId( 'sortcapy-save-bar' ) ).toHaveTextContent(
			'Weekly e-mail: choose at least one person.'
		);
	} );

	it( 'previews the e-mail in a sandboxed frame, and its plain text', async () => {
		const user = userEvent.setup();
		routes( digest() );
		renderInPage( <WeeklySummaryCard />, 'email' );

		await user.click(
			await screen.findByRole( 'button', { name: 'Preview' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		expect( dialog ).toHaveTextContent( PREVIEW.subject );

		const frame = screen.getByTitle( 'Preview of the weekly summary' );
		// No script runs in it, and it cannot reach the admin.
		expect( frame ).toHaveAttribute( 'sandbox', '' );
		expect( frame ).toHaveAttribute( 'srcdoc', PREVIEW.html );
		expect(
			( window as unknown as { hacked?: number } ).hacked
		).toBeUndefined();

		const textButton = screen.getByRole( 'button', { name: 'Plain text' } );
		await user.click( textButton );
		expect( textButton ).toHaveAttribute( 'aria-pressed', 'true' );
		expect(
			screen.getByTestId( 'sortcapy-digest-text' )
		).toHaveTextContent( 'Spam stopped: 12' );
	} );

	it( 'sends a test to me, and says when the limit is reached', async () => {
		const user = userEvent.setup();
		let calls = 0;
		routes( digest(), () => {
			calls++;
			return calls === 1
				? Promise.resolve( { sent: true, to: 'ada@example.org' } )
				: Promise.reject( {
						code: 'sortcapy_digest_test_limit',
						message:
							'You can send 5 test e-mails an hour. Try again later.',
					} );
		} );
		renderInPage( <WeeklySummaryCard />, 'email' );

		const send = await screen.findByRole( 'button', {
			name: 'Send me a test',
		} );
		await user.click( send );
		expect(
			await screen.findByText( 'Test e-mail sent to ada@example.org.' )
		).toBeVisible();

		await user.click( send );
		expect(
			await screen.findByText(
				'You can send 5 test e-mails an hour. Try again later.'
			)
		).toBeVisible();
	} );

	it( 'sends no test in demo mode, and says why', async () => {
		routes( digest( { demo: true } ) );
		renderInPage( <WeeklySummaryCard />, 'email' );

		const send = await screen.findByRole( 'button', {
			name: 'Send me a test',
		} );
		expect( send ).toBeDisabled();
		expect( send ).toHaveAccessibleDescription(
			'No e-mail is sent in demo mode.'
		);
	} );

	it( 'shows why the setting could not load', async () => {
		mockedApiFetch.mockRejectedValue( {
			message: 'Sorry, you are not allowed to manage SortCapy.',
		} );
		renderInPage( <WeeklySummaryCard />, 'email' );

		expect(
			await screen.findByText(
				'Sorry, you are not allowed to manage SortCapy.'
			)
		).toBeVisible();
	} );
} );
