/**
 * The human in the loop: correcting SortCapy from the Comments screen and
 * from SortCapy > To review, the dashboard that measures it, and what a user
 * without review_sortcapy can reach.
 *
 * Jev answers come from tests/e2e/fixtures/sortcapy-e2e-jev-mock.php: a text
 * containing "sortcapy-e2e-unsure" is classified as legitimate with a
 * confidence of 0.4, so it is held for review. Set SORTCAPY_SCREENSHOTS_DIR
 * to save the screenshots (for example artifacts/screenshots).
 */
import { execFileSync } from 'node:child_process';
import type { Browser, Page } from '@playwright/test';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshot, screenshotOptions } from './fixtures';

/**
 * Empties the review queue left by earlier tests (comments.spec.ts holds
 * comments too): every decision counts as reviewed.
 */
function clearQueue() {
	execFileSync(
		'npx',
		[
			'wp-env',
			'--config=.wp-env.test.json',
			'run',
			'cli',
			'wp',
			'db',
			'query',
			'UPDATE wp_sortcapy_decisions SET reviewed_at = UTC_TIMESTAMP() WHERE reviewed_at IS NULL',
		],
		{ stdio: 'ignore' }
	);
}

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';
const BASE_URL = process.env.WP_BASE_URL ?? 'http://localhost:8889';
const VISITOR = {
	baseURL: BASE_URL,
	storageState: { cookies: [], origins: [] },
};

type Comment = { id: number; status: string };
type Decision = {
	id: number;
	label: string | null;
	status: string;
	reviewed_at: string | null;
	feedback?: Array< {
		predicted: string | null;
		label: string;
		is_correct: boolean;
		feedback_type: string;
	} >;
};

test.use( screenshotOptions );

/**
 * Posts a comment from the post's form, as a visitor.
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

/**
 * The comment whose text contains a marker.
 *
 * @param requestUtils REST helper.
 * @param marker       Unique text.
 */
async function find(
	requestUtils: RequestUtils,
	marker: string
): Promise< Comment > {
	const found = await requestUtils.rest< Comment[] >( {
		path: '/wp/v2/comments',
		params: { search: marker, status: 'all', context: 'edit' },
	} );
	expect( found, `comment "${ marker }"` ).toHaveLength( 1 );
	return found[ 0 ]!;
}

async function statusOf( requestUtils: RequestUtils, id: number ) {
	const comment = await requestUtils.rest< Comment >( {
		path: `/wp/v2/comments/${ id }`,
		params: { context: 'edit' },
	} );
	return comment.status;
}

/**
 * The latest decision about a comment, with its feedback rows.
 *
 * @param requestUtils REST helper.
 * @param commentId    Comment.
 */
async function latestDecision(
	requestUtils: RequestUtils,
	commentId: number
): Promise< Decision > {
	const list = await requestUtils.rest< Decision[] >( {
		path: '/sortcapy/v1/decisions',
		params: { object_id: commentId, object_type: 'comment' },
	} );
	expect( list.length ).toBeGreaterThan( 0 );
	return requestUtils.rest< Decision >( {
		path: `/sortcapy/v1/decisions/${ list[ 0 ]!.id }`,
	} );
}

