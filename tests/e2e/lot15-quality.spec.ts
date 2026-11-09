/**
 * Lot 15: calibration, model versions, labelled data export, daily
 * statistics and the sortcapy/classify-text ability, end to end.
 *
 * The decisions, the human feedback and the model change come from
 * tests/e2e/fixtures/lot15-quality.php (see its header for the figures).
 * Model answers come from tests/e2e/fixtures/sortcapy-e2e-jev-mock.php
 * ("replica" is spam). Set SORTCAPY_SCREENSHOTS_DIR to save the screenshots
 * of the lot report (docs/screenshots/lot-15), in English then in French.
 */
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import type { Page } from '@playwright/test';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshot, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';
const FIXTURE =
	'wp-content/plugins/sortcapy/tests/e2e/fixtures/lot15-quality.php';
const SITE = process.env.WP_BASE_URL ?? 'http://localhost:8889';

const COLUMNS = [
	'decision_id',
	'decided_at',
	'feedback_at',
	'source',
	'object_type',
	'context',
	'provider',
	'model',
	'prompt_version',
	'predicted',
	'confidence',
	'status',
	'applied_action',
	'human_label',
	'is_correct',
	'feedback_type',
	'cost_nanos',
	'latency_ms',
];
const FORBIDDEN = [
	'text',
	'object_id',
	'object_hash',
	'answers',
	'user_id',
	'reviewed_by',
];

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

