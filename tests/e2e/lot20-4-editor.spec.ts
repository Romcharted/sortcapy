/**
 * Lot 20.4: the SortCapy panel of the block editor suggests terms for the
 * draft on screen, adds one in a click, saves nothing, and its styles do not
 * touch the editor.
 *
 * Answers come from tests/e2e/fixtures/sortcapy-e2e-jev-mock.php: the first
 * term whose name appears in the title or the text, at 93 %. Set
 * SORTCAPY_SCREENSHOTS_DIR to save the screenshots of the lot report
 * (docs/screenshots/lot-20-4).
 */
import { execFileSync } from 'node:child_process';
import type { Page } from '@playwright/test';
import type {
	Admin,
	Editor,
	RequestUtils,
} from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-playwright-0001';

type Term = { id: number; name: string };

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

/**
 * Turns the posts Source on or off, with its default settings.
 *
 * @param requestUtils Request utils.
 * @param enabled      Whether it is on.
 */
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
 * Sets the OpenRouter key, or removes every key.
 *
 * @param requestUtils Request utils.
 * @param withKey      Whether a valid key is set.
 */
async function setKey( requestUtils: RequestUtils, withKey: boolean ) {
	if ( withKey ) {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { provider: 'openrouter', api_key: VALID_KEY },
		} );
		return;
	}
	await requestUtils.rest( {
		method: 'DELETE',
		path: '/sortcapy/v1/settings/key',
		params: { provider: 'openrouter' },
	} );
}

/**
 * Opens a new post with a title and a paragraph, and the Post tab of the
 * sidebar.
 *
 * @param admin  Admin utils.
 * @param editor Editor utils.
 * @param title  Title.
 * @param text   First paragraph.
 */
async function newPost(
	admin: Admin,
	editor: Editor,
	title: string,
	text: string
) {
	await admin.createNewPost( { title } );
	await editor.insertBlock( {
		name: 'core/paragraph',
		attributes: { content: text },
	} );
	await editor.openDocumentSettingsSidebar();
	// The new paragraph is selected: the sidebar shows the Block tab.
	await editor.page.getByRole( 'tab', { name: 'Post' } ).click();
}

/**
 * The SortCapy panel of the sidebar, opened.
 *
 * @param page Page.
 */
async function panel( page: Page ) {
	const toggle = page.getByRole( 'button', {
		name: 'SortCapy suggestions',
	} );
	await expect( toggle ).toBeVisible();
	if ( ( await toggle.getAttribute( 'aria-expanded' ) ) === 'false' ) {
		await toggle.click();
	}
	return page.locator( '.sortcapy-editor-panel' );
}

async function shot( page: Page, name: string ) {
	if ( process.env.SORTCAPY_SCREENSHOTS_DIR ) {
		await page.waitForTimeout( 300 );
		await page.screenshot( {
			path: `${ process.env.SORTCAPY_SCREENSHOTS_DIR }/${ name }.png`,
		} );
	}
}

test.use( screenshotOptions );

