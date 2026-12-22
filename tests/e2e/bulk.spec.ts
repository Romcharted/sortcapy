/**
 * A bulk job from the Existing content screen (estimate, start, pause, resume, done)
 * and from WP-CLI.
 *
 * Jev answers come from tests/e2e/fixtures/sortcapy-e2e-jev-mock.php: a post
 * gets the first term whose name appears in its title, and every request is
 * billed by length (0.042 USD per million tokens), so the estimate has a real
 * range. The posts are dated 29 February 2024 so that the selection holds them
 * only. Set SORTCAPY_SCREENSHOTS_DIR to save the screenshots
 * (for example artifacts/screenshots).
 */
import { execFileSync } from 'node:child_process';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshot, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';
const DAY = '2024-02-29';

type Post = { id: number; categories: number[] };
type Term = { id: number; name: string };
type Job = { id: number; status: string };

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
	);
}

async function cancelJobs( requestUtils: RequestUtils ) {
	const { jobs } = await requestUtils.rest< { jobs: Job[] } >( {
		path: '/sortcapy/v1/jobs',
	} );
	for ( const job of jobs ) {
		if ( [ 'running', 'paused', 'failed' ].includes( job.status ) ) {
			await requestUtils.rest( {
				method: 'POST',
				path: `/sortcapy/v1/jobs/${ job.id }/cancel`,
			} );
		}
	}
}

test.use( screenshotOptions );

