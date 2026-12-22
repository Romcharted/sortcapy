/**
 * The WordPress AI connector as a fallback for sites without a
 * SortCapy key.
 *
 * The connector is the real "AI Provider for OpenAI" plugin (pinned in
 * .wp-env.test.json); every request it makes is answered by the mu-plugin
 * tests/e2e/fixtures/sortcapy-e2e-openai-mock.php, so nothing reaches
 * api.openai.com. Set SORTCAPY_SCREENSHOTS_DIR to save the screenshots
 * (for example artifacts/screenshots).
 */
import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';
import type { Browser, Locator, Page } from '@playwright/test';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshotOptions } from './fixtures';

/** A key only the OpenAI mock accepts, saved as Settings > Connectors would. */
const CONNECTOR_KEY = 'sk-e2e-openai-valid-for-playwright-0001';
const BASE_URL = process.env.WP_BASE_URL ?? 'http://localhost:8889';
const VISITOR = {
	baseURL: BASE_URL,
	storageState: { cookies: [], origins: [] },
};
const SPAM =
	'Buy cheap backlinks now!!! 10000 links for $5 >>> http://cheap-seo-links.example/buy-now';

type Comment = { id: number; status: string };
type SettingsResponse = {
	provider: string;
	connector: { available: boolean; in_use: boolean; acts_alone: boolean };
};

/**
 * Runs WP-CLI on the test site (execFile: no shell to mangle arguments).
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
 * Removes every SortCapy key: the connector is offered only without one.
 *
 * @param requestUtils Request utils.
 */
async function withoutSortCapyKeys( requestUtils: RequestUtils ) {
	for ( const provider of [
		'openrouter',
		'typesafe',
		'vercel',
		'cloudflare',
	] ) {
		await requestUtils.rest( {
			method: 'DELETE',
			path: '/sortcapy/v1/settings/key',
			params: { provider },
		} );
	}
	await requestUtils.rest( {
		method: 'POST',
		path: '/sortcapy/v1/settings',
		data: { provider: 'openrouter', connector_acts_alone: false },
	} );
}

/**
 * Posts a comment from the post's form, as a visitor.
 *
 * @param browser Browser.
 * @param link    Post URL.
 * @param text    Comment.
 */
async function postAsVisitor( browser: Browser, link: string, text: string ) {
	const context = await browser.newContext( VISITOR );
	const page = await context.newPage();
	await page.goto( link );
	await page.locator( '#comment' ).fill( text );
	await page.locator( '#author' ).fill( 'Visitor' );
	await page.locator( '#email' ).fill( 'visitor@example.org' );
	await Promise.all( [
		page.waitForURL( /.+/, { waitUntil: 'load' } ),
		page.locator( '#submit' ).click(),
	] );
	await context.close();
}

/**
 * Screenshots of an element in English then in French (the Jev mock's
 * sortcapy_e2e_locale cookie), for the documentation.
 *
 * @param page   Page.
 * @param target Element to capture.
 * @param name   File name without the language prefix.
 */
async function shots( page: Page, target: Locator, name: string ) {
	const dir = process.env.SORTCAPY_SCREENSHOTS_DIR;
	if ( ! dir ) {
		return;
	}
	for ( const locale of [ 'en_US', 'fr_FR' ] ) {
		await page
			.context()
			.addCookies( [
				{ name: 'sortcapy_e2e_locale', value: locale, url: BASE_URL },
			] );
		await page.reload();
		await target.waitFor();
		await page.waitForTimeout( 300 );
		await target.screenshot( {
			path: `${ dir }/${ locale.slice( 0, 2 ) }-${ name }.png`,
		} );
	}
	await page
		.context()
		.addCookies( [
			{ name: 'sortcapy_e2e_locale', value: 'en_US', url: BASE_URL },
		] );
	await page.reload();
	await target.waitFor();
}

test.use( screenshotOptions );