test.describe( 'Review', () => {
	let link = '';
	let run = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.rest< { link: string } >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: {
				title: 'La vraie recette de la tarte Tatin',
				content: 'Caramel, pommes, pâte brisée.',
				status: 'publish',
				comment_status: 'open',
			},
		} );
		link = post.link;
	} );

	test.beforeEach( async ( { requestUtils } ) => {
		clearQueue();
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
	} );

	/**
	 * A unique comment held for review.
	 *
	 * @param browser      Browser.
	 * @param requestUtils REST helper.
	 * @param text         Visible text.
	 */
	async function held(
		browser: Browser,
		requestUtils: RequestUtils,
		text: string
	): Promise< { comment: Comment; marker: string } > {
		run += 1;
		const marker = `m${ Date.now().toString( 36 ) }${ run }`;
		await postAsVisitor(
			browser,
			link,
			`${ text } sortcapy-e2e-unsure ${ marker }`,
			`Reader ${ run }`
		);
		const comment = await find( requestUtils, marker );
		expect( comment.status ).toBe( 'hold' );
		return { comment, marker };
	}

	test( 'corrects a comment from the Comments screen', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		const { comment } = await held(
			browser,
			requestUtils,
			'Cheap watches, best price, visit my shop!'
		);

		await admin.visitAdminPage(
			'edit-comments.php',
			'comment_status=moderated'
		);
		const cell = page.locator(
			`#comment-${ comment.id } .column-sortcapy`
		);
		await expect( cell ).toContainText( 'Legitimate' );
		await expect( cell ).toContainText( '40 %' );
		await expect( cell ).toContainText( 'Needs review' );
		await screenshot( page, '01-comments-column' );

		await cell.getByText( 'Correct', { exact: true } ).click();
		await cell.getByRole( 'link', { name: 'Spam', exact: true } ).click();

		await expect( page.locator( '#sortcapy-review-done' ) ).toContainText(
			'SortCapy: 1 label corrected.'
		);
		expect( await statusOf( requestUtils, comment.id ) ).toBe( 'spam' );

		const decision = await latestDecision( requestUtils, comment.id );
		expect( decision.reviewed_at ).not.toBeNull();
		expect( decision.feedback ).toEqual( [
			expect.objectContaining( {
				predicted: 'ham',
				label: 'spam',
				is_correct: false,
				feedback_type: 'corrected',
			} ),
		] );
	} );

	test( 'confirms several comments with a bulk action, and filters by status', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		const first = await held( browser, requestUtils, 'Lovely recipe!' );
		const second = await held(
			browser,
			requestUtils,
			'Can I use puff pastry instead?'
		);

		await admin.visitAdminPage(
			'edit-comments.php',
			'comment_status=moderated&sortcapy_status=pending_review'
		);
		await expect( page.locator( '#sortcapy_status' ) ).toHaveValue(
			'pending_review'
		);
		await expect(
			page.locator( `#comment-${ first.comment.id }` )
		).toBeVisible();
		await page.locator( `#cb-select-${ first.comment.id }` ).check();
		await page.locator( `#cb-select-${ second.comment.id }` ).check();
		await expect(
			page.locator(
				'#bulk-action-selector-top optgroup[label="Change SortCapy label to"] option'
			)
		).toHaveText( [ 'Legitimate', 'Spam', 'Aggressive' ] );
		await screenshot( page, '02-comments-bulk-actions' );
		await page
			.locator( '#bulk-action-selector-top' )
			.selectOption( 'sortcapy_confirm' );
		await page.locator( '#doaction' ).click();

		await expect( page.locator( '#sortcapy-review-done' ) ).toContainText(
			'SortCapy: 2 labels confirmed.'
		);
		expect( await statusOf( requestUtils, first.comment.id ) ).toBe(
			'approved'
		);
		expect( await statusOf( requestUtils, second.comment.id ) ).toBe(
			'approved'
		);
		const decision = await latestDecision( requestUtils, first.comment.id );
		expect( decision.feedback?.[ 0 ]?.feedback_type ).toBe( 'confirmed' );
	} );

	test( 'corrects a comment from the To review page', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		const { comment, marker } = await held(
			browser,
			requestUtils,
			'Nobody asked for your opinion, go away.'
		);

		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-review' );
		const row = page
			.getByRole( 'list', { name: 'Items to review' } )
			.getByRole( 'listitem' )
			.filter( { hasText: marker } );
		await expect( row ).toContainText( 'Suggestion: Legitimate' );
		await screenshot( page, '03-review-page' );

		await row.getByRole( 'button', { name: /^Other category/ } ).click();
		const choice = page.getByRole( 'menuitem', { name: /Aggressive/ } );
		await expect( choice ).toContainText( 'Hold for moderation' );
		await screenshot( page, '04-review-other-category' );
		await choice.click();

		await expect( page.getByTestId( 'sortcapy-toast' ) ).toContainText(
			'1 label corrected.'
		);
		await expect( row ).toHaveCount( 0 );
		expect( await statusOf( requestUtils, comment.id ) ).toBe( 'hold' );

		const decision = await latestDecision( requestUtils, comment.id );
		expect( decision.feedback ).toEqual( [
			expect.objectContaining( {
				predicted: 'ham',
				label: 'toxic',
				is_correct: false,
				feedback_type: 'corrected',
			} ),
		] );
	} );

	test( 'an accepted suggestion is found in the history, with its reason', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		const { comment, marker } = await held(
			browser,
			requestUtils,
			'Do you ship to Switzerland?'
		);
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-review' );
		const row = page.getByRole( 'listitem' ).filter( { hasText: marker } );
		await expect( row ).toBeVisible();

		// J reaches the item, Enter accepts its suggestion.
		for ( let step = 0; step < 20; step++ ) {
			await page.keyboard.press( 'j' );
			if (
				await row.evaluate(
					( element ) =>
						element.ownerDocument.activeElement === element
				)
			) {
				break;
			}
		}
		await expect( row ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect( page.getByTestId( 'sortcapy-toast' ) ).toContainText(
			'1 label confirmed.'
		);
		await expect( row ).toHaveCount( 0 );
		expect( await statusOf( requestUtils, comment.id ) ).toBe( 'approved' );

		await page.getByRole( 'tab', { name: 'History' } ).click();
		const line = page
			.getByRole( 'table', { name: 'History' } )
			.getByRole( 'row' )
			.filter( { hasText: marker } );
		await expect( line ).toContainText( 'Checked by you' );
		await screenshot( page, '05-review-history' );
		await line.getByRole( 'button' ).click();
		const panel = page.getByRole( 'dialog' );
		await expect( panel ).toContainText( 'SortCapy chose “Legitimate”' );
		await expect( panel.getByTestId( 'sortcapy-why-scale' ) ).toBeVisible();
		await screenshot( page, '06-review-why' );

		// The address keeps the tab.
		await page.reload();
		await expect( line ).toBeVisible();
	} );

	test( 'the menu and the side panel are styled portals inside #sortcapy-root', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		const { marker } = await held(
			browser,
			requestUtils,
			'Where do you buy your apples?'
		);
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-review' );
		await page
			.getByRole( 'listitem' )
			.filter( { hasText: marker } )
			.getByRole( 'button', { name: /^More actions/ } )
			.click();

		// The radius and padding follow the design tokens (rounded-md is
		// --radius minus 2 px, p-6 is six --density units): measured, not
		// hard-coded.
		const read = ( element: Element ) => {
			const computed = getComputedStyle( element );
			const probe = document.createElement( 'div' );
			probe.style.cssText =
				'position:absolute;visibility:hidden;width:calc(var(--radius) - 2px);height:calc(var(--density) * 6)';
			element.closest( '#sortcapy-root' )?.appendChild( probe );
			const tokens = getComputedStyle( probe );
			const expected = { radius: tokens.width, padding: tokens.height };
			probe.remove();
			return {
				expected,
				inside: element.closest( '#sortcapy-root' ) !== null,
				position: computed.position,
				backgroundColor: computed.backgroundColor,
				borderRadius: computed.borderTopLeftRadius,
				borderStyle: computed.borderTopStyle,
				boxShadow: computed.boxShadow,
				paddingTop: computed.paddingTop,
				zIndex: computed.zIndex,
			};
		};

		const menu = page.locator( '#sortcapy-root' ).getByRole( 'menu' );
		await expect( menu ).toBeVisible();
		const menuStyles = await menu.evaluate( read );
		expect( menuStyles ).toMatchObject( {
			inside: true,
			borderRadius: menuStyles.expected.radius,
			borderStyle: 'solid',
			zIndex: '100002',
		} );
		expect( menuStyles.borderRadius ).not.toBe( '0px' );
		expect( menuStyles.backgroundColor ).not.toBe( 'rgba(0, 0, 0, 0)' );
		expect( menuStyles.boxShadow ).not.toBe( 'none' );

		await page.getByRole( 'menuitem', { name: 'Why?' } ).click();
		const panel = page.getByRole( 'dialog' );
		await expect( panel ).toBeVisible();
		await expect( page.locator( 'body > [role="dialog"]' ) ).toHaveCount(
			0
		);
		const panelStyles = await panel.evaluate( read );
		expect( panelStyles ).toMatchObject( {
			inside: true,
			position: 'fixed',
			zIndex: '100001',
		} );
		// Layout rounds the probe's height to 1/64 px: compare as numbers.
		expect( parseFloat( panelStyles.paddingTop ) ).toBeCloseTo(
			parseFloat( panelStyles.expected.padding ),
			1
		);
		expect( panelStyles.backgroundColor ).not.toBe( 'rgba(0, 0, 0, 0)' );
		// The overlay covers the admin bar.
		expect(
			await page.evaluate( () =>
				document
					.elementFromPoint( 400, 10 )
					?.getAttribute( 'data-slot' )
			)
		).toBe( 'sheet-overlay' );

		await panel.getByRole( 'button', { name: 'Close' } ).click();
		await expect( panel ).toBeHidden();
	} );

	test( 'the dashboard counts reviews and measures accuracy', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const stats = await requestUtils.rest< {
			totals: { decisions: number; feedback: number };
		} >( { path: '/sortcapy/v1/stats' } );
		expect( stats.totals.decisions ).toBeGreaterThan( 0 );
		expect( stats.totals.feedback ).toBeGreaterThan( 0 );

		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		const accuracy = page.getByTestId( 'sortcapy-stat-accuracy' );
		await expect( accuracy ).toContainText( '%' );
		await expect( accuracy ).toContainText( 'reviewed' );
		await expect(
			page.getByTestId( 'sortcapy-by-integration' )
		).toContainText( 'Comments' );
		await expect(
			page.getByRole( 'table', { name: 'Items sorted per day' } )
		).toContainText( 'Comments' );
		await expect(
			page.getByRole( 'group', { name: 'Period' } )
		).toBeVisible();
		await screenshot( page, '05-dashboard' );
	} );
} );

