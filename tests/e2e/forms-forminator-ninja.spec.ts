/**
 * Forminator and Ninja Forms messages, end to end.
 *
 * Forms and pages come from tests/e2e/fixtures/forminator-ninja-forms.php; messages go
 * through each plugin's own JavaScript. Model answers come from
 * tests/e2e/fixtures/sortcapy-e2e-jev-mock.php ("price" → quote, "backlink"
 * → spam), e-mails land in the dev mailbox
 * (tools/wp-env/sortcapy-dev-mailbox.php). Forminator keeps spam
 * ("Keep it", the default); Ninja Forms refuses it ("Refuse it").
 * Set SORTCAPY_SCREENSHOTS_DIR to save the screenshots
 * (for example artifacts/screenshots).
 */
import { execFileSync } from 'node:child_process';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshot, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';
const SALES = 'sales@example.org';

type Mail = { to: string[]; subject: string };
type Ids = {
	forminator: number;
	ninja_forms: number;
	forminator_page: number;
	ninja_page: number;
};
type Category = {
	id: string;
	label: string;
	description: string;
	action: string;
	options: Record< string, string >;
};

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

const FIXTURE =
	'wp-content/plugins/sortcapy/tests/e2e/fixtures/forminator-ninja-forms.php';

/** Forgets the Forminator and Ninja Forms decisions of earlier runs. */
function forgetDecisions() {
	wp(
		'eval',
		"global $wpdb; $wpdb->query( \"DELETE FROM {$wpdb->prefix}sortcapy_decisions WHERE source IN ( 'forminator', 'ninja_forms' )\" );"
	);
}

