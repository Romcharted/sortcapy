/**
 * Gemini Decision 1, the models compared with their prices, and the
 * pause of the calls when the provider refuses the key.
 *
 * Every provider response comes from tests/e2e/fixtures/sortcapy-e2e-jev-mock.php
 * (no request leaves the test site, only fake keys are used). Set
 * SORTCAPY_SCREENSHOTS_DIR=artifacts/screenshots to save the screenshots.
 */
import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';
import type { Browser } from '@playwright/test';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshot, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-2001';
const NO_CREDIT_KEY = 'sk-e2e-nocredit-key-for-playwright-2002';
const GOOGLE_KEY = 'AIza-e2e-valid-key-for-playwright-2003';
const BASE_URL = process.env.WP_BASE_URL ?? 'http://localhost:8889';

interface SettingsResponse {
	provider: string;
	model: string;
	price: number;
	text_limit: number;
	privacy: Record< string, boolean >;
	breaker: { open: boolean; key_refused: boolean; provider: string | null };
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

async function reset( requestUtils: RequestUtils ) {
	for ( const provider of [
		'openrouter',
		'typesafe',
		'vercel',
		'cloudflare',
		'google',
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
		data: {
			provider: 'openrouter',
			model: 'typesafe/jev-1.16',
			privacy: {
				openrouter_zdr: true,
				openrouter_deny_data_collection: true,
			},
		},
	} );
	wpCli( 'option', 'delete', 'sortcapy_api_down_until' );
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

test.describe( 'Gemini Decision 1 and refused keys', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await reset( requestUtils );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await reset( requestUtils );
	} );

	test( 'Gemini Decision 1 on OpenRouter: chosen from the price table, ZDR off with a reason', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );
		await root.getByLabel( 'API key', { exact: true } ).fill( VALID_KEY );

		await root
			.getByRole( 'button', { name: 'Compare all models' } )
			.click();
		const models = root.getByRole( 'table', {
			name: 'Models available on OpenRouter',
		} );
		const gemini = models.locator( 'tr', {
			has: page.getByText( 'google/gemini-decision-1' ),
		} );
		await expect( gemini ).toContainText( '$0.10' );
		await expect( gemini ).toContainText( 'Free' );
		await expect( gemini ).toContainText( '262,144 tokens' );
		await expect( gemini ).toContainText(
			'Not served with zero data retention.'
		);
		for ( const input of [ 'Text', 'Images', 'Audio', 'Video', 'PDF' ] ) {
			await expect(
				gemini.getByText( input, { exact: true } )
			).toBeVisible();
		}
		const jev = models.locator( 'tr', {
			has: page.getByText( 'typesafe/jev-1.16', { exact: true } ),
		} );
		await expect( jev ).toContainText( '$0.042' );
		await expect( jev ).toContainText( 'Recommended' );
		// Gemini Decision 2 runs on Vertex AI too: inside the ZDR routing.
		const second = models.locator( 'tr', {
			has: page.getByText( 'google/gemini-decision-2' ),
		} );
		await expect( second ).toContainText( '$0.10' );
		await expect( second ).not.toContainText(
			'Not served with zero data retention.'
		);

		await root
			.getByRole( 'button', { name: /^Privacy at the provider/ } )
			.click();
		await root
			.getByRole( 'button', { name: /^Price used for estimates/ } )
			.click();
		const zdr = root.getByRole( 'switch', {
			name: 'Zero data retention only',
		} );
		await expect( zdr ).toBeChecked();
		await gemini.getByRole( 'radio' ).click();
		await expect( zdr ).not.toBeChecked();
		await expect( zdr ).toBeDisabled();
		await expect(
			root.getByTestId( 'sortcapy-zdr-turned-off' )
		).toBeVisible();
		await expect(
			root.getByRole( 'switch', { name: 'Deny data collection' } )
		).toBeChecked();
		await expect(
			root.getByLabel(
				'Price of Gemini Decision 1 per million input tokens (USD)'
			)
		).toHaveValue( '0.1' );
		await screenshot( page, '01-openrouter-gemini-selected' );

		// Tested as it would be saved, before saving.
		await root.getByRole( 'button', { name: 'Test connection' } ).click();
		await expect(
			root.getByTestId( 'sortcapy-test-result' )
		).toContainText( 'Answered by google/gemini-decision-1-20261111' );

