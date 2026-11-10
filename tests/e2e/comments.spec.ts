/**
 * Comments and product reviews posted by visitors, classified in real time.
 *
 * Every Jev answer comes from tests/e2e/fixtures/sortcapy-e2e-jev-mock.php,
 * which picks the category from keywords of the text: no request leaves the
 * test site. Set SORTCAPY_SCREENSHOTS_DIR to save the screenshots of the lot
 * report (docs/screenshots/lot-4).
 */
import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';
import type { APIRequestContext, Browser } from '@playwright/test';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshot, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';
const DOWN_KEY = 'sk-e2e-down-key-for-playwright-0003';
const BASE_URL = process.env.WP_BASE_URL ?? 'http://localhost:8889';
// Playwright Test gives new contexts the admin session of the config: a
// visitor needs an explicitly empty one.
const VISITOR = {
	baseURL: BASE_URL,
	storageState: { cookies: [], origins: [] },
};

type Comment = { id: number; status: string; type: string };

test.use( screenshotOptions );

/**
 * Runs WP-CLI on the test site (used to stand in for time passing: the
 * circuit breaker closes and the queued attempt runs).
 *
 * wp-env's script runs with Node directly rather than through `npx`: on
 * Windows npx is a .cmd file, which execFileSync cannot start without a shell,
 * and a shell would mangle the quotes of the `eval` arguments.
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
 * Posts a comment from the post's own form, as a visitor (no cookies).
 *
 * @param browser Browser.
 * @param link    Post URL.
 * @param text    Comment.
 * @param author  Author name.
 */
async function postAsVisitor(
	browser: Browser,
	link: string,
	text: string,
	author: string
) {
	const context = await browser.newContext( VISITOR );
	const page = await context.newPage();
	await page.goto( link );
	await page.locator( '#comment' ).fill( text );
	await page.locator( '#author' ).fill( author );
	await page
		.locator( '#email' )
		.fill( `${ author.toLowerCase().replace( /\W+/g, '.' ) }@example.org` );
	await Promise.all( [
		page.waitForURL( /.+/, { waitUntil: 'load' } ),
		page.locator( '#submit' ).click(),
	] );
	await context.close();
}

