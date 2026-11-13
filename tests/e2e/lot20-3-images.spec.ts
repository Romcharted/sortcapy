/**
 * Lot 20.3: images and attachments. A Source's "Send images to the model"
 * option, greyed with the reason for a model that reads no image; a review's
 * photo read in the background by a model that does.
 *
 * Every provider response comes from tests/e2e/fixtures/sortcapy-e2e-jev-mock.php
 * (no request leaves the test site, only fake keys are used): a request with
 * an image whose text holds "sortcapy-e2e-photo" is spam. Customer Reviews
 * for WooCommerce keeps the photo (comment meta `ivole_review_image2`). Set
 * SORTCAPY_SCREENSHOTS_DIR=docs/screenshots/lot-20-3 to save the screenshots.
 */
import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshot, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-2031';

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
 * The last line WP-CLI printed (wp-env adds its own lines).
 *
 * @param output WP-CLI output.
 */
function lastLine( output: string ): string {
	return output.trim().split( '\n' ).pop() ?? '';
}

async function reset( requestUtils: RequestUtils ) {
	await requestUtils.rest( {
		method: 'POST',
		path: '/sortcapy/v1/settings',
		data: {
			provider: 'openrouter',
			model: 'typesafe/jev-1.14',
			privacy: { openrouter_zdr: true },
		},
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: '/sortcapy/v1/sources/woocommerce_reviews',
		data: {
			enabled: false,
			options: { images: false, images_max: 1, images_side: '768' },
		},
	} );
	await requestUtils.rest( {
		method: 'DELETE',
		path: '/sortcapy/v1/settings/key',
		params: { provider: 'openrouter' },
	} );
	wpCli( 'option', 'delete', 'sortcapy_e2e_last_images' );
}