		await root.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( root.getByText( 'Settings saved.' ) ).toBeVisible();
		const saved = await requestUtils.rest< SettingsResponse >( {
			path: '/sortcapy/v1/settings',
		} );
		expect( saved ).toMatchObject( {
			provider: 'openrouter',
			model: 'google/gemini-decision-1',
			price: 0.1,
			text_limit: 200000,
		} );
		expect( saved.privacy.openrouter_zdr ).toBe( false );
		expect( saved.privacy.openrouter_deny_data_collection ).toBe( true );
		await screenshot( page, '02-openrouter-gemini-saved' );
	} );

	test( 'Google AI Studio: its own key, the free-tier warning and a working test', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );

		await root.getByRole( 'radio', { name: /Google AI Studio/ } ).click();
		await expect(
			root.getByTestId( 'sortcapy-google-data-use' )
		).toContainText(
			'never for a site used in the EEA, Switzerland or the United Kingdom'
		);
		await root
			.getByRole( 'button', { name: 'Compare all models' } )
			.click();
		const models = root.getByRole( 'table', {
			name: 'Models available on Google AI Studio',
		} );
		await expect( models.getByRole( 'radio' ) ).toHaveCount( 2 );
		await expect(
			models.getByRole( 'radio', { name: /^Gemini Decision 1/ } )
		).toBeChecked();

		await root.getByLabel( 'API key', { exact: true } ).fill( GOOGLE_KEY );
		await root.getByRole( 'button', { name: 'Test connection' } ).click();
		await expect(
			root.getByTestId( 'sortcapy-test-result' )
		).toContainText( 'Answered by gemini-decision-1' );
		await screenshot( page, '03-google-ai-studio' );

		await root.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( root.getByText( 'Settings saved.' ) ).toBeVisible();
		expect( await page.content() ).not.toContain( GOOGLE_KEY );
		const saved = await requestUtils.rest< SettingsResponse >( {
			path: '/sortcapy/v1/settings',
		} );
		expect( saved ).toMatchObject( {
			provider: 'google',
			model: 'gemini-decision-1',
		} );
	} );

	test( 'a refused key pauses the calls, says so everywhere, and saving a key resumes them', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', api_key: NO_CREDIT_KEY },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/comments',
			data: { enabled: true },
		} );
		const post = await requestUtils.rest< { id: number; link: string } >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: {
				title: 'Opening hours for the holidays',
				content: 'The shop closes at noon on the 24th.',
				status: 'publish',
				comment_status: 'open',
			},
		} );

		await postAsVisitor(
			browser,
			post.link,
			'Thanks, will you open on the 26th?'
		);

		const comments = await requestUtils.rest< Array< { id: number } > >( {
			path: '/wp/v2/comments',
			params: { post: post.id, status: 'hold', context: 'edit' },
		} );
		expect( comments, 'Held, never approved' ).toHaveLength( 1 );
		let settings = await requestUtils.rest< SettingsResponse >( {
			path: '/sortcapy/v1/settings',
		} );
		expect( settings.breaker ).toMatchObject( {
			open: true,
			key_refused: true,
			provider: 'OpenRouter',
		} );

		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const root = page.locator( '#sortcapy-root' );
		await expect(
			root.getByTestId( 'sortcapy-breaker-alert' )
		).toContainText( 'OpenRouter refused the API key or the account' );
		await screenshot( page, '04-settings-key-refused' );

		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		await expect(
			page
				.locator( '#sortcapy-root' )
				.getByText(
					/OpenRouter refused the API key\. Fix it in Settings\./
				)
		).toBeVisible();
		await expect(
			page.locator( '[data-sortcapy-notice="key-refused"]' )
		).toContainText( 'OpenRouter refused the SortCapy API key or account' );
		await screenshot( page, '05-dashboard-calls-paused' );

		await admin.visitAdminPage( 'site-health.php' );
		const item = page.getByRole( 'button', {
			name: /OpenRouter refused the SortCapy API key/,
		} );
		await expect( item ).toBeVisible( { timeout: 30000 } );
		await item.click();
		await expect(
			page.getByText( /stopped calling it until/ )
		).toBeVisible();
		await screenshot( page, '06-site-health-key-refused' );

		// Saving a key resumes the calls at once.
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		await root.getByRole( 'button', { name: 'Change…' } ).click();
		await root.getByLabel( 'Replace the API key' ).fill( VALID_KEY );
		await root.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( root.getByText( 'Settings saved.' ) ).toBeVisible();
		await expect(
			root.getByTestId( 'sortcapy-breaker-alert' )
		).toHaveCount( 0 );
		settings = await requestUtils.rest< SettingsResponse >( {
			path: '/sortcapy/v1/settings',
		} );
		expect( settings.breaker.open ).toBe( false );
	} );
} );