test.describe( 'Bulk jobs', () => {
	const stamp = Date.now().toString( 36 );
	const terms: Term[] = [];
	const posts: Post[] = [];

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', api_key: VALID_KEY },
		} );
		await cancelJobs( requestUtils );
		// Existing content: created while the posts Source is off.
		for ( const name of [ 'Orchards', 'Harbours' ] ) {
			terms.push(
				await requestUtils.rest< Term >( {
					method: 'POST',
					path: '/wp/v2/categories',
					data: { name: `${ name } ${ stamp }` },
				} )
			);
		}
		for ( let i = 0; i < 12; i++ ) {
			const term = terms[ i % 2 ]!;
			posts.push(
				await requestUtils.rest< Post >( {
					method: 'POST',
					path: '/wp/v2/posts',
					data: {
						title:
							i % 4 === 3
								? `Notes from the week ${ i }`
								: `${ term.name } notebook ${ i }`,
						content: 'A few words about the season. '.repeat(
							1 + ( ( i * 5 ) % 9 )
						),
						status: 'publish',
						date: `${ DAY }T10:${ String( i ).padStart( 2, '0' ) }:00`,
					},
				} )
			);
		}
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/posts/reset',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/posts',
			data: { enabled: false, options: { mode: 'assign' } },
		} );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await cancelJobs( requestUtils );
		for ( const post of posts ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/posts/${ post.id }`,
				params: { force: true },
			} );
		}
		for ( const term of terms ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/categories/${ term.id }`,
				params: { force: true },
			} );
		}
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/posts/reset',
		} );
	} );

	test( 'estimates, starts, pauses, resumes and finishes a posts job', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-bulk' );
		const form = page.getByTestId( 'sortcapy-bulk-new' );
		await expect( form ).toBeVisible();

		await form.getByRole( 'combobox', { name: 'Source' } ).click();
		await page.getByRole( 'option', { name: 'Posts' } ).click();
		// The first and the last day of the period are the same: DAY.
		await form.getByRole( 'button', { name: /^Period/ } ).click();
		const calendar = page.getByRole( 'dialog', { name: 'Period' } );
		await calendar
			.getByRole( 'combobox', { name: 'Year' } )
			.selectOption( '2024' );
		await calendar
			.getByRole( 'combobox', { name: 'Month' } )
			.selectOption( 'February' );
		const day = calendar.getByRole( 'button', {
			name: /February 29, 2024/,
		} );
		await day.click();
		await day.click();
		await expect(
			form.getByRole( 'button', { name: 'Period: Feb 29, 2024' } )
		).toBeVisible();
		await expect(
			form.getByRole( 'combobox', { name: 'Items per request' } )
		).toContainText( '5 (recommended)' );
		await form.getByRole( 'button', { name: 'Estimate the cost' } ).click();

		const estimate = page.getByTestId( 'sortcapy-bulk-estimate' );
		await expect( estimate ).toContainText(
			'12 items selected. Estimated cost:'
		);
		await expect( estimate ).toContainText( 'Measured on 12 of them' );
		await screenshot( page, '01-estimate' );

		await form.getByRole( 'button', { name: 'Check 12 items' } ).click();
		const panel = page.locator( '[data-testid^="sortcapy-bulk-job-"]' );
		await expect( panel ).toBeVisible();
		await panel.getByRole( 'button', { name: 'Pause' } ).click();
		await expect( panel ).toHaveAttribute( 'data-status', 'paused' );
		await expect(
			form.getByText( /A job is already running or paused/ )
		).toBeVisible();
		await screenshot( page, '02-paused' );

		await panel.getByRole( 'button', { name: 'Resume' } ).click();
		// The screen ticks the job until it is done, then lists it.
		await expect( panel ).toHaveCount( 0, { timeout: 30_000 } );
		const history = page.getByRole( 'table', { name: 'Latest jobs' } );
		await expect( history.getByRole( 'row' ).nth( 1 ) ).toContainText(
			'Done'
		);
		await expect( history.getByRole( 'row' ).nth( 1 ) ).toContainText(
			'12 of 12'
		);
		await screenshot( page, '03-done' );

		// The named posts got their term; the others only a suggestion.
		for ( const [ index, post ] of posts.entries() ) {
			const saved = await requestUtils.rest< Post >( {
				path: `/wp/v2/posts/${ post.id }`,
			} );
			const expected = terms[ index % 2 ]!.id;
			if ( index % 4 === 3 ) {
				expect( saved.categories ).not.toContain( expected );
			} else {
				expect( saved.categories ).toContain( expected );
			}
		}

		await admin.visitAdminPage(
			'edit.php',
			`category_name=${ encodeURIComponent(
				terms[ 0 ]!.name.toLowerCase().replace( ' ', '-' )
			) }`
		);
		await expect(
			page.locator( '.column-sortcapy' ).first()
		).toBeVisible();
		await screenshot( page, '04-posts-list' );
	} );

	test( 'the maximum text length is a setting of each source', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
		const card = page.getByTestId( 'sortcapy-source-comments' );
		await card.getByRole( 'button', { name: 'Configure' } ).click();
		const dialog = page.getByRole( 'dialog' );
		const field = dialog.getByRole( 'spinbutton', {
			name: 'Maximum text length',
		} );
		await expect( field ).toHaveValue( '4000' );

		// Out of range: the browser refuses it before anything is sent (the
		// server checks the range too, see BulkPackTest).
		await field.fill( '50' );
		await dialog.getByRole( 'button', { name: 'Save' } ).click();
		await expect( dialog ).toBeVisible();
		expect(
			await field.evaluate(
				( input ) =>
					( input as HTMLInputElement ).validity.rangeUnderflow
			)
		).toBe( true );

		await field.fill( '1000' );
		await screenshot( page, '05-text-length' );
		await dialog.getByRole( 'button', { name: 'Save' } ).click();
		await expect( dialog ).toHaveCount( 0 );

		const sources = await requestUtils.rest< {
			sources: Array< {
				id: string;
				settings: { options: Record< string, unknown > };
			} >;
		} >( { path: '/sortcapy/v1/sources' } );
		expect(
			sources.sources.find( ( item ) => item.id === 'comments' )?.settings
				.options.text_max
		).toBe( 1000 );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/comments',
			data: { options: { text_max: 4000 } },
		} );
	} );

	test( 'WP-CLI estimates and reports jobs', () => {
		const estimate = wp(
			'sortcapy',
			'bulk',
			'start',
			'posts',
			'--status=all',
			`--after=${ DAY }`,
			`--before=${ DAY }`,
			'--include-classified',
			'--estimate-only'
		);
		expect( estimate ).toContain( '12 object(s) selected.' );
		expect( estimate ).toMatch( /Estimate: \$\d/ );

		const status = wp( 'sortcapy', 'bulk', 'status', '--format=csv' );
		expect( status ).toContain( 'posts,done,12,12,0,0' );
	} );
} );
