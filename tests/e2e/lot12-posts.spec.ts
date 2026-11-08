/**
 * Lot 12: the posts source sends the custom fields the owner checks (an ACF
 * field group on posts) and can pick a parent term, then its child.
 *
 * Jev answers come from tests/e2e/fixtures/sortcapy-e2e-jev-mock.php: each
 * question gets the first term whose own name appears in the title or the
 * text. Set SORTCAPY_SCREENSHOTS_DIR to save the screenshots of the lot
 * report (docs/screenshots/lot-12), in English then in French.
 */
import { execFileSync } from 'node:child_process';
import type { Page } from '@playwright/test';
import type { Admin, RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshot, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';

type Term = { id: number; name: string };
type Post = { id: number };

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

const GROUP = 'group_sortcapy_e2e_lot12';

async function resetPosts( requestUtils: RequestUtils, enabled: boolean ) {
	await requestUtils.rest( {
		method: 'POST',
		path: '/sortcapy/v1/sources/posts/reset',
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: '/sortcapy/v1/sources/posts',
		data: { enabled },
	} );
}

/**
 * Opens the Configure dialog of the posts source, tall enough for a plain
 * screenshot (resizing an open dialog would replay its animation).
 *
 * @param admin Admin utils.
 * @param page  Page.
 */
async function openConfigure( admin: Admin, page: Page ) {
	await page.setViewportSize( { width: 1440, height: 2000 } );
	await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
	await page
		.getByTestId( 'sortcapy-source-posts' )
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

test.describe( 'Lot 12: custom fields and parent then child terms', () => {
	const stamp = Date.now().toString( 36 );
	const terms: Term[] = [];

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', api_key: VALID_KEY },
		} );
		// An ACF field group on posts: a text field and an e-mail field.
		wp(
			'eval',
			`acf_import_field_group( array( 'key' => '${ GROUP }', 'title' => 'Event details', 'fields' => array( array( 'key' => 'field_sortcapy_e2e_venue', 'name' => 'venue', 'label' => 'Venue', 'type' => 'text' ), array( 'key' => 'field_sortcapy_e2e_contact', 'name' => 'organiser_email', 'label' => 'Organiser', 'type' => 'email' ) ), 'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ) ) );`
		);
		const music = await requestUtils.rest< Term >( {
			method: 'POST',
			path: '/wp/v2/categories',
			data: {
				name: `Music ${ stamp }`,
				description: 'Concerts and records.',
			},
		} );
		const jazz = await requestUtils.rest< Term >( {
			method: 'POST',
			path: '/wp/v2/categories',
			data: { name: `Jazz ${ stamp }`, parent: music.id },
		} );
		const travel = await requestUtils.rest< Term >( {
			method: 'POST',
			path: '/wp/v2/categories',
			data: { name: `Travel ${ stamp }` },
		} );
		terms.push( music, jazz, travel );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		wp(
			'eval',
			`$group = acf_get_field_group( '${ GROUP }' ); if ( $group ) { acf_delete_field_group( $group['ID'] ); }`
		);
		for ( const term of [ ...terms ].reverse() ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/categories/${ term.id }`,
				params: { force: true },
			} );
		}
		await resetPosts( requestUtils, false );
	} );

	test( 'the Configure dialog offers custom fields and the parent then child choice', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await resetPosts( requestUtils, true );
		const dialog = await openConfigure( admin, page );

		const venue = dialog.getByRole( 'checkbox', {
			name: 'Venue (ACF: venue)',
		} );
		await expect( venue ).not.toBeChecked();
		await expect(
			dialog.getByRole( 'checkbox', { name: /Organiser/ } )
		).toHaveCount( 0 );
		await expect(
			dialog.getByText(
				/classified about 30 seconds after it is published/
			)
		).toBeVisible();

		await venue.check();
		await dialog.getByLabel( 'Term choice' ).click();
		await page
			.getByRole( 'option', { name: 'Parent term, then its child' } )
			.click();
		await shot( page, 'en-01-configure-custom-fields' );

		await dialog.getByRole( 'button', { name: 'Save' } ).click();
		await expect( dialog ).toHaveCount( 0 );

		const sources = await requestUtils.rest< {
			sources: Array< {
				id: string;
				settings: {
					options: Record< string, unknown >;
					categories: Array< { label: string } >;
				};
			} >;
		} >( { path: '/sortcapy/v1/sources' } );
		const posts = sources.sources.find( ( item ) => item.id === 'posts' );
		expect( posts?.settings.options.term_choice ).toBe( 'hierarchical' );
		expect( posts?.settings.options.meta_fields ).toEqual( [ 'venue' ] );
		expect(
			posts?.settings.categories.map( ( category ) => category.label )
		).toContain( `Music ${ stamp } › Jazz ${ stamp }` );

		// Unchecking the last field is allowed: nothing has to be sent.
		const again = await openConfigure( admin, page );
		await expect(
			again.getByTestId( 'sortcapy-derived-categories' )
		).toContainText( `Music ${ stamp } › Jazz ${ stamp }` );
		await shot( page, 'en-02-parent-then-child-terms' );
		const checked = again.getByRole( 'checkbox', {
			name: 'Venue (ACF: venue)',
		} );
		await expect( checked ).toBeEnabled();
		await checked.uncheck();
		await expect( checked ).not.toBeChecked();
	} );

	test( 'a post with custom fields is classified once its fields are saved', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await resetPosts( requestUtils, true );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/posts',
			data: {
				options: {
					term_choice: 'hierarchical',
					meta_fields: [ 'venue' ],
				},
			},
		} );
		const post = await requestUtils.rest< Post >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: {
				title: `Music ${ stamp }: a Jazz ${ stamp } night`,
				content:
					'Doors open at 8 pm, write to booking@lesunset.example.',
				status: 'draft',
			},
		} );
		wp(
			'eval',
			`update_post_meta( ${ post.id }, 'venue', 'Le Sunset, rue des Lombards' );`
		);
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/posts/${ post.id }`,
			data: { status: 'publish' },
		} );

		// Nothing is decided yet: the attempt is queued 30 seconds later.
		const output = wp(
			'sortcapy',
			'classify',
			'posts',
			String( post.id ),
			'--state'
		);
		const state = JSON.parse(
			output.slice( output.indexOf( '[' ), output.lastIndexOf( ']' ) + 1 )
		) as Array< { state: { fields?: Record< string, string > } } >;
		expect( state[ 0 ]?.state.fields ).toEqual( {
			Venue: 'Le Sunset, rue des Lombards',
		} );

		wp(
			'eval',
			`do_action( 'sortcapy_classify', 'posts', ${ post.id } );`
		);

		await admin.visitAdminPage( 'edit.php' );
		const row = page.locator( `#post-${ post.id }` );
		await expect( row ).toContainText(
			`Music ${ stamp } › Jazz ${ stamp }`
		);
		await screenshot( page, 'en-03-posts-column' );

		await requestUtils.rest( {
			method: 'DELETE',
			path: `/wp/v2/posts/${ post.id }`,
			params: { force: true },
		} );
	} );

	test( 'the new settings are in French', async ( {
		admin,
		context,
		page,
		requestUtils,
	} ) => {
		await resetPosts( requestUtils, true );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/posts',
			data: {
				options: {
					term_choice: 'hierarchical',
					meta_fields: [ 'venue' ],
				},
			},
		} );
		await context.addCookies( [
			{
				name: 'sortcapy_e2e_locale',
				value: 'fr_FR',
				url: process.env.WP_BASE_URL ?? 'http://localhost:8889',
			},
		] );
		const dialog = await openConfigure( admin, page );

		await expect(
			dialog.getByText( 'Champs personnalisés' )
		).toBeVisible();
		await expect(
			dialog.getByRole( 'combobox', { name: 'Choix du terme' } )
		).toHaveText( 'Terme parent, puis son enfant' );
		await shot( page, 'fr-01-configure-custom-fields' );
	} );
} );