test.describe( 'Lot 20.4: the SortCapy panel of the block editor', () => {
	const stamp = Date.now().toString( 36 );
	const terms: Term[] = [];

	test.beforeAll( async ( { requestUtils } ) => {
		await setKey( requestUtils, true );
		for ( const name of [ 'Astronomy', 'Cooking', 'Gardening' ] ) {
			terms.push(
				await requestUtils.rest< Term >( {
					method: 'POST',
					path: '/wp/v2/categories',
					data: { name: `${ name } ${ stamp }` },
				} )
			);
		}
	} );

	test.afterAll( async ( { requestUtils } ) => {
		for ( const term of terms ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/categories/${ term.id }`,
				params: { force: true },
			} );
		}
		await resetPosts( requestUtils, false );
		await setKey( requestUtils, true );
	} );

	test( 'suggests terms for the draft on screen and adds one in a click, saving nothing', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await resetPosts( requestUtils, true );
		// Tall enough for the panel and the Categories panel in one shot.
		await page.setViewportSize( { width: 1440, height: 1700 } );
		await newPost(
			admin,
			editor,
			`A night of astronomy ${ stamp }`,
			'We watched Jupiter and its moons through a small telescope.'
		);
		const root = await panel( page );
		await expect(
			root.getByText( /About \$0\.0000\d per suggestion\./ )
		).toBeVisible();
		await shot( page, 'en-01-panel' );

		const before = Number(
			wp(
				'db',
				'query',
				'SELECT COUNT(*) FROM wp_sortcapy_decisions',
				'--skip-column-names'
			).trim()
		);

		await root.getByRole( 'button', { name: 'Suggest terms' } ).click();
		await expect( root.getByRole( 'status' ) ).toHaveText(
			/terms? suggested\./
		);
		const list = root.getByRole( 'list', { name: 'Suggested terms' } );
		const first = list.getByRole( 'listitem' ).first();
		await expect( first ).toContainText( `Astronomy ${ stamp }` );
		await expect( first ).toContainText( '93%' );
		await expect( first ).toContainText( 'Best match' );
		await expect( root.getByText( /^Cost: \$0\.0000\d+, / ) ).toBeVisible();
		await shot( page, 'en-02-suggestions' );

		// Asking again for the same content costs nothing (the checked
		// terms are part of what is sent, so this is before adding one).
		await root.getByRole( 'button', { name: 'Suggest terms' } ).click();
		await expect(
			root.getByText( 'Same content as a moment ago: no new request.' )
		).toBeVisible();

		await root
			.getByRole( 'button', {
				name: `Add “Astronomy ${ stamp }” (Category)`,
			} )
			.click();
		const remove = root.getByRole( 'button', {
			name: `Remove “Astronomy ${ stamp }” (Category)`,
		} );
		await expect( remove ).toBeVisible();
		await expect( remove ).toBeFocused();

		// The editor's own Categories panel shows it checked…
		const categories = page.getByRole( 'button', { name: 'Categories' } );
		if (
			( await categories.getAttribute( 'aria-expanded' ) ) === 'false'
		) {
			await categories.click();
		}
		const checkbox = page.getByRole( 'checkbox', {
			name: `Astronomy ${ stamp }`,
		} );
		await expect( checkbox ).toBeChecked();
		await checkbox.scrollIntoViewIfNeeded();
		await shot( page, 'en-03-term-added' );

		// …but nothing is saved, and no decision is stored.
		const postId = await page.evaluate( () =>
			(
				window as unknown as {
					wp: {
						data: {
							select: ( store: string ) => {
								getCurrentPostId: () => number;
								isEditedPostDirty: () => boolean;
							};
						};
					};
				}
			 ).wp.data
				.select( 'core/editor' )
				.getCurrentPostId()
		);
		const saved = await requestUtils.rest< { categories: number[] } >( {
			path: `/wp/v2/posts/${ postId }`,
			params: { context: 'edit' },
		} );
		expect( saved.categories ).not.toContain( terms[ 0 ]?.id );
		const after = Number(
			wp(
				'db',
				'query',
				'SELECT COUNT(*) FROM wp_sortcapy_decisions',
				'--skip-column-names'
			).trim()
		);
		expect( after ).toBe( before );

		// Remove unchecks it again.
		await remove.click();
		await expect(
			page.getByRole( 'checkbox', { name: `Astronomy ${ stamp }` } )
		).not.toBeChecked();

		// Changing the text marks the suggestions as outdated.
		await editor.canvas
			.getByRole( 'document', { name: /Block: Paragraph/ } )
			.first()
			.click();
		await page.keyboard.type( ' Cooking under the stars.' );
		await expect(
			root.getByRole( 'button', { name: 'Suggest again' } )
		).toBeVisible();
	} );

	test( 'without a key the panel explains why and sends nothing', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await resetPosts( requestUtils, true );
		await setKey( requestUtils, false );
		try {
			await page.setViewportSize( { width: 1440, height: 1000 } );
			await newPost(
				admin,
				editor,
				`Gardening ${ stamp }`,
				'Tomatoes need sun.'
			);
			const root = await panel( page );
			await expect(
				root.getByText( 'SortCapy needs an API key to suggest terms.' )
			).toBeVisible();
			await expect(
				root.getByRole( 'link', { name: 'Open SortCapy settings' } )
			).toHaveAttribute( 'href', /page=sortcapy-settings/ );
			await expect(
				root.getByRole( 'button', { name: 'Suggest terms' } )
			).toBeDisabled();
			await shot( page, 'en-04-no-key' );
		} finally {
			await setKey( requestUtils, true );
		}
	} );

	test( 'the panel is not loaded when its setting is off', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await resetPosts( requestUtils, true );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/posts',
			data: { options: { editor: false } },
		} );
		await admin.createNewPost( { title: `Off ${ stamp }` } );
		await expect( page.locator( 'script#sortcapy-editor-js' ) ).toHaveCount(
			0
		);
		await expect( page.locator( 'link#sortcapy-editor-css' ) ).toHaveCount(
			0
		);
		await expect( page.locator( '#sortcapy-root' ) ).toHaveCount( 0 );
	} );

	test( 'the editor looks the same with and without the panel', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		/** Editor elements outside the panel, in the page and the canvas. */
		const outside = {
			header: '.editor-header',
			headerButton: '.editor-header button',
			sidebarTab: '.editor-sidebar__panel-tabs button',
			panelToggle: '.components-panel__body-toggle',
			categoriesLabel:
				'.editor-post-taxonomies__hierarchical-terms-list label',
			checkbox: '.editor-post-taxonomies__hierarchical-terms-list input',
		};
		const properties = [
			'font-family',
			'font-size',
			'font-weight',
			'line-height',
			'color',
			'background-color',
			'border-top-width',
			'border-radius',
			'box-shadow',
			'box-sizing',
			'margin-top',
			'padding-top',
			'padding-left',
			'width',
			'height',
		];
		const snapshot = async () => {
			const page_ = await page.evaluate(
				( [ selectors, names ] ) =>
					Object.fromEntries(
						Object.entries( selectors ).map(
							( [ key, selector ] ) => {
								const element =
									document.querySelector( selector );
								if ( ! element ) {
									return [ key, null ];
								}
								const computed = getComputedStyle( element );
								return [
									key,
									Object.fromEntries(
										names.map( ( name ) => [
											name,
											computed.getPropertyValue( name ),
										] )
									),
								];
							}
						)
					),
				[ outside, properties ] as const
			);
			const title = await editor.canvas
				.locator( '.editor-post-title' )
				.evaluate( ( element, names ) => {
					const computed = getComputedStyle( element );
					return Object.fromEntries(
						names.map( ( name ) => [
							name,
							computed.getPropertyValue( name ),
						] )
					);
				}, properties );
			const canvasStyles = await editor.canvas
				.locator( 'link[id^="sortcapy"], style[id^="sortcapy"]' )
				.count();
			return { page: page_, title, canvasStyles };
		};

		await page.setViewportSize( { width: 1440, height: 1000 } );
		const open = async () => {
			await newPost( admin, editor, `Styles ${ stamp }`, 'Same text.' );
			const categories = page.getByRole( 'button', {
				name: 'Categories',
			} );
			if (
				( await categories.getAttribute( 'aria-expanded' ) ) === 'false'
			) {
				await categories.click();
			}
		};

		await resetPosts( requestUtils, true );
		await open();
		await expect( page.locator( 'link#sortcapy-editor-css' ) ).toHaveCount(
			1
		);
		await panel( page );
		const withPanel = await snapshot();

		await resetPosts( requestUtils, false );
		await open();
		await expect( page.locator( 'link#sortcapy-editor-css' ) ).toHaveCount(
			0
		);
		const without = await snapshot();

		expect(
			withPanel.canvasStyles,
			'no SortCapy style in the canvas'
		).toBe( 0 );
		expect( withPanel ).toEqual( without );
		for ( const [ key, value ] of Object.entries( withPanel.page ) ) {
			expect( value, `${ key } was not found` ).not.toBeNull();
		}
	} );
} );