test.describe( 'Lot 20.3: images and attachments', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await reset( requestUtils );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { api_key: VALID_KEY },
		} );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await reset( requestUtils );
	} );

	test( 'with Jev, the option is greyed with the reason', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
		await page
			.getByTestId( 'sortcapy-source-woocommerce_reviews' )
			.getByRole( 'button', { name: 'Configure' } )
			.click();
		const dialog = page.getByRole( 'dialog' );
		const toggle = dialog.getByRole( 'switch', {
			name: 'Send images to the model',
		} );
		await toggle.scrollIntoViewIfNeeded();

		await expect( toggle ).toBeDisabled();
		await expect( dialog.getByRole( 'note' ) ).toContainText(
			'reads images only as a TypeSafe beta, not ready for production'
		);
		await expect(
			dialog.getByRole( 'spinbutton', { name: 'Images per item' } )
		).toBeDisabled();
		await screenshot( page, '01-images-greyed-with-jev' );
	} );

	test( 'the model table says which models get images', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-settings' );
		const table = page
			.locator( '#sortcapy-root' )
			.getByRole( 'table' )
			.first();
		const row = ( id: string ) =>
			table.locator( 'tr', {
				has: page.getByText( id, { exact: true } ),
			} );

		await expect( row( 'typesafe/jev-1.14' ) ).toContainText(
			'SortCapy sends it text only'
		);
		await expect( row( 'google/gemini-decision-1' ) ).toContainText(
			'SortCapy sends it images'
		);
		await table.scrollIntoViewIfNeeded();
		await screenshot( page, '02-models-and-images' );
	} );

	test( 'a review photo goes to Gemini Decision in the background and turns it to spam', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: {
				provider: 'openrouter',
				model: 'google/gemini-decision-1',
				privacy: { openrouter_zdr: false },
			},
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/woocommerce_reviews',
			data: { enabled: true },
		} );

		// The owner turns images on, with the cost in view.
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
		await page
			.getByTestId( 'sortcapy-source-woocommerce_reviews' )
			.getByRole( 'button', { name: 'Configure' } )
			.click();
		const dialog = page.getByRole( 'dialog' );
		const toggle = dialog.getByRole( 'switch', {
			name: 'Send images to the model',
		} );
		await toggle.scrollIntoViewIfNeeded();
		await expect( toggle ).toBeEnabled();
		// Google's figure (280 tokens at "low"), or the mean measured on this
		// site once earlier runs left enough decisions with images.
		await expect( dialog ).toContainText(
			/Each image adds about [\d,]+ input tokens with Gemini Decision 1/
		);
		await toggle.click();
		await expect(
			dialog.getByRole( 'spinbutton', { name: 'Images per item' } )
		).toBeEnabled();
		await screenshot( page, '03-images-option-on' );
		await dialog.getByRole( 'button', { name: 'Save' } ).click();
		await expect( dialog ).toBeHidden();

		// A visitor's review, approved on its text; its photo arrives after.
		const ids = lastLine(
			wpCli(
				'eval',
				[
					"$product = wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'E2E linen shirt' ) );",
					"$_POST['comment_post_ID'] = (string) $product;",
					"$_POST['rating'] = '5';",
					"$comment = wp_new_comment( wp_slash( array( 'comment_post_ID' => $product, 'comment_author' => 'Camille', 'comment_author_email' => 'camille@example.org', 'comment_content' => 'Lovely shirt, see my photo sortcapy-e2e-photo', 'comment_type' => 'review' ) ), true );",
					"$uploads = wp_upload_dir(); $file = $uploads['path'] . '/sortcapy-e2e-photo.jpg'; $image = imagecreatetruecolor( 1200, 900 ); imagejpeg( $image, $file );",
					"$attachment = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'Review photo', 'post_status' => 'inherit' ), $file, $product );",
					"add_comment_meta( $comment, 'ivole_review_image2', $attachment );",
					'echo wp_json_encode( array( $comment, wp_get_comment_status( $comment ) ) );',
				].join( ' ' )
			)
		);
		const [ comment, before ] = JSON.parse( ids ) as [ number, string ];
		expect( before ).toBe( 'approved' );

		// Action Scheduler runs the images pass.
		wpCli(
			'eval',
			"foreach ( as_get_scheduled_actions( array( 'hook' => 'sortcapy_images', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 100 ) ) as $action ) { as_unschedule_action( 'sortcapy_images', $action->get_args(), 'sortcapy' ); do_action( 'sortcapy_images', ...$action->get_args() ); }"
		);

		const after = lastLine(
			wpCli(
				'eval',
				`echo wp_json_encode( array( wp_get_comment_status( ${ comment } ), get_option( 'sortcapy_e2e_last_images' ) ) );`
			)
		);
		const [ status, sent ] = JSON.parse( after ) as [
			string,
			{ host: string; model: string; count: number },
		];
		expect( status ).toBe( 'spam' );
		expect( sent ).toMatchObject( {
			host: 'openrouter.ai',
			model: 'google/gemini-decision-1',
			count: 1,
		} );

		// The review queue says the decision read one image, never shows it.
		const queue = page.waitForResponse(
			( response ) =>
				response.url().includes( 'sortcapy%2Fv1%2Freview' ) ||
				response.url().includes( 'sortcapy/v1/review' )
		);
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-review' );
		await queue;
		// Once loaded, an empty queue offers a shortcut instead of the filters
		// (see lot10-forms.spec.ts).
		await expect( page.getByLabel( 'Loading…' ) ).toHaveCount( 0 );
		const shortcut = page.getByRole( 'button', {
			name: 'See the spam blocked with confidence',
		} );
		const reason = page.locator( '#sortcapy-review-status' );
		if ( await shortcut.isVisible() ) {
			await shortcut.click();
		} else {
			await reason.click();
			await page
				.getByRole( 'option', { name: 'Blocked as spam' } )
				.click();
		}
		await expect( reason ).toContainText( 'Blocked as spam' );
		await page.locator( '#sortcapy-review-source' ).click();
		await page
			.getByRole( 'option', { name: 'WooCommerce product reviews' } )
			.click();
		await expect( page.getByRole( 'listbox' ) ).toHaveCount( 0 );
		await expect(
			page.getByTestId( 'sortcapy-images-sent' ).first()
		).toHaveText( 'Read with 1 image' );
		await screenshot( page, '04-review-read-with-an-image' );
	} );
} );