/** Messages caught by the dev mailbox, newest first. */
function mailbox(): Mail[] {
	let raw = '';
	try {
		raw = wp(
			'option',
			'get',
			'sortcapy_dev_mailbox',
			'--format=json'
		).replace( /^[^[]*/, '' );
	} catch {
		// No e-mail yet: the option does not exist.
		return [];
	}
	return raw ? ( JSON.parse( raw ) as Mail[] ) : [];
}

/**
 * Turns a form Source on, routes its quote requests to SALES.
 *
 * @param requestUtils Request utils.
 * @param id           Source identifier.
 * @param spamMode     keep or refuse.
 */
async function enable(
	requestUtils: RequestUtils,
	id: string,
	spamMode: 'keep' | 'refuse'
) {
	const source = await requestUtils.rest< {
		settings: { categories: Category[] };
	} >( {
		method: 'POST',
		path: `/sortcapy/v1/sources/${ id }/reset`,
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: `/sortcapy/v1/sources/${ id }`,
		data: {
			enabled: true,
			options: { spam_mode: spamMode },
			categories: source.settings.categories.map( ( category ) => ( {
				...category,
				options:
					category.id === 'quote'
						? { route_to: SALES }
						: category.options,
			} ) ),
		},
	} );
}

test.use( screenshotOptions );

test.describe( 'Forminator and Ninja Forms messages', () => {
	let ids: Ids;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', api_key: VALID_KEY },
		} );
		ids = JSON.parse(
			wp( 'eval-file', FIXTURE, 'create' ).replace( /^[^{]*/, '' )
		) as Ids;
		await enable( requestUtils, 'forminator', 'keep' );
		await enable( requestUtils, 'ninja_forms', 'refuse' );
		wp( 'option', 'delete', 'sortcapy_dev_mailbox' );
		forgetDecisions();
	} );

	test.afterAll( async ( { requestUtils } ) => {
		for ( const id of [ 'forminator', 'ninja_forms' ] ) {
			await requestUtils.rest( {
				method: 'POST',
				path: `/sortcapy/v1/sources/${ id }/reset`,
			} );
			await requestUtils.rest( {
				method: 'POST',
				path: `/sortcapy/v1/sources/${ id }`,
				data: { enabled: false },
			} );
		}
		wp(
			'eval-file',
			FIXTURE,
			'delete',
			String( ids.forminator ),
			String( ids.ninja_forms ),
			String( ids.forminator_page ),
			String( ids.ninja_page )
		);
		forgetDecisions();
	} );

	test( 'Forminator: a quote is routed, a spam is kept for review', async ( {
		admin,
		page,
	} ) => {
		const send = async ( message: string ) => {
			await page.goto( `/?page_id=${ ids.forminator_page }` );
			const form = page.locator( 'form.forminator-custom-form' );
			await form.locator( 'input[name="name-1"]' ).fill( 'Jane Doe' );
			await form
				.locator( 'input[name="email-1"]' )
				.fill( 'jane.doe@example.org' );
			await form.locator( 'textarea[name="textarea-1"]' ).fill( message );
			await form.locator( '.forminator-button-submit' ).click();
			const response = form.locator( '.forminator-response-message' );
			await expect( response ).not.toBeEmpty( { timeout: 15_000 } );
			return ( await response.textContent() ) ?? '';
		};

		await send( 'Could you send me a price for 12 standing desks?' );
		const routed = mailbox()[ 0 ]!;
		expect( routed.to ).toEqual( [ SALES ] );
		expect( routed.subject ).toMatch( /^\[Quote request\] / );

		const before = mailbox().length;
		const answer = await send(
			'Cheap backlink packages, 10k links for your SEO!'
		);
		expect( answer ).not.toMatch( /spam/i );
		expect( mailbox() ).toHaveLength( before );

		const queue = page.waitForResponse(
			( response ) =>
				response.url().includes( 'sortcapy%2Fv1%2Freview' ) ||
				response.url().includes( 'sortcapy/v1/review' )
		);
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-review' );
		await queue;
		// While it loads, the page shows the filters; once loaded, an empty
		// queue offers a shortcut instead.
		await expect( page.getByLabel( 'Loading…' ) ).toHaveCount( 0 );
		const shortcut = page.getByRole( 'button', {
			name: 'See the spam blocked with confidence',
		} );
		const status = page.locator( '#sortcapy-review-status' );
		if ( await shortcut.isVisible() ) {
			await shortcut.click();
		} else {
			await status.click();
			await page
				.getByRole( 'option', { name: 'Blocked as spam' } )
				.click();
		}
		await expect( status ).toContainText( 'Blocked as spam' );
		// Other specs leave blocked comments: show Forminator's only.
		await page.locator( '#sortcapy-review-source' ).click();
		await page.getByRole( 'option', { name: 'Forminator' } ).click();
		await expect(
			page.getByRole( 'row' ).filter( { hasText: 'Comments ·' } )
		).toHaveCount( 0 );
		await expect( page.getByRole( 'listbox' ) ).toHaveCount( 0 );
		const row = page
			.getByRole( 'row' )
			.filter( { hasText: 'E2E Forminator' } )
			.first();
		await expect( row ).toBeVisible();
		await expect( row ).toContainText( 'Cheap backlink packages' );
		await expect( row ).not.toContainText( 'jane.doe@example.org' );
		await screenshot( page, 'review-blocked-forminator' );
	} );

	test( 'Ninja Forms: a spam is refused with a neutral message, a quote is routed', async ( {
		page,
	} ) => {
		const send = async ( message: string ) => {
			await page.goto( `/?page_id=${ ids.ninja_page }` );
			const form = page.locator( '.nf-form-cont' );
			await form.getByLabel( 'Your name' ).fill( 'Jane Doe' );
			await form.getByLabel( 'Email' ).fill( 'jane.doe@example.org' );
			await form.getByLabel( 'Message' ).fill( message );
			await form.getByRole( 'button', { name: 'Send' } ).click();
		};

		const before = mailbox().length;
		await send( 'Cheap backlink packages, 10k links for your SEO!' );
		await expect(
			page.getByText(
				'Your message could not be sent. Please try again later or contact us another way.'
			)
		).toBeVisible( { timeout: 15_000 } );
		expect( mailbox() ).toHaveLength( before );
		await screenshot( page, 'front-ninja-forms-refused' );

		await send( 'Could you send me a price for 12 standing desks?' );
		await expect(
			page.getByText( 'Thanks, your message was sent.' )
		).toBeVisible( { timeout: 15_000 } );
		const routed = mailbox()[ 0 ]!;
		expect( routed.to ).toEqual( [ SALES ] );
		expect( routed.subject ).toMatch( /^\[Quote request\] / );
	} );

	test( 'the spam mode is a setting of each form source', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
		const card = page.getByTestId( 'sortcapy-source-ninja_forms' );
		await card.getByRole( 'button', { name: 'Configure' } ).click();
		const dialog = page.getByRole( 'dialog' );
		await expect(
			dialog.getByLabel( 'When a message is spam' )
		).toContainText( 'Refuse it with a neutral message' );
		await screenshot( page, 'sources-ninja-forms-spam-mode' );
		await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
	} );
} );
