/**
 * The registration form (a bot refused, a person accepted, a
 * suspicious account held then approved from the Users screen) and the posts
 * list (a suggested term confirmed, another corrected).
 *
 * Jev answers come from tests/e2e/fixtures/sortcapy-e2e-jev-mock.php:
 * mailinator.com addresses are bots, "sortcapy-e2e-suspicious" is a bot at
 * 0.7 (held for approval), other registrations are genuine; a post gets the
 * first term whose name appears in its title or text. Set
 * SORTCAPY_SCREENSHOTS_DIR to save the screenshots
 * (for example artifacts/screenshots).
 */
import { execFileSync } from 'node:child_process';
import type { Browser } from '@playwright/test';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshot, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';
const BASE_URL = process.env.WP_BASE_URL ?? 'http://localhost:8889';

type User = { id: number; username?: string };
type Post = { id: number; categories: number[] };
type Term = { id: number; name: string };

/**
 * Runs a WP-CLI command on the test site.
 *
 * @param args Command and arguments after `wp`.
 */
function wp( ...args: string[] ) {
	execFileSync(
		'npx',
		[ 'wp-env', '--config=.wp-env.test.json', 'run', 'cli', 'wp', ...args ],
		{ stdio: 'ignore' }
	);
}

/**
 * Registers from wp-login.php?action=register as a visitor and returns the
 * text of the page that follows.
 *
 * @param browser Browser.
 * @param login   Username.
 * @param email   E-mail address.
 * @param shot    Name of the screenshot of the result, if any.
 */
async function registerAsVisitor(
	browser: Browser,
	login: string,
	email: string,
	shot = ''
): Promise< string > {
	const context = await browser.newContext( {
		baseURL: BASE_URL,
		storageState: { cookies: [], origins: [] },
	} );
	// BuddyPress (installed for the community Sources) redirects wp-login.php's registration
	// form to its own page while registrations are open: these tests use
	// WordPress' form (switch of tests/e2e/fixtures/sortcapy-e2e-jev-mock.php).
	await context.addCookies( [
		{ name: 'sortcapy_e2e_wp_register', value: '1', url: BASE_URL },
	] );
	const page = await context.newPage();
	await page.goto( '/wp-login.php?action=register' );
	await page.locator( '#user_login' ).fill( login );
	await page.locator( '#user_email' ).fill( email );
	await Promise.all( [
		page.waitForURL( /.+/, { waitUntil: 'load' } ),
		page.locator( '#wp-submit' ).click(),
	] );
	const text = await page.locator( 'body' ).innerText();
	if ( shot ) {
		await screenshot( page, shot );
	}
	await context.close();
	return text;
}

async function findUser(
	requestUtils: RequestUtils,
	login: string
): Promise< User | undefined > {
	const users = await requestUtils.rest< User[] >( {
		path: '/wp/v2/users',
		params: { search: login, context: 'edit', roles: '' },
	} );
	return users.find( ( user ) => user.username === login );
}

async function enable(
	requestUtils: RequestUtils,
	source: string,
	data: Record< string, unknown > = {}
) {
	await requestUtils.rest( {
		method: 'POST',
		path: `/sortcapy/v1/sources/${ source }/reset`,
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: `/sortcapy/v1/sources/${ source }`,
		data: { enabled: true, ...data },
	} );
}

test.use( screenshotOptions );

