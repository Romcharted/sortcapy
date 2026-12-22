/**
 * Non-regression of wp-admin: SortCapy's styles must not change anything
 * outside #sortcapy-root, and its assets load on SortCapy pages only.
 */
import type { Page } from '@playwright/test';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect } from './fixtures';

/**
 * Turns SortCapy on or off by its file. requestUtils.activatePlugin() finds a
 * plugin by its name in kebab case, and the REST API escapes the "&" of
 * "SortCapy – Smart Anti-Spam & Form Sorting": the file is stable.
 *
 * @param requestUtils Request utils.
 * @param status       "active" or "inactive".
 */
async function setSortCapy(
	requestUtils: RequestUtils,
	status: 'active' | 'inactive'
) {
	await requestUtils.rest( {
		method: 'PUT',
		path: '/wp/v2/plugins/sortcapy/sortcapy',
		data: { status },
	} );
}

/** wp-admin elements to compare, outside the plugin root. */
const ELEMENTS = {
	body: 'body',
	adminMenu: '#adminmenu',
	adminMenuLink: '#adminmenu a.menu-top',
	// A menu item with sub-pages is .wp-has-current-submenu, not .current.
	adminMenuCurrent:
		'#adminmenu li.current > a.menu-top, #adminmenu li.wp-has-current-submenu > a.menu-top',
	adminSubmenuCurrent: '#adminmenu .wp-submenu li.current > a',
	adminBar: '#wpadminbar',
	adminBarLink: '#wp-admin-bar-site-name > a',
	notice: '#sortcapy-e2e-notice',
	noticeText: '#sortcapy-e2e-notice p',
	footer: '#wpfooter',
};

/** Properties compared on each element. */
const PROPERTIES = [
	'font-family',
	'font-size',
	'font-weight',
	'line-height',
	'letter-spacing',
	'color',
	'background-color',
	'border-top-width',
	'border-left-width',
	'border-left-style',
	'border-left-color',
	'border-radius',
	'box-shadow',
	'box-sizing',
	'display',
	'position',
	'margin-top',
	'margin-left',
	'padding-top',
	'padding-left',
	'width',
];

type Snapshot = Record< string, Record< string, string > | null >;

function snapshot( page: Page, elements: Record< string, string > ) {
	return page.evaluate(
		( [ selectors, properties ] ) => {
			const result: Snapshot = {};
			for ( const [ key, selector ] of Object.entries( selectors ) ) {
				const element = document.querySelector( selector );
				if ( ! element ) {
					result[ key ] = null;
					continue;
				}
				const computed = getComputedStyle( element );
				result[ key ] = Object.fromEntries(
					properties.map( ( name ) => [
						name,
						computed.getPropertyValue( name ),
					] )
				);
			}
			return result;
		},
		[ elements, PROPERTIES ] as const
	);
}

