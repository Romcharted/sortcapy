/**
 * bbPress forums, BuddyPress activity and BuddyPress registrations,
 * end to end, through their own front-end forms.
 *
 * The forum, the member (communitymember / password) and BuddyPress' register
 * page come from tests/e2e/fixtures/communities.php. Model answers
 * come from tests/e2e/fixtures/sortcapy-e2e-jev-mock.php ("replica" is spam,
 * "idiot" is aggressive; a sign-up from mailinator is a bot, one whose
 * username holds "sortcapy-e2e-suspicious" is held). Set
 * SORTCAPY_SCREENSHOTS_DIR to save the screenshots
 * (for example artifacts/screenshots), in English then in French.
 */
import { execFileSync } from 'node:child_process';
import type { Browser, Page } from '@playwright/test';
import type { Admin, RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshot, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';
const FIXTURE =
	'wp-content/plugins/sortcapy/tests/e2e/fixtures/communities.php';
const SITE = process.env.WP_BASE_URL ?? 'http://localhost:8889';
const SOURCES = [ 'forums', 'activity', 'bp_signups' ];

interface Setup {
	forum: number;
	forum_url: string;
	activity_url: string;
	register_url: string;
	member: number;
}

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

/**
 * Runs the fixture script and reads the JSON it prints.
 *
 * @param args Task and its arguments.
 */
function fixture< T >( ...args: string[] ): T {
	return JSON.parse(
		wp( 'eval-file', FIXTURE, ...args ).replace( /^[^{]*/, '' )
	) as T;
}

async function reset(
	requestUtils: RequestUtils,
	id: string,
	data: Record< string, unknown >
) {
	await requestUtils.rest( {
		method: 'POST',
		path: `/sortcapy/v1/sources/${ id }/reset`,
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: `/sortcapy/v1/sources/${ id }`,
		data,
	} );
}

/**
 * A page of a new browser context: logged in as the member, or a visitor.
 *
 * @param browser Browser.
 * @param member  Whether to log in as communitymember.
 */
async function visitorPage( browser: Browser, member: boolean ) {
	const context = await browser.newContext( {
		baseURL: SITE,
		storageState: { cookies: [], origins: [] },
	} );
	const page = await context.newPage();
	if ( member ) {
		await page.goto(
			`/wp-login.php?redirect_to=${ encodeURIComponent( `${ SITE }/` ) }`
		);
		await page.locator( '#user_login' ).fill( 'communitymember' );
		await page.locator( '#user_pass' ).fill( 'password' );
		await page.locator( '#wp-submit' ).click();
		await page.waitForURL(
			( url ) => ! url.pathname.endsWith( 'wp-login.php' ),
			{ waitUntil: 'domcontentloaded' }
		);
	}
	return page;
}

async function openConfigure( admin: Admin, page: Page, id: string ) {
	await page.setViewportSize( { width: 1440, height: 1600 } );
	await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
	await page
		.getByTestId( `sortcapy-source-${ id }` )
		.getByRole( 'button', { name: /Configure|Configurer/ } )
		.click();
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog ).toBeVisible();
	return dialog;
}

async function shot( page: Page, name: string ) {
	if ( process.env.SORTCAPY_SCREENSHOTS_DIR ) {
		// Let the open animations finish.
		await page.waitForTimeout( 400 );
		await page.screenshot( {
			path: `${ process.env.SORTCAPY_SCREENSHOTS_DIR }/${ name }.png`,
		} );
	}
}

test.use( screenshotOptions );

test.describe( 'bbPress and BuddyPress', () => {
	// The French screens show what the tests before them created.
	test.describe.configure( { mode: 'serial' } );

	let setup: Setup;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', api_key: VALID_KEY },
		} );
		setup = fixture< Setup >( 'setup' );
		for ( const id of SOURCES ) {
			await reset( requestUtils, id, { enabled: true } );
		}
	} );

	test.afterAll( async ( { requestUtils } ) => {
		fixture( 'teardown' );
		for ( const id of SOURCES ) {
			await reset( requestUtils, id, { enabled: false } );
		}
	} );

	test( 'the community Sources are listed and say what an outage does', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
		for ( const id of SOURCES ) {
			await expect(
				page.getByTestId( `sortcapy-source-${ id }` )
			).toBeVisible();
		}
		await expect(
			page.getByTestId( 'sortcapy-source-activity' )
		).toContainText( 'the activity is published, as without SortCapy' );
		await expect(
			page.getByTestId( 'sortcapy-source-bp_signups' )
		).toContainText( 'the activation e-mail is sent' );
		await screenshot( page, 'en-01-sources' );

		const dialog = await openConfigure( admin, page, 'forums' );
		await expect( dialog.getByText( 'What to check' ) ).toBeVisible();
		await shot( page, 'en-02-configure-forums' );
	} );

	test( 'a spam topic posted on the forum goes to bbPress spam folder', async ( {
		admin,
		browser,
		page,
	} ) => {
		const member = await visitorPage( browser, true );
		await member.goto( setup.forum_url );
		await member
			.locator( '#bbp_topic_title' )
			.fill( 'Replica watches for sale' );
		await member
			.locator( '#bbp_topic_content' )
			.fill( 'Buy replica watches at half price on my shop.' );
		await member.locator( '#bbp_topic_submit' ).click();
		await member.waitForLoadState();
		await member.context().close();

		const topic = fixture< { id: number; status: string } >(
			'latest-topic'
		);
		expect( topic.status ).toBe( 'spam' );

		await admin.visitAdminPage(
			'edit.php',
			'post_type=topic&post_status=spam'
		);
		const row = page.locator( `#post-${ topic.id }` );
		await expect( row.locator( 'td.column-sortcapy' ) ).toContainText(
			'Spam'
		);
		await expect( row.locator( 'td.column-sortcapy' ) ).toContainText(
			'Applied automatically'
		);
		await screenshot( page, 'en-03-topics-spam' );
	} );

	test( 'an aggressive activity update is held for review, not called spam', async ( {
		admin,
		browser,
		page,
	} ) => {
		const member = await visitorPage( browser, true );
		await member.goto( setup.activity_url );
		await member.locator( '#whats-new' ).click();
		await member
			.locator( '#whats-new' )
			.fill( 'Whoever planted these roses is an idiot.' );
		const posted = member.waitForResponse( ( response ) =>
			response.url().includes( 'admin-ajax.php' )
		);
		await member.getByRole( 'button', { name: 'Post Update' } ).click();
		await posted;
		await member.context().close();

		const activity = fixture< {
			id: number;
			is_spam: number;
			held: boolean;
		} >( 'latest-activity', String( setup.member ) );
		expect( activity.is_spam ).toBe( 1 );
		expect( activity.held ).toBe( true );

		await admin.visitAdminPage(
			'admin.php',
			'page=bp-activity&activity_status=spam'
		);
		const cell = page.locator(
			`#activity-${ activity.id } td.column-sortcapy`
		);
		await expect( cell ).toContainText( 'Aggressive' );
		await expect( cell ).toContainText( 'Held for review' );
		await screenshot( page, 'en-04-activity-held' );
	} );

	test( 'BuddyPress registrations: a bot is refused, a doubtful sign-up waits for approval', async ( {
		admin,
		browser,
		page,
	} ) => {
		const visitor = await visitorPage( browser, false );
		const register = async ( login: string, email: string ) => {
			await visitor.goto( setup.register_url );
			await visitor.locator( '#signup_username' ).fill( login );
			await visitor.locator( '#signup_email' ).fill( email );
			// BuddyPress fills in a strong password itself.
			await visitor
				.getByRole( 'textbox', {
					name: 'Name (required)',
					exact: true,
				} )
				.fill( 'Pat Doe' );
			await visitor
				.getByRole( 'button', { name: 'Complete Sign Up' } )
				.click();
			await visitor.waitForLoadState();
		};

		await register( 'communitybot', 'communitybot@mailinator.com' );
		await expect(
			visitor.getByText( 'This registration could not be accepted.' )
		).toBeVisible();
		await screenshot( visitor, 'en-05-register-refused' );
		expect( fixture< { id: number } >( 'signup', 'communitybot' ).id ).toBe(
			0
		);

		await register(
			'community-sortcapy-e2e-suspicious',
			'communitypat@example.org'
		);
		await visitor.context().close();
		const signup = fixture< { id: number; state: string } >(
			'signup',
			'community-sortcapy-e2e-suspicious'
		);
		expect( signup.state ).toBe( 'awaiting_approval' );

		await admin.visitAdminPage( 'users.php', 'page=bp-signups' );
		const cell = page.locator(
			`#signup-${ signup.id } td.column-sortcapy, tr:has-text("community-sortcapy-e2e-suspicious") td.column-sortcapy`
		);
		await expect( cell.first() ).toContainText(
			'Awaiting your approval (no activation e-mail)'
		);
		await screenshot( page, 'en-06-pending-accounts' );

		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-review' );
		await expect(
			// The activity hidden until a review (Source API 1.7 "review").
			page.getByText( /Whoever planted these roses/ ).first()
		).toBeVisible();
		await screenshot( page, 'en-07-review-queue' );
	} );

	test( 'the community screens are in French', async ( {
		admin,
		context,
		page,
	} ) => {
		await context.addCookies( [
			{ name: 'sortcapy_e2e_locale', value: 'fr_FR', url: SITE },
		] );
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
		await expect(
			page.getByTestId( 'sortcapy-source-activity' )
		).toContainText( 'Activité (BuddyPress)' );
		await expect(
			page.getByTestId( 'sortcapy-source-bp_signups' )
		).toContainText( 'Inscriptions (BuddyPress)' );
		await screenshot( page, 'fr-01-sources' );

		const dialog = await openConfigure( admin, page, 'activity' );
		await expect( dialog.getByText( 'Que vérifier' ) ).toBeVisible();
		await shot( page, 'fr-02-configure-activity' );

		await page.setViewportSize( { width: 1440, height: 900 } );
		await admin.visitAdminPage(
			'admin.php',
			'page=bp-activity&activity_status=spam'
		);
		await expect(
			page.locator( 'td.column-sortcapy' ).first()
		).toContainText( 'Retenu pour une revue' );
		await screenshot( page, 'fr-03-activity-held' );

		await admin.visitAdminPage( 'users.php', 'page=bp-signups' );
		await expect(
			page.locator( 'td.column-sortcapy' ).first()
		).toContainText( 'Attend votre approbation' );
		await screenshot( page, 'fr-04-pending-accounts' );
	} );
} );