test.describe( 'Real-time comment sorting', () => {
	let postId = 0;
	let link = '';

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: {
				title: 'Our product is now available in Europe',
				content:
					'After two years of work, the shop ships to every EU country.',
				status: 'publish',
				comment_status: 'open',
			},
		} );
		postId = post.id;
		link = post.link;
	} );

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', api_key: VALID_KEY },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/comments/reset',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/comments',
			data: { enabled: true },
		} );
		wpCli( 'option', 'delete', 'sortcapy_api_down_until' );
	} );

	async function comments(
		requestUtils: RequestUtils,
		status: 'approve' | 'hold' | 'spam',
		post = postId,
		type = 'comment'
	): Promise< Comment[] > {
		return requestUtils.rest< Comment[] >( {
			path: '/wp/v2/comments',
			params: { post, status, type, context: 'edit', per_page: 100 },
		} );
	}

	test( 'spam, legitimate and aggressive comments posted from the site', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		await postAsVisitor(
			browser,
			link,
			'Buy cheap backlinks now!!! 10000 links for $5, guaranteed first page on Google',
			'Best SEO Services'
		);
		await postAsVisitor(
			browser,
			link,
			'Finally! Will you also ship to Switzerland and Norway, or only EU countries?',
			'Sofia'
		);
		await postAsVisitor(
			browser,
			link,
			'You are a bunch of incompetent idiots. Worst shop ever.',
			'angry_customer'
		);

		const spam = await comments( requestUtils, 'spam' );
		const approved = await comments( requestUtils, 'approve' );
		const held = await comments( requestUtils, 'hold' );
		expect( spam ).toHaveLength( 1 );
		expect( approved ).toHaveLength( 1 );
		expect( held ).toHaveLength( 1 );

		await admin.visitAdminPage(
			'edit-comments.php',
			`p=${ postId }&comment_status=all`
		);
		await expect( page.locator( '#the-comment-list tr' ) ).toHaveCount( 2 );
		await screenshot( page, '04-comments-sorted' );

		await admin.visitAdminPage(
			'edit-comments.php',
			`p=${ postId }&comment_status=spam`
		);
		await expect( page.locator( '#the-comment-list' ) ).toContainText(
			'cheap backlinks'
		);
		await screenshot( page, '05-spam-folder' );
	} );

	test( 'an administrator is never blocked', async ( {
		page,
		requestUtils,
	} ) => {
		const before = ( await comments( requestUtils, 'approve' ) ).length;

		await page.goto( link );
		await page
			.locator( '#comment' )
			.fill( 'Admin note: delivery to Norway starts next month.' );
		await Promise.all( [
			page.waitForURL( /.+/, { waitUntil: 'load' } ),
			page.locator( '#submit' ).click(),
		] );

		expect( await comments( requestUtils, 'approve' ) ).toHaveLength(
			before + 1
		);
	} );

	test( 'an outage holds the comment, which is classified again once the API is back', async ( {
		browser,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { api_key: DOWN_KEY },
		} );
		const heldBefore = ( await comments( requestUtils, 'hold' ) ).map(
			( item ) => item.id
		);

		await postAsVisitor(
			browser,
			link,
			'Is delivery to Lyon included in the price?',
			'Camille'
		);

		const held = ( await comments( requestUtils, 'hold' ) ).filter(
			( item ) => ! heldBefore.includes( item.id )
		);
		expect( held, 'Held, never approved, during the outage.' ).toHaveLength(
			1
		);
		const id = held[ 0 ]!.id;
		expect(
			wpCli(
				'comment',
				'meta',
				'get',
				String( id ),
				'_sortcapy_pending'
			).trim()
		).toMatch( /^\d+$/ );

		// The provider is back and the queued attempt runs.
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { api_key: VALID_KEY },
		} );
		wpCli(
			'eval',
			`delete_option( 'sortcapy_api_down_until' ); do_action( 'sortcapy_classify', 'comments', ${ id } );`
		);

		const approved = await comments( requestUtils, 'approve' );
		expect( approved.map( ( item ) => item.id ) ).toContain( id );
		expect(
			wpCli(
				'comment',
				'meta',
				'get',
				String( id ),
				'_sortcapy_status'
			).trim()
		).toBe( 'auto' );
	} );

	test( 'WooCommerce product reviews', async ( {
		playwright,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/woocommerce_reviews',
			data: { enabled: true },
		} );
		const product = Number(
			wpCli(
				'post',
				'create',
				'--post_type=product',
				'--post_status=publish',
				'--post_title=Organic cotton T-shirt',
				'--comment_status=open',
				'--porcelain'
			).trim()
		);

		// What the review form of a product page posts. These requests leave
		// from Node, not from the browser: each new connection resolves
		// `localhost` again (see "WSL" in README.md when they time out).
		const visitor: APIRequestContext =
			await playwright.request.newContext( VISITOR );
		for ( const [ text, author, rating ] of [
			[ 'Shrank after the first wash. Disappointed.', 'Marc', '1' ],
			[
				'Cheap replica watches at http://replica.example',
				'Watches',
				'5',
			],
		] ) {
			const posted = await visitor.post( '/wp-comments-post.php', {
				form: {
					comment_post_ID: String( product ),
					comment: text!,
					author: author!,
					email: `${ author!.toLowerCase() }@example.org`,
					rating: rating!,
				},
				maxRedirects: 0,
			} );
			// WordPress redirects to the product once the review is stored,
			// whatever SortCapy decided: anything else means it never was.
			expect( posted.status(), `Review "${ text }" stored.` ).toBe( 302 );
		}
		await visitor.dispose();

		const approved = await comments(
			requestUtils,
			'approve',
			product,
			'review'
		);
		const spam = await comments( requestUtils, 'spam', product, 'review' );
		expect(
			approved,
			'A negative but genuine review is published.'
		).toHaveLength( 1 );
		expect( spam ).toHaveLength( 1 );
		expect(
			wpCli(
				'comment',
				'meta',
				'get',
				String( approved[ 0 ]!.id ),
				'rating'
			).trim()
		).toBe( '1' );
	} );
} );