test.describe( 'wp-admin isolation', () => {
	test( 'SortCapy styles do not touch the menu, the admin bar or notices', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'admin.php',
			'page=sortcapy&sortcapy-e2e-notice=1'
		);
		await expect(
			page
				.getByTestId( 'sortcapy-overview' )
				.or( page.getByTestId( 'sortcapy-welcome' ) )
		).toBeVisible();

		// The notice is placed by WordPress before the plugin root.
		const notice = page.locator( ELEMENTS.notice );
		await expect( notice ).toBeVisible();
		expect(
			await notice.evaluate( ( element ) =>
				element.closest( '#sortcapy-root' )
			)
		).toBeNull();

		const stylesheet = page.locator( 'link#sortcapy-admin-css' );
		await expect( stylesheet ).toHaveCount( 1 );
		const withPlugin = await snapshot( page, ELEMENTS );
		const cardRadius = () =>
			page
				.locator( '[data-slot="card"]' )
				.first()
				.evaluate(
					( element ) =>
						getComputedStyle( element ).borderTopLeftRadius
				);
		const styledRadius = await cardRadius();

		await stylesheet.evaluate( ( link ) => link.remove() );

		// Sanity check: removing the stylesheet does change the plugin UI…
		expect( await cardRadius() ).not.toBe( styledRadius );
		// …but nothing in wp-admin.
		expect( await snapshot( page, ELEMENTS ) ).toEqual( withPlugin );
		for ( const [ key, value ] of Object.entries( withPlugin ) ) {
			expect( value, `${ key } was not found` ).not.toBeNull();
		}
	} );

	test( 'the dashboard looks the same with and without SortCapy', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const elements = { ...ELEMENTS };
		delete ( elements as Partial< typeof ELEMENTS > ).notice;
		delete ( elements as Partial< typeof ELEMENTS > ).noticeText;

		await admin.visitAdminPage( 'index.php', 'sortcapy-e2e-notice=1' );
		const active = await snapshot( page, {
			...elements,
			notice: ELEMENTS.notice,
		} );
		expect(
			active.notice,
			'the fixture notice is displayed'
		).not.toBeNull();

		await setSortCapy( requestUtils, 'inactive' );
		try {
			await admin.visitAdminPage( 'index.php', 'sortcapy-e2e-notice=1' );
			const inactive = await snapshot( page, {
				...elements,
				notice: ELEMENTS.notice,
			} );
			expect( inactive ).toEqual( active );
		} finally {
			await setSortCapy( requestUtils, 'active' );
		}
	} );

	test( 'assets are only loaded on SortCapy pages', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'index.php' );
		await expect( page.locator( 'link#sortcapy-admin-css' ) ).toHaveCount(
			0
		);
		await expect( page.locator( 'script#sortcapy-admin-js' ) ).toHaveCount(
			0
		);
		await expect( page.locator( '#sortcapy-root' ) ).toHaveCount( 0 );

		for ( const slug of [
			'sortcapy',
			'sortcapy-review',
			'sortcapy-sources',
			'sortcapy-settings',
		] ) {
			await admin.visitAdminPage( 'admin.php', `page=${ slug }` );
			await expect(
				page.locator( 'link#sortcapy-admin-css' )
			).toHaveCount( 1 );
			await expect(
				page.locator( 'script#sortcapy-admin-js' )
			).toHaveCount( 1 );
		}
	} );

	for ( const list of [
		{ name: 'Comments', path: 'edit-comments.php', header: 'author' },
		{ name: 'posts', path: 'edit.php', header: 'title' },
		{ name: 'Users', path: 'users.php', header: 'username' },
	] ) {
		test( `the ${ list.name } screen looks the same with and without SortCapy`, async ( {
			admin,
			page,
			requestUtils,
		} ) => {
			const elements = { ...ELEMENTS };
			delete ( elements as Partial< typeof ELEMENTS > ).notice;
			delete ( elements as Partial< typeof ELEMENTS > ).noticeText;
			// The list table itself gains a column and longer bulk actions, which
			// changes widths: the comparison covers the rest of wp-admin, plus the
			// typography of the table header.
			const screen = {
				...elements,
				listHeader: `table.wp-list-table thead th.column-${ list.header }`,
			};

			await admin.visitAdminPage( list.path );
			// The column is styled by a small inline stylesheet, never by the app.
			await expect(
				page.locator( 'link#sortcapy-admin-css' )
			).toHaveCount( 0 );
			await expect(
				page.locator( 'thead th.column-sortcapy' )
			).toHaveCount( 1 );
			const active = await snapshot( page, screen );
			delete active.listHeader?.width;

			await setSortCapy( requestUtils, 'inactive' );
			try {
				await admin.visitAdminPage( list.path );
				await expect(
					page.locator( 'th.column-sortcapy' )
				).toHaveCount( 0 );
				const inactive = await snapshot( page, screen );
				delete inactive.listHeader?.width;
				expect( active.listHeader ).not.toBeNull();
				expect( inactive ).toEqual( active );
			} finally {
				await setSortCapy( requestUtils, 'active' );
			}
		} );
	}

	for ( const screen of [ 'settings', 'sources', 'review' ] ) {
		test( `the ${ screen } screen leaves the menu, the admin bar and notices untouched`, async ( {
			admin,
			page,
		} ) => {
			await admin.visitAdminPage(
				'admin.php',
				`page=sortcapy-${ screen }&sortcapy-e2e-notice=1`
			);
			await expect(
				page.locator( '#sortcapy-root h1' ).first()
			).toBeVisible();

			const elements = ELEMENTS;
			const stylesheet = page.locator( 'link#sortcapy-admin-css' );
			await expect( stylesheet ).toHaveCount( 1 );
			await expect( page.locator( '#sortcapy-root' ) ).toHaveCount( 1 );
			const withPlugin = await snapshot( page, elements );

			await stylesheet.evaluate( ( link ) => link.remove() );

			expect( await snapshot( page, elements ) ).toEqual( withPlugin );
			for ( const [ key, value ] of Object.entries( withPlugin ) ) {
				expect( value, `${ key } was not found` ).not.toBeNull();
			}
		} );
	}
} );
