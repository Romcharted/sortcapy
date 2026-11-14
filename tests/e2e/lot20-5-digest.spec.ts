/**
 * Lot 20.5: the weekly summary e-mail. Turned on in SortCapy > Settings,
 * previewed, sent as a test to the dev mailbox (tools/wp-env/
 * sortcapy-dev-mailbox.php keeps every e-mail of the test site) and left with
 * the signed unsubscribe link.
 *
 * Only fake keys and decisions written by WP-CLI: no request leaves the test
 * site. Set SORTCAPY_SCREENSHOTS_DIR=docs/screenshots/lot-20-5 to save the
 * screenshots.
 */
import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';
import type { Locator, Page } from '@playwright/test';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshot, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-2021';
const BASE_URL = process.env.WP_BASE_URL ?? 'http://localhost:8889';

interface DigestResponse {
	enabled: boolean;
	day: number;
	recipients: number[];
	next: string | null;
}

interface PreviewResponse {
	subject: string;
	html: string;
	text: string;
}

interface Mail {
	to: string[];
	subject: string;
	message: string;
	html: boolean;
	alt: string;
	embeds: Record< string, string >;
}

test.use( screenshotOptions );

/**
 * Runs WP-CLI on the test site (see comments.spec.ts).
 *
 * @param args WP-CLI arguments.
 */
function wpCli( ...args: string[] ): string {
	return execFileSync(
		process.execPath,
		[
			resolve( 'node_modules/@wordpress/env/bin/wp-env' ),
			'--config=.wp-env.test.json',
			'run',
			'cli',
			'wp',
			...args,
		],
		{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] }
	);
}

/**
 * Saves a screenshot of one element when SORTCAPY_SCREENSHOTS_DIR is set.
 *
 * @param locator Element.
 * @param name    File name, without extension.
 */
async function elementShot( locator: Locator, name: string ) {
	const dir = process.env.SORTCAPY_SCREENSHOTS_DIR;
	if ( dir ) {
		await locator.screenshot( { path: `${ dir }/${ name }.png` } );
	}
}

/**
 * The e-mails of the dev mailbox, newest first.
 */
function mailbox(): Mail[] {
	const json = wpCli(
		'option',
		'get',
		'sortcapy_dev_mailbox',
		'--format=json'
	).trim();
	return json === '' ? [] : ( JSON.parse( json ) as Mail[] );
}

/**
 * Starts from a site with a key, the summary off, an empty mailbox and a
 * known last week (the one a Tuesday send covers): 9 spam stopped, 2 held, 3 items waiting (two held, one
 * failed call). The test site's decisions are emptied first.
 *
 * @param requestUtils REST helper.
 */
async function reset( requestUtils: RequestUtils ) {
	await requestUtils.rest( {
		method: 'POST',
		path: '/sortcapy/v1/settings',
		data: { provider: 'openrouter', api_key: VALID_KEY },
	} );
	wpCli(
		'eval',
		[
			'global $wpdb;',
			'delete_option( "sortcapy_digest" ); delete_option( "sortcapy_digest_last" ); delete_option( "sortcapy_dev_mailbox" ); delete_option( "sortcapy_api_down_until" );',
			'delete_transient( "sortcapy_digest_tests_1" );',
			// Known figures: no decision, check or stored day left by other specs.
			'$wpdb->query( "DELETE FROM {$wpdb->prefix}sortcapy_decisions" ); $wpdb->query( "DELETE FROM {$wpdb->prefix}sortcapy_feedback" ); $wpdb->query( "DELETE FROM {$wpdb->prefix}sortcapy_stats_daily" );',
			'delete_option( \\SortCapy\\Stats\\DailyRollup::OPTION );',
			// The week a Tuesday send covers: the day the tests choose.
			'$first = ( new \\SortCapy\\Digest\\Schedule( wp_timezone(), 2 ) )->last_week( time() );',
			'$rows = array( array( "auto", "spam" ), array( "auto", "spam" ), array( "auto", "spam" ), array( "auto", "spam" ), array( "auto", "spam" ), array( "auto", "spam" ), array( "auto", "spam" ), array( "auto", "spam" ), array( "auto", "spam" ), array( "auto", "ham" ), array( "auto", "ham" ), array( "suggested", "spam" ), array( "pending_review", "spam" ), array( "pending_review", "ham" ), array( "error", null ) );',
			'foreach ( $rows as $i => $row ) {',
			'  $wpdb->insert( $wpdb->prefix . "sortcapy_decisions", array( "source" => "comments", "object_type" => "comment", "object_id" => 900000 + $i, "context" => "realtime", "prompt_version" => "e2e-digest", "label" => $row[1], "confidence" => null === $row[1] ? null : 0.93, "provider" => "openrouter", "model" => "typesafe/jev-1.14", "cost_nanos" => null === $row[1] ? 0 : 21000, "latency_ms" => 420, "status" => $row[0], "error_code" => null === $row[1] ? "network" : null, "created_at" => gmdate( "Y-m-d H:i:s", strtotime( $first . " 12:00:00 UTC" ) + ( $i % 7 ) * DAY_IN_SECONDS ) ) );',
			'}',
		].join( ' ' )
	);
}