test.describe( 'Without review_sortcapy', () => {
	const username = `editor${ Date.now().toString( 36 ) }`;
	const password = 'e2e-editor-password-123';
	let userId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		const user = await requestUtils.createUser( {
			username,
			email: `${ username }@example.org`,
			password,
			roles: [ 'editor' ],
		} );
		userId = user.id;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'DELETE',
			path: `/wp/v2/users/${ userId }`,
			params: { force: true, reassign: 1 },
		} );
	} );

	async function editorPage( browser: Browser ): Promise< Page > {
		const context = await browser.newContext( VISITOR );
		const page = await context.newPage();
		// bbPress sends a login without redirect_to to the home page.
		await page.goto( '/wp-login.php?redirect_to=%2Fwp-admin%2F' );
		await page.locator( '#user_login' ).fill( username );
		await page.locator( '#user_pass' ).fill( password );
		await Promise.all( [
			page.waitForURL( /wp-admin/ ),
			page.locator( '#wp-submit' ).click(),
		] );
		return page;
	}

	test( 'an editor reaches nothing of SortCapy', async ( { browser } ) => {
		const page = await editorPage( browser );

		await expect(
			page.locator( '#adminmenu #toplevel_page_sortcapy' )
		).toHaveCount( 0 );

		for ( const slug of [ 'sortcapy', 'sortcapy-review' ] ) {
			await page.goto( `/wp-admin/admin.php?page=${ slug }` );
			await expect( page.locator( 'body' ) ).toContainText(
				'Sorry, you are not allowed to access this page.'
			);
			await expect( page.locator( '#sortcapy-root' ) ).toHaveCount( 0 );
		}

		// Editors moderate comments, but see no SortCapy tools there.
		await page.goto( '/wp-admin/edit-comments.php' );
		await expect( page.locator( '#the-comment-list' ) ).toBeVisible();
		await expect( page.locator( 'th.column-sortcapy' ) ).toHaveCount( 0 );
		await expect(
			page.locator(
				'#bulk-action-selector-top option[value="sortcapy_confirm"]'
			)
		).toHaveCount( 0 );
		await expect( page.locator( '#sortcapy_label' ) ).toHaveCount( 0 );

		// The REST routes refuse a logged-in editor with a valid REST nonce.
		const nonce = await (
			await page.request.get(
				'/wp-admin/admin-ajax.php?action=rest-nonce',
				{ timeout: 30_000 }
			)
		).text();
		expect( nonce ).toMatch( /^[0-9a-f]{10}$/ );
		for ( const path of [ 'review', 'decisions', 'stats' ] ) {
			const response = await page.request.get(
				`/wp-json/sortcapy/v1/${ path }`,
				{ headers: { 'X-WP-Nonce': nonce } }
			);
			expect( response.status(), path ).toBe( 403 );
		}
		const post = await page.request.post( '/wp-json/sortcapy/v1/review', {
			headers: { 'X-WP-Nonce': nonce },
			data: { action: 'confirm', ids: [ 1 ] },
		} );
		expect( post.status() ).toBe( 403 );

		await page.context().close();
	} );
} );