test.describe( 'Posts and registrations sources', () => {
	let run = 0;
	const stamp = Date.now().toString( 36 );

	test.beforeAll( () => {
		wp( 'option', 'update', 'users_can_register', '1' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		wp( 'option', 'update', 'users_can_register', '0' );
		// Leave the other specs with the two Sources off and their defaults.
		for ( const source of [ 'posts', 'registrations' ] ) {
			await requestUtils.rest( {
				method: 'POST',
				path: `/sortcapy/v1/sources/${ source }/reset`,
			} );
			await requestUtils.rest( {
				method: 'POST',
				path: `/sortcapy/v1/sources/${ source }`,
				data: { enabled: false },
			} );
		}
	} );

	test.beforeEach( async ( { requestUtils } ) => {
		run += 1;
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', api_key: VALID_KEY },
		} );
	} );

	test( 'the registration form refuses a bot and accepts a person', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		await enable( requestUtils, 'registrations' );

		const bot = `xxbot${ stamp }${ run }`;
		const refused = await registerAsVisitor(
			browser,
			bot,
			`${ bot }@mailinator.com`,
			'06-registration-refused'
		);
		expect( refused ).toContain(
			'This registration could not be accepted'
		);
		expect( await findUser( requestUtils, bot ) ).toBeUndefined();

		const person = `jane${ stamp }${ run }`;
		const accepted = await registerAsVisitor(
			browser,
			person,
			`${ person }@example.org`
		);
		expect( accepted ).toContain( 'Registration complete' );
		const user = await findUser( requestUtils, person );
		expect( user ).toBeDefined();

		await admin.visitAdminPage( 'users.php', `s=${ person }` );
		const cell = page.locator( `#user-${ user!.id } .column-sortcapy` );
		await expect( cell ).toContainText( 'Genuine person' );
		await expect( cell ).toContainText( 'Applied automatically' );
		await screenshot( page, '04-users-column' );
	} );

	test( 'a suspicious account waits for approval and is approved from the Users screen', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		await enable( requestUtils, 'registrations' );
		const login = `sortcapy-e2e-suspicious-${ stamp }${ run }`;
		expect(
			await registerAsVisitor( browser, login, `${ login }@example.net` )
		).toContain( 'Registration complete' );
		const user = await findUser( requestUtils, login );
		expect( user ).toBeDefined();

		await admin.visitAdminPage( 'users.php', `s=${ login }` );
		const row = page.locator( `#user-${ user!.id }` );
		await expect( row.locator( '.column-sortcapy' ) ).toContainText(
			'Awaiting approval'
		);
		await screenshot( page, '05-users-awaiting-approval' );

		await row.hover();
		await row.getByRole( 'link', { name: 'Approve', exact: true } ).click();
		await expect( page.locator( '#sortcapy-review-done' ) ).toContainText(
			'SortCapy: 1 label corrected.'
		);
		await expect( row.locator( '.column-sortcapy' ) ).toContainText(
			'Corrected'
		);
		await expect( row.locator( '.column-sortcapy' ) ).not.toContainText(
			'Awaiting approval'
		);
	} );

	test( 'a suggested term is confirmed and another corrected from the posts list', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const name = ( base: string ) => `${ base } ${ stamp }${ run }`;
		const recipes = await requestUtils.rest< Term >( {
			method: 'POST',
			path: '/wp/v2/categories',
			data: { name: name( 'Recipes' ) },
		} );
		const travel = await requestUtils.rest< Term >( {
			method: 'POST',
			path: '/wp/v2/categories',
			data: { name: name( 'Travel' ) },
		} );
		await enable( requestUtils, 'posts' );

		const confirmed = await requestUtils.rest< Post >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: {
				title: `Tarte Tatin, one of our ${ recipes.name }`,
				content: 'Apples, caramel and shortcrust pastry.',
				status: 'publish',
			},
		} );
		const corrected = await requestUtils.rest< Post >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: {
				title: `A weekend in Lyon (${ recipes.name })`,
				content: 'Where to eat, where to sleep.',
				status: 'publish',
			},
		} );

		await admin.visitAdminPage( 'edit.php', 'post_type=post' );
		const first = page.locator(
			`#post-${ confirmed.id } .column-sortcapy`
		);
		await expect( first ).toContainText( recipes.name );
		await expect( first ).toContainText( 'Applied automatically' );
		await screenshot( page, '03-posts-column' );

		await first
			.getByRole( 'link', { name: 'Confirm', exact: true } )
			.click();
		await expect( page.locator( '#sortcapy-review-done' ) ).toContainText(
			'SortCapy: 1 label confirmed.'
		);
		const afterConfirm = await requestUtils.rest< Post >( {
			path: `/wp/v2/posts/${ confirmed.id }`,
		} );
		expect( afterConfirm.categories ).toContain( recipes.id );

		const second = page.locator(
			`#post-${ corrected.id } .column-sortcapy`
		);
		await second.getByText( 'Correct', { exact: true } ).click();
		await second
			.getByRole( 'link', { name: travel.name, exact: true } )
			.click();
		await expect( page.locator( '#sortcapy-review-done' ) ).toContainText(
			'SortCapy: 1 label corrected.'
		);
		const afterCorrect = await requestUtils.rest< Post >( {
			path: `/wp/v2/posts/${ corrected.id }`,
		} );
		expect( afterCorrect.categories ).toContain( travel.id );
		expect( afterCorrect.categories ).not.toContain( recipes.id );

		// Terms of earlier runs would crowd the 19 terms offered to Jev.
		for ( const post of [ confirmed, corrected ] ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/posts/${ post.id }`,
				params: { force: true },
			} );
		}
		for ( const term of [ recipes, travel ] ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/categories/${ term.id }`,
				params: { force: true },
			} );
		}
	} );

	test( 'the Configure dialog of the posts source shows its fields and terms', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const terms: Term[] = [];
		for ( const [ name, description ] of [
			[ 'Recipes', 'Cooking and baking at home.' ],
			[ 'Travel', 'Trips, cities and places to visit.' ],
			[ 'Gardening', 'Vegetable gardens, balconies and plants.' ],
		] ) {
			terms.push(
				await requestUtils.rest< Term >( {
					method: 'POST',
					path: '/wp/v2/categories',
					data: { name: `${ name } ${ stamp }`, description },
				} )
			);
		}
		await enable( requestUtils, 'posts' );
		await enable( requestUtils, 'registrations' );
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
		const card = page.getByTestId( 'sortcapy-source-posts' );
		await expect( card ).toBeVisible();
		await screenshot( page, '01-sources' );
		// A plain screenshot of the open dialog: resizing would replay its
		// animation.
		await page.setViewportSize( { width: 1440, height: 1700 } );
		await card.getByRole( 'button', { name: 'Configure' } ).click();

		const dialog = page.getByRole( 'dialog' );
		await expect( dialog.getByLabel( 'Content type' ) ).toBeVisible();
		await expect(
			dialog.getByRole( 'checkbox', { name: /Categories/ } )
		).toBeChecked();
		await expect(
			dialog.getByTestId( 'sortcapy-derived-categories' )
		).toContainText( 'None of these' );
		if ( process.env.SORTCAPY_SCREENSHOTS_DIR ) {
			// Let the open animations finish.
			await page.waitForTimeout( 400 );
			await page.screenshot( {
				path: `${ process.env.SORTCAPY_SCREENSHOTS_DIR }/02-configure-posts.png`,
			} );
		}
		await dialog.getByRole( 'switch', { name: 'Hold for review' } ).click();
		await dialog.getByRole( 'button', { name: 'Save' } ).click();
		await expect( dialog ).toHaveCount( 0 );

		const sources = await requestUtils.rest< {
			sources: Array< {
				id: string;
				settings: { options: Record< string, unknown > };
			} >;
		} >( { path: '/sortcapy/v1/sources' } );
		const posts = sources.sources.find( ( item ) => item.id === 'posts' );
		expect( posts?.settings.options.hold ).toBe( true );

		for ( const term of terms ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/categories/${ term.id }`,
				params: { force: true },
			} );
		}
	} );
} );
