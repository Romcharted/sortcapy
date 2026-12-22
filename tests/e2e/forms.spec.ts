/**
 * A Contact Form 7 form sorted and routed, end to end.
 *
 * The Integrations screen gives "Quote request" its own address; messages are
 * then submitted on a page of the site, through Contact Form 7's own
 * JavaScript, and the dev mailbox (tools/wp-env/sortcapy-dev-mailbox.php)
 * shows who received what. Model answers come from
 * tests/e2e/fixtures/sortcapy-e2e-jev-mock.php: "price" → quote, "backlink"
 * → spam, "sortcapy-e2e-unsure" → low confidence. Flamingo keeps the
 * messages, so the unsure one waits on SortCapy > To review.
 * Set SORTCAPY_SCREENSHOTS_DIR to save the screenshots
 * (for example artifacts/screenshots).
 */
import { execFileSync } from 'node:child_process';
import type { Page } from '@playwright/test';

import {
	test,
	expect,
	screenshot,
	screenshotOptions,
	saveIntegration,
} from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';
const SALES = 'sales@example.org';

type Mail = { to: string[]; subject: string };

/**
 * Runs a WP-CLI command on the test site and returns its output.
 *
 * @param args Command and arguments after `wp`.
 */
function wp( ...args: string[] ): string {
	return execFileSync(
		'npx',
		[ 'wp-env', '--config=.wp-env.test.json', 'run', 'cli', 'wp', ...args ],
		{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] }
	).trim();
}

/** Forgets the Contact Form 7 decisions of earlier runs. */
function forgetDecisions() {
	wp(
		'eval',
		'global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}sortcapy_decisions WHERE source = \'cf7\'" );'
	);
}

/** Messages caught by the dev mailbox, newest first. */
function mailbox(): Mail[] {
	const raw = wp(
		'option',
		'get',
		'sortcapy_dev_mailbox',
		'--format=json'
	).replace( /^[^[]*/, '' );
	return raw ? ( JSON.parse( raw ) as Mail[] ) : [];
}

test.use( screenshotOptions );

test.describe( 'Contact Form 7 messages', () => {
	let formId = 0;
	let pageId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', api_key: VALID_KEY },
		} );
		const ids = wp(
			'eval',
			'$form = WPCF7_ContactForm::get_template( array( "title" => "E2E contact" ) ); $form->save(); $page = wp_insert_post( array( "post_type" => "page", "post_status" => "publish", "post_title" => "E2E contact", "post_content" => "[contact-form-7 id=\\"" . $form->id() . "\\"]" ) ); echo $form->id() . "," . $page;'
		).split( ',' );
		formId = Number( ids[ 0 ] );
		pageId = Number( ids[ 1 ] );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/cf7/reset',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/cf7',
			data: { enabled: true },
		} );
		wp( 'option', 'delete', 'sortcapy_dev_mailbox' );
		forgetDecisions();
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/cf7/reset',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/cf7',
			data: { enabled: false },
		} );
		wp( 'post', 'delete', String( formId ), String( pageId ), '--force' );
		wp(
			'post',
			'delete',
			...wp(
				'post',
				'list',
				'--post_type=flamingo_inbound',
				'--post_status=any',
				'--format=ids'
			)
				.split( ' ' )
				.filter( Boolean ),
			'--force'
		);
		forgetDecisions();
	} );

	/**
	 * Sends the form on the front end and returns CF7's answer.
	 *
	 * @param page    Page.
	 * @param message Message.
	 */
	async function send( page: Page, message: string ): Promise< string > {
		await page.goto( `/?page_id=${ pageId }` );
		const form = page.locator( 'form.wpcf7-form' );
		await form.getByLabel( 'Your name' ).fill( 'Jane Doe' );
		await form.getByLabel( 'Your email' ).fill( 'jane.doe@example.org' );
		await form.getByLabel( 'Subject' ).fill( 'Hello' );
		await form.getByLabel( 'Your message' ).fill( message );
		await form.getByRole( 'button', { name: 'Submit' } ).click();
		const output = form.locator( '.wpcf7-response-output' );
		await expect( output ).not.toBeEmpty( { timeout: 15_000 } );
		return ( await output.textContent() ) ?? '';
	}

	test( 'routes quote requests set on the Integrations screen', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
		await page
			.getByRole( 'link', { name: 'Configure Contact Form 7' } )
			.click();
		await page
			.getByRole( 'button', { name: 'Edit Quote request' } )
			.click();

		const panel = page.getByRole( 'dialog' );
		await expect( panel.getByLabel( 'Name' ) ).toHaveValue(
			'Quote request'
		);
		await panel.getByLabel( 'Send to' ).fill( SALES );
		await panel.getByRole( 'button', { name: 'Done' } ).click();
		await expect( page.getByRole( 'cell', { name: SALES } ) ).toBeVisible();
		await screenshot( page, 'sources-cf7-routing' );
		await saveIntegration( page );

		const answer = await send(
			page,
			'Could you send me a price for 40 oak chairs?'
		);
		expect( answer ).toContain( 'Thank you for your message' );

		const mail = mailbox()[ 0 ]!;
		expect( mail.to ).toEqual( [ SALES ] );
		expect( mail.subject ).toMatch( /^\[Quote request\] / );

		await admin.visitAdminPage( 'tools.php', 'page=sortcapy-dev-mailbox' );
		await expect(
			page.locator( '#sortcapy-dev-mailbox .sortcapy-mail-to' ).first()
		).toHaveText( SALES );
		await screenshot( page, 'mailbox-routed' );
	} );

	test( 'blocks a confident spam and sends nothing', async ( { page } ) => {
		const before = mailbox().length;

		const answer = await send(
			page,
			'Cheap backlink packages, 10k links for your SEO!'
		);

		expect( answer ).toContain( 'There was an error' );
		expect( mailbox() ).toHaveLength( before );
		await screenshot( page, 'front-spam-blocked' );
	} );

	test( 'delivers an unsure message and keeps it for review', async ( {
		admin,
		page,
	} ) => {
		const answer = await send(
			page,
			'sortcapy-e2e-unsure a message about something'
		);
		expect( answer ).toContain( 'Thank you for your message' );
		const mail = mailbox()[ 0 ]!;
		expect( mail.to ).not.toContain( SALES );
		expect( mail.subject ).toMatch( /^\[To review\] / );

		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-review' );
		const row = page
			.getByRole( 'listitem' )
			.filter( { hasText: 'E2E contact' } )
			.first();
		await expect( row ).toBeVisible();
		await expect( row ).toContainText( 'sortcapy-e2e-unsure' );
		await expect( row ).not.toContainText( 'jane.doe@example.org' );
		await screenshot( page, 'review-form-entry' );
	} );
} );