function fixture( task: string ): Record< string, unknown > {
	return JSON.parse(
		wp( 'eval-file', FIXTURE, task ).replace( /^[^{]*/, '' )
	) as Record< string, unknown >;
}

async function resetComments( requestUtils: RequestUtils ) {
	await requestUtils.rest( {
		method: 'POST',
		path: '/sortcapy/v1/sources/comments/reset',
	} );
}

async function openQuality(
	page: Page,
	admin: {
		visitAdminPage: ( path: string, query: string ) => Promise< void >;
	}
) {
	await admin.visitAdminPage( 'admin.php', 'page=sortcapy-quality' );
	await expect( page.getByTestId( 'sortcapy-calibration' ) ).toBeVisible();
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

test.describe( 'Lot 15: quality', () => {
	// The French screens show what the tests before them changed.
	test.describe.configure( { mode: 'serial' } );

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', api_key: VALID_KEY },
		} );
		await resetComments( requestUtils );
		const setup = fixture( 'setup' );
		expect( setup.feedback ).toBe( 70 );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		fixture( 'teardown' );
		await resetComments( requestUtils );
	} );

	test( 'the calibration suggests thresholds and applies them after a preview', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await openQuality( page, admin );
		const card = page.getByTestId( 'sortcapy-calibration' );
		await expect( card ).toContainText( '70 checked answers' );
		const spam = card.getByRole( 'row', { name: /^Spam/ } );
		await expect( spam ).toContainText( '70%' );
		await expect( spam ).toContainText(
			'35 of 35 checked answers right at or above it'
		);
		await expect(
			card.getByRole( 'row', { name: /^Review threshold/ } )
		).toContainText( 'more checked answers needed' );
		await screenshot( page, 'en-01-calibration' );

		await card
			.getByRole( 'button', { name: 'Apply the suggestion…' } )
			.click();
		const dialog = page.getByTestId( 'sortcapy-apply-thresholds' );
		await expect( dialog.getByTestId( 'sortcapy-big-drop' ) ).toContainText(
			'Automatic threshold of “Spam”: from 85% to 70%.'
		);
		await expect(
			dialog.getByTestId( 'sortcapy-threshold-preview' )
		).toContainText( 'Acted on automatically' );
		await shot( page, 'en-02-apply-preview' );

		await dialog
			.getByRole( 'button', { name: 'Apply these thresholds' } )
			.click();
		await expect( dialog ).toBeHidden();
		await expect( card ).toContainText(
			'The thresholds already follow the suggestion.'
		);
		const sources = ( await requestUtils.rest( {
			path: '/sortcapy/v1/sources',
		} ) ) as {
			sources: Array< {
				id: string;
				settings: { category_thresholds: Record< string, number > };
			} >;
		};
		expect(
			sources.sources.find( ( source ) => source.id === 'comments' )
				?.settings.category_thresholds
		).toEqual( { spam: 0.7 } );
	} );

	test( 'the source settings show the category threshold', async ( {
		admin,
		page,
	} ) => {
		await page.setViewportSize( { width: 1440, height: 1600 } );
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
		await page
			.getByTestId( 'sortcapy-source-comments' )
			.getByRole( 'button', { name: 'Configure' } )
			.click();
		const thresholds = page.getByTestId( 'sortcapy-category-thresholds' );
		await expect( thresholds ).toHaveAttribute( 'open', '' );
		await expect( thresholds.getByLabel( 'Spam (%)' ) ).toHaveValue( '70' );
		await expect( thresholds.getByLabel( 'Legitimate (%)' ) ).toHaveValue(
			''
		);
		await thresholds.scrollIntoViewIfNeeded();
		await shot( page, 'en-03-configure-category-threshold' );
	} );

	test( 'model versions are compared before and after the change', async ( {
		admin,
		page,
	} ) => {
		await openQuality( page, admin );
		const card = page.getByTestId( 'sortcapy-model-versions' );
		await expect( card ).toContainText( 'typesafe/jev-1.13-20260815' );
		await expect( card ).toContainText( 'typesafe/jev-1.14-20261014' );
		const change = card.getByTestId( 'sortcapy-model-change' );
		await expect( change ).toContainText(
			'typesafe/jev-1.13 → typesafe/jev-1.14'
		);
		await expect( change ).toContainText( 'Cost per 1,000 decisions' );
		await expect( change ).toContainText( '≈' );

		await change
			.getByRole( 'button', { name: /Approximate:/ } )
			.first()
			.hover();
		await expect( page.getByRole( 'tooltip' ) ).toContainText(
			'daily statistics'
		);
		await card.scrollIntoViewIfNeeded();
		await shot( page, 'en-04-model-versions' );
	} );

	test( 'the dashboard reads the daily statistics, latency marked ≈', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		const latency = page.getByTestId( 'sortcapy-stat-latency' );
		await expect( latency ).toContainText( '≈' );
		await latency.getByRole( 'button', { name: /Approximate:/ } ).focus();
		await expect( page.getByRole( 'tooltip' ) ).toBeVisible();
		await shot( page, 'en-05-dashboard-latency' );
	} );

	test( 'the labelled data downloads without any text', async ( {
		admin,
		page,
	} ) => {
		await openQuality( page, admin );
		const card = page.getByTestId( 'sortcapy-export' );
		await card.scrollIntoViewIfNeeded();
		await screenshot( page, 'en-06-quality-page' );

		// The other specs leave feedback on other sources: only Comments.
		await card.getByLabel( 'Source' ).click();
		await page.getByRole( 'option', { name: 'Comments' } ).click();
		const csvDownload = page.waitForEvent( 'download' );
		await card.getByTestId( 'sortcapy-export-download' ).click();
		const csv = await csvDownload;
		expect( csv.suggestedFilename() ).toMatch(
			/^sortcapy-labelled-\d{4}-\d{2}-\d{2}-comments\.csv$/
		);
		const lines = readFileSync( ( await csv.path() ) ?? '', 'utf8' )
			.trim()
			.split( '\n' );
		const header = ( lines[ 0 ] ?? '' ).split( ',' );
		expect( header ).toEqual( COLUMNS );
		for ( const column of FORBIDDEN ) {
			expect( header ).not.toContain( column );
		}
		expect( lines ).toHaveLength( 71 );

		await card.getByLabel( 'Format' ).click();
		await page.getByRole( 'option', { name: 'JSON' } ).click();
		const jsonDownload = page.waitForEvent( 'download' );
		await card.getByTestId( 'sortcapy-export-download' ).click();
		const json = await jsonDownload;
		const rows = JSON.parse(
			readFileSync( ( await json.path() ) ?? '', 'utf8' )
		) as Array< Record< string, unknown > >;
		expect( rows ).toHaveLength( 70 );
		const first = rows[ 0 ] ?? {};
		expect( Object.keys( first ) ).toEqual( COLUMNS );
		for ( const column of FORBIDDEN ) {
			expect( first ).not.toHaveProperty( column );
		}
	} );

	test( 'the classify-text ability answers without changing the site', async ( {
		requestUtils,
	} ) => {
		const before = wp(
			'db',
			'query',
			'SELECT COUNT(*) FROM wp_sortcapy_decisions',
			'--skip-column-names'
		);
		const result = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wp-abilities/v1/abilities/sortcapy/classify-text/run',
			data: {
				input: {
					text: 'Cheap replica watches, visit my shop',
					source: 'comments',
				},
			},
		} ) ) as { label: string; status: string; action: string };
		expect( result.label ).toBe( 'spam' );
		expect( result.action ).toBe( 'spam' );
		expect(
			wp(
				'db',
				'query',
				'SELECT COUNT(*) FROM wp_sortcapy_decisions',
				'--skip-column-names'
			)
		).toBe( before );

		// Not read-only: WordPress refuses GET, so the text never goes in a URL.
		let code = '';
		try {
			const refused = ( await requestUtils.rest( {
				method: 'GET',
				path: '/wp-abilities/v1/abilities/sortcapy/classify-text/run',
				params: { 'input[text]': 'x', 'input[source]': 'comments' },
			} ) ) as { code?: string };
			code = refused.code ?? '';
		} catch ( error ) {
			code = JSON.stringify( error );
		}
		expect( code ).toContain( 'rest_ability_invalid_method' );
	} );

	test( 'the quality screens are in French', async ( {
		admin,
		context,
		page,
	} ) => {
		await context.addCookies( [
			{ name: 'sortcapy_e2e_locale', value: 'fr_FR', url: SITE },
		] );
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-quality' );
		await expect(
			page.getByRole( 'heading', { name: 'Qualité' } )
		).toBeVisible();
		await expect(
			page.getByTestId( 'sortcapy-calibration' )
		).toContainText( 'Calibration' );
		await expect(
			page.getByTestId( 'sortcapy-model-versions' )
		).toContainText( 'Versions du modèle' );
		await expect( page.getByTestId( 'sortcapy-export' ) ).toContainText(
			'Exporter les données étiquetées'
		);
		await screenshot( page, 'fr-01-quality-page' );

		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		await expect(
			page.getByTestId( 'sortcapy-stat-latency' )
		).toContainText( '≈' );
		await screenshot( page, 'fr-02-dashboard' );
	} );
} );
