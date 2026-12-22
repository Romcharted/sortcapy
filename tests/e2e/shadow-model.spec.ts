/**
 * The shadow model. A second model classifies a sample of the real
 * traffic again in the background, decides nothing, and the Accuracy screen
 * compares both before "Switch to this model".
 *
 * Every provider response comes from tests/e2e/fixtures/sortcapy-e2e-jev-mock.php
 * (no request leaves the test site, only fake keys are used): Gemini Decision
 * answers "ham" to a text holding "sortcapy-e2e-shadow-differs", where Jev
 * says "spam". Set SORTCAPY_SCREENSHOTS_DIR=artifacts/screenshots to save
 * the screenshots.
 */
import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';
import type { Browser, Locator } from '@playwright/test';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshot, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-2021';
const GOOGLE_KEY = 'AIza-e2e-valid-key-for-playwright-2022';
const BASE_URL = process.env.WP_BASE_URL ?? 'http://localhost:8889';

interface ShadowResponse {
	enabled: boolean;
	provider: string | null;
	model: string | null;
	state: string;
	spent_nanos: number;
}

interface SettingsResponse {
	provider: string;
	model: string;
	shadow: ShadowResponse;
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
 * Runs the queued shadow calls now, as Action Scheduler would.
 */
function runShadowQueue(): void {
	wpCli(
		'eval',
		"foreach ( as_get_scheduled_actions( array( 'hook' => 'sortcapy_shadow', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 100 ) ) as $action ) { as_unschedule_action( 'sortcapy_shadow', $action->get_args(), 'sortcapy' ); do_action( 'sortcapy_shadow', ...$action->get_args() ); }"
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

async function reset( requestUtils: RequestUtils ) {
	for ( const provider of [ 'openrouter', 'google' ] ) {
		await requestUtils.rest( {
			method: 'DELETE',
			path: '/sortcapy/v1/settings/key',
			params: { provider },
		} );
	}
	await requestUtils.rest( {
		method: 'POST',
		path: '/sortcapy/v1/settings',
		data: {
			provider: 'openrouter',
			model: 'typesafe/jev-1.16',
			privacy: { openrouter_zdr: true },
			shadow: { enabled: false, sample_rate: 10, monthly_cap: 1 },
		},
	} );
	wpCli(
		'eval',
		'global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}sortcapy_shadow" ); $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE \'sortcapy_shadow_%\'" ); delete_option( \'sortcapy_api_down_until\' );'
	);
}

/**
 * Posts a comment from the post's own form, as a visitor (no cookies).
 *
 * @param browser Browser.
 * @param link    Post URL.
 * @param text    Comment.
 */
async function postAsVisitor( browser: Browser, link: string, text: string ) {
	const context = await browser.newContext( {
		baseURL: BASE_URL,
		storageState: { cookies: [], origins: [] },
	} );
	const page = await context.newPage();
	await page.goto( link );
	await page.locator( '#comment' ).fill( text );
	await page.locator( '#author' ).fill( 'Camille Visitor' );
	await page.locator( '#email' ).fill( 'camille.visitor@example.org' );
	await Promise.all( [
		page.waitForURL( /.+/, { waitUntil: 'load' } ),
		page.locator( '#submit' ).click(),
	] );
	await context.close();
}

test.describe( 'The shadow model', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await reset( requestUtils );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await reset( requestUtils );
	} );

	test( 'a model outside zero data retention is refused as a shadow model, without turning the option off', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { api_key: VALID_KEY },
		} );
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );
		await root.getByRole( 'button', { name: /^Shadow model/ } ).click();
		const card = root.getByTestId( 'sortcapy-shadow-card' );

		await card
			.getByRole( 'switch', { name: 'Compare with a shadow model' } )
			.click();
		await card
			.getByRole( 'combobox', { name: 'Model to compare' } )
			.click();
		await expect(
			root.getByRole( 'option', { name: 'Jev 1.16 (the active model)' } )
		).toBeDisabled();
		await root.getByRole( 'option', { name: 'Gemini Decision 1' } ).click();

		await expect( card.getByTestId( 'sortcapy-shadow-zdr' ) ).toContainText(
			'it also applies to the active model’s calls'
		);
		await expect(
			root.getByRole( 'button', { name: 'Save', exact: true } )
		).toBeDisabled();
		await root
			.getByRole( 'button', { name: /^Privacy at the provider/ } )
			.click();
		await expect(
			root.getByRole( 'switch', { name: 'Zero data retention only' } )
		).toBeChecked();
		await card.scrollIntoViewIfNeeded();
		await screenshot( page, '02-shadow-zdr-refused' );
	} );

	test( 'from the setting to the comparison and the switch', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { api_key: VALID_KEY },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/comments',
			data: { enabled: true },
		} );

		// The setting: Gemini Decision 1 at Google AI Studio, its own key.
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );
		await root.getByRole( 'button', { name: /^Shadow model/ } ).click();
		const card = root.getByTestId( 'sortcapy-shadow-card' );
		await card
			.getByRole( 'switch', { name: 'Compare with a shadow model' } )
			.click();
		await card
			.getByRole( 'combobox', { name: 'Provider of the shadow model' } )
			.click();
		await root.getByRole( 'option', { name: 'Google AI Studio' } ).click();
		await card
			.getByLabel( 'API key for Google AI Studio' )
			.fill( GOOGLE_KEY );
		await card.getByLabel( 'Share of the traffic (%)' ).fill( '100' );
		await expect(
			card.getByTestId( 'sortcapy-shadow-prices' )
		).toContainText(
			'Active model: Jev 1.16, $0.042 per million input tokens. Shadow model: Gemini Decision 1, $0.10.'
		);
		await root.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( root.getByText( 'Settings saved.' ) ).toBeVisible();
		expect( await page.content() ).not.toContain( GOOGLE_KEY );
		let settings = await requestUtils.rest< SettingsResponse >( {
			path: '/sortcapy/v1/settings',
		} );
		expect( settings.provider ).toBe( 'openrouter' );
		expect( settings.shadow ).toMatchObject( {
			enabled: true,
			provider: 'google',
			model: 'gemini-decision-1',
			state: 'active',
		} );
		await card.scrollIntoViewIfNeeded();
		await screenshot( page, '01-settings-shadow-model' );

		// Real traffic: two visitors' comments, decided by Jev at once.
		const post = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: {
				title: 'Winter opening hours',
				content: 'Open every day but Sunday.',
				status: 'publish',
				comment_status: 'open',
			},
		} );
		await postAsVisitor(
			browser,
			post.link,
			'Buy cheap backlinks now, 10000 links for $5 sortcapy-e2e-shadow-differs'
		);
		await postAsVisitor(
			browser,
			post.link,
			'Cheap backlinks for your shop, best price guaranteed'
		);
		const spam = await requestUtils.rest< Array< { id: number } > >( {
			path: '/wp/v2/comments',
			params: { post: post.id, status: 'spam', context: 'edit' },
		} );
		expect(
			spam,
			'Jev decided, the shadow model did nothing yet'
		).toHaveLength( 2 );

		// In the background, Gemini reads both again: nothing changes.
		runShadowQueue();
		const after = await requestUtils.rest< Array< { id: number } > >( {
			path: '/wp/v2/comments',
			params: { post: post.id, status: 'spam', context: 'edit' },
		} );
		expect( after, 'The shadow model decides nothing' ).toHaveLength( 2 );

		// The comparison.
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-quality' );
		const comparison = root.getByTestId( 'sortcapy-shadow-comparison' );
		await expect(
			comparison.getByTestId( 'sortcapy-agreement' )
		).toContainText(
			'Both models put 50.0% of 2 items in the same category'
		);
		const disagreement = comparison.locator( 'tr', {
			has: page.getByText( 'Shadow model said' ),
		} );
		await expect( disagreement ).toHaveCount( 1 );
		await expect(
			comparison.locator( 'tr', {
				has: page.locator( 'code', { hasText: 'ham' } ),
			} )
		).toContainText( '1' );
		await expect(
			comparison.locator( 'tr', {
				has: page.getByText( 'Price per million input tokens' ),
			} )
		).toContainText( '$0.10' );
		await root
			.getByTestId( 'sortcapy-shadow-comparison-card' )
			.scrollIntoViewIfNeeded();
		await elementShot(
			root.getByTestId( 'sortcapy-shadow-comparison-card' ),
			'03-quality-comparison'
		);

		// The switch, after a confirmation.
		await comparison
			.getByRole( 'button', { name: 'Switch to this model' } )
			.click();
		const dialog = root.getByTestId( 'sortcapy-switch-model' );
		await expect( dialog ).toContainText(
			'Jev 1.16 $0.042, Gemini Decision 1 $0.10'
		);
		await expect( dialog ).toContainText(
			'The thresholds stay as they are'
		);
		await elementShot( dialog, '04-switch-dialog' );
		await dialog
			.getByRole( 'button', { name: 'Switch to this model' } )
			.click();
		await expect( root.getByTestId( 'sortcapy-switched' ) ).toBeVisible();
		settings = await requestUtils.rest< SettingsResponse >( {
			path: '/sortcapy/v1/settings',
		} );
		expect( settings ).toMatchObject( {
			provider: 'google',
			model: 'gemini-decision-1',
		} );
		expect( settings.shadow ).toMatchObject( {
			enabled: true,
			provider: 'openrouter',
			model: 'typesafe/jev-1.16',
		} );
		await elementShot(
			root.getByTestId( 'sortcapy-shadow-comparison-card' ),
			'05-quality-switched'
		);

		// The shadow model's spending, apart from the real cost.
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		await expect(
			root.getByTestId( 'sortcapy-stat-shadow-cost' )
		).toContainText( 'for the shadow model this month (cap $1.00)' );
		await screenshot( page, '06-home-shadow-cost' );
	} );
} );