test.describe( 'WordPress AI connector', () => {
	// The tests need the AI Client and the OpenAI connector plugin, which
	// requires WordPress 7.0; SortCapy supports 6.9 too (the version matrix
	// runs these tests on both).
	test.skip(
		wpCli(
			'eval',
			'echo function_exists( "wp_ai_client_prompt" ) && in_array( "ai-provider-for-openai/plugin.php", (array) get_option( "active_plugins" ), true ) ? "yes" : "no";'
		).trim() !== 'yes',
		'The OpenAI connector plugin needs WordPress 7.0.'
	);

	let postId = 0;
	let link = '';

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: {
				title: 'Capybaras at the pond',
				content: 'Notes from a quiet afternoon.',
				status: 'publish',
				comment_status: 'open',
			},
		} );
		postId = post.id;
		link = post.link;
		wpCli(
			'option',
			'update',
			'connectors_ai_openai_api_key',
			CONNECTOR_KEY
		);
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await withoutSortCapyKeys( requestUtils );
		wpCli( 'option', 'delete', 'connectors_ai_openai_api_key' );
	} );

	test.beforeEach( async ( { requestUtils } ) => {
		await withoutSortCapyKeys( requestUtils );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/comments',
			data: { enabled: true },
		} );
		wpCli( 'option', 'delete', 'sortcapy_api_down_until' );
	} );

	test( 'the owner turns the connector on, and reads what it changes', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );
		const card = root.getByTestId( 'sortcapy-connector' );

		await root
			.getByRole( 'radio', { name: /WordPress AI connector/ } )
			.click();
		await expect( card ).toContainText(
			'Billed by OpenAI on your account. SortCapy counts the tokens but cannot show a price.'
		);
		await expect( card ).toContainText(
			'Each item SortCapy sorts goes to OpenAI'
		);
		await root.getByRole( 'button', { name: 'Save', exact: true } ).click();

		const status = root.getByTestId( 'sortcapy-connection-status' );
		await expect( status ).toContainText( 'In use' );
		await expect( status ).toContainText( 'OpenAI' );
		const alone = card.getByRole( 'checkbox', {
			name: 'Let the connector act on its own',
		} );
		await expect( alone ).not.toBeChecked();
		await shots( page, card, '02-connector-in-use' );

		await root.getByRole( 'button', { name: 'Test connection' } ).click();
		await expect(
			root.getByTestId( 'sortcapy-test-result' )
		).toContainText( 'gpt-4.1-mini' );
	} );

	test( 'a spam comment only becomes a suggestion until the connector may act alone', async ( {
		browser,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'wp_ai_client' },
		} );

		await postAsVisitor( browser, link, SPAM );
		const held = await requestUtils.rest< Comment[] >( {
			path: '/wp/v2/comments',
			params: { post: postId, status: 'hold', context: 'edit' },
		} );
		expect( held.map( ( comment ) => comment.status ) ).toContain( 'hold' );
		const spam = await requestUtils.rest< Comment[] >( {
			path: '/wp/v2/comments',
			params: { post: postId, status: 'spam', context: 'edit' },
		} );
		expect( spam ).toHaveLength( 0 );

		const settings = await requestUtils.rest< SettingsResponse >( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { connector_acts_alone: true },
		} );
		expect( settings.connector.acts_alone ).toBe( true );

		await postAsVisitor( browser, link, `${ SPAM } (again)` );
		const nowSpam = await requestUtils.rest< Comment[] >( {
			path: '/wp/v2/comments',
			params: { post: postId, status: 'spam', context: 'edit' },
		} );
		expect( nowSpam ).toHaveLength( 1 );
	} );

	test( 'the dashboard says who bills the connector', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'wp_ai_client' },
		} );

		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );

		await expect( page.getByTestId( 'sortcapy-stat-cost' ) ).toContainText(
			'Connector requests: billed by OpenAI on your account'
		);
		await shots(
			page,
			page.getByTestId( 'sortcapy-stat-cost' ),
			'03-dashboard-cost'
		);
	} );

	test( 'a SortCapy key always wins over the connector', async ( {
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'wp_ai_client' },
		} );

		const settings = await requestUtils.rest< SettingsResponse >( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: {
				provider: 'openrouter',
				api_key: 'sk-e2e-valid-key-for-playwright-0001',
			},
		} );

		expect( settings.provider ).toBe( 'openrouter' );
		expect( settings.connector.in_use ).toBe( false );
	} );
} );