async function openCard( page: Page ): Promise< Locator > {
	const card = page.getByTestId( 'sortcapy-weekly-summary' );
	await expect(
		card.getByRole( 'switch', { name: 'Send the weekly summary' } )
	).toBeVisible();
	await card.scrollIntoViewIfNeeded();
	return card;
}

test.describe( 'Weekly summary e-mail (lot 20.5)', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await reset( requestUtils );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await reset( requestUtils );
		wpCli(
			'eval',
			'global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}sortcapy_decisions WHERE prompt_version = \'e2e-digest\'" );'
		);
	} );

	test( 'turn it on, preview it and receive a test in the mailbox', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const card = await openCard( page );

		// Off by default; turning it on puts me on the list.
		const toggle = card.getByRole( 'switch', {
			name: 'Send the weekly summary',
		} );
		await expect( toggle ).not.toBeChecked();
		await toggle.click();
		await expect(
			card.getByRole( 'checkbox', { name: /\(you\)$/ } )
		).toBeChecked();

		await card.getByRole( 'combobox', { name: 'Day' } ).click();
		await page.getByRole( 'option', { name: 'Tuesday' } ).click();
		await card
			.getByRole( 'button', { name: 'Save the weekly summary' } )
			.click();
		await expect( card.getByTestId( 'sortcapy-digest-notice' ) ).toHaveText(
			'Weekly summary saved.'
		);
		await expect(
			card.getByTestId( 'sortcapy-digest-status' )
		).toContainText( 'Next summary:' );
		await elementShot( card, 'settings-card' );

		const saved = await requestUtils.rest< DigestResponse >( {
			path: '/sortcapy/v1/digest',
		} );
		expect( saved.enabled ).toBe( true );
		expect( saved.day ).toBe( 2 );
		expect( saved.recipients ).toHaveLength( 1 );
		expect(
			wpCli(
				'eval',
				'echo (int) as_has_scheduled_action( "sortcapy_digest_send", array(), "sortcapy" );'
			).trim()
		).toBe( '1' );

		// The preview: the e-mail of last week, in a sandboxed frame.
		await card.getByRole( 'button', { name: 'Preview' } ).click();
		const dialog = page.getByTestId( 'sortcapy-digest-preview' );
		await expect( dialog ).toContainText(
			'SortCapy, your week: 9 spam stopped'
		);
		const frame = dialog.locator( 'iframe' );
		// Sandboxed: no script runs in it (not even Playwright's, so the
		// content is read from the attribute).
		await expect( frame ).toHaveAttribute( 'sandbox', '' );
		await expect( frame ).toHaveAttribute(
			'srcdoc',
			/<h1[^>]*>Your week with SortCapy<\/h1>/
		);
		await elementShot( dialog, 'preview-html' );
		await dialog.getByRole( 'button', { name: 'Plain text' } ).click();
		await expect(
			dialog.getByTestId( 'sortcapy-digest-text' )
		).toContainText( 'Spam stopped: 9' );
		await elementShot( dialog, 'preview-text' );
		await page.keyboard.press( 'Escape' );

		// A test to me only, read in the dev mailbox.
		await card.getByRole( 'button', { name: 'Send me a test' } ).click();
		await expect(
			card.getByTestId( 'sortcapy-digest-notice' )
		).toContainText( 'Test e-mail sent to' );
		const mails = mailbox();
		expect( mails ).toHaveLength( 1 );
		const [ sent ] = mails as [ Mail ];
		expect( sent.subject ).toMatch(
			/^\[Test\] \[.+\] SortCapy, your week: 9 spam stopped, 3 to review$/
		);
		expect( sent.html ).toBe( true );
		expect( sent.alt ).toContain( 'Spam stopped: 9' );
		expect( Object.keys( sent.embeds ) ).toEqual( [ 'sortcapy-logo' ] );
		expect( sent.message ).toContain( 'src="cid:sortcapy-logo"' );

		await admin.visitAdminPage( 'tools.php', 'page=sortcapy-dev-mailbox' );
		await page.locator( '#sortcapy-dev-mailbox details' ).first().click();
		const mail = page.locator( '.sortcapy-mail-html' ).first();
		await expect( mail ).toHaveAttribute( 'sandbox', '' );
		await expect( mail ).toHaveAttribute(
			'srcdoc',
			/>Open the review queue<\/a>/
		);
		// The embedded logo is shown inline.
		await expect( mail ).toHaveAttribute(
			'srcdoc',
			/src="data:image\/png;base64,/
		);
		await elementShot( mail, 'mailbox' );
	} );

	test( 'the e-mail at desktop and phone widths, and with a problem', async ( {
		page,
		requestUtils,
	} ) => {
		const show = async ( width: number, name: string ) => {
			const preview = await requestUtils.rest< PreviewResponse >( {
				path: '/sortcapy/v1/digest/preview',
			} );
			await page.setViewportSize( { width, height: 900 } );
			await page.setContent( preview.html );
			await expect(
				page.getByRole( 'heading', { name: 'Your week with SortCapy' } )
			).toBeVisible();
			await screenshot( page, name );
			return preview;
		};

		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/digest',
			data: { day: 2 },
		} );
		const preview = await show( 680, 'email-desktop' );
		expect( preview.subject ).toContain( '9 spam stopped, 3 to review' );
		expect( preview.text ).toContain( 'Accuracy: —' );
		expect( preview.html ).not.toMatch( /<script|src="https?:/ );

		// On a phone, the four figures stack.
		await show( 375, 'email-mobile' );
		const tiles = page.locator( '.sc-tile' );
		const first = await tiles.nth( 0 ).boundingBox();
		const second = await tiles.nth( 1 ).boundingBox();
		expect( second?.y ?? 0 ).toBeGreaterThan(
			( first?.y ?? 0 ) + ( first?.height ?? 0 ) - 1
		);

		// The provider refused the key: the e-mail says so.
		wpCli(
			'eval',
			'\\SortCapy\\Plugin::instance()->container()->get( \\SortCapy\\Jev\\CircuitBreaker::class )->trip( 300, \\SortCapy\\Jev\\ErrorKind::Authentication, "OpenRouter" );'
		);
		const problem = await show( 680, 'email-problem' );
		expect( problem.text ).toContain( 'Needs your attention' );
		expect( problem.text ).toContain(
			'OpenRouter refused the SortCapy API key'
		);
		await expect( page.getByText( 'Needs your attention' ) ).toBeVisible();
	} );

	test( 'the unsubscribe link asks first, then takes me off the list', async ( {
		browser,
		requestUtils,
	} ) => {
		const me = await requestUtils.rest< { id: number } >( {
			path: '/wp/v2/users/me',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/digest',
			data: { enabled: true, day: 2, recipients: [ me.id ] },
		} );
		const preview = await requestUtils.rest< PreviewResponse >( {
			path: '/sortcapy/v1/digest/preview',
		} );
		const href = /href="([^"]*sortcapy_digest_unsubscribe[^"]*)"/.exec(
			preview.html
		)?.[ 1 ];
		expect( href ).toBeTruthy();
		const link = ( href ?? '' ).replace( /&(amp|#038);/g, '&' );
		expect( link.startsWith( BASE_URL ) ).toBe( true );

		// Opened from a mailbox: logged out.
		const context = await browser.newContext( {
			storageState: { cookies: [], origins: [] },
			...screenshotOptions,
		} );
		const page = await context.newPage();
		await page.goto( link );
		await expect(
			page.getByText( /^Stop receiving the SortCapy weekly summary of/ )
		).toBeVisible();
		await screenshot( page, 'unsubscribe-confirm' );
		// Opening the link changed nothing.
		let digest = await requestUtils.rest< DigestResponse >( {
			path: '/sortcapy/v1/digest',
		} );
		expect( digest.recipients ).toEqual( [ me.id ] );

		await page.getByRole( 'button', { name: 'Unsubscribe' } ).click();
		await expect(
			page.getByText(
				'Done: you will no longer receive the SortCapy weekly summary of this site.'
			)
		).toBeVisible();
		await screenshot( page, 'unsubscribe-done' );
		await context.close();

		digest = await requestUtils.rest< DigestResponse >( {
			path: '/sortcapy/v1/digest',
		} );
		expect( digest.recipients ).toEqual( [] );
		expect( digest.enabled ).toBe( false );
		expect( digest.next ).toBeNull();
	} );
} );
