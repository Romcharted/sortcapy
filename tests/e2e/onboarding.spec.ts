/**
 * The first-run setup assistant, the demo mode and the French
 * translation.
 *
 * Provider answers come from the mu-plugin
 * tests/e2e/fixtures/sortcapy-e2e-jev-mock.php (fake keys only). The
 * sortcapy_e2e_locale cookie of the same mu-plugin switches the locale to
 * fr_FR without installing WordPress' language pack. Set
 * SORTCAPY_SCREENSHOTS_DIR to save the screenshots
 * (for example artifacts/screenshots).
 */
import type { Page, Request } from '@playwright/test';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshot, screenshotOptions } from './fixtures';

const VALID_KEY = 'sk-e2e-valid-key-for-onboarding-0011';

test.use( screenshotOptions );

async function resetSite( requestUtils: RequestUtils, onboarding: string ) {
	for ( const provider of [ 'openrouter', 'typesafe', 'vercel' ] ) {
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
			demo: false,
		},
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: '/sortcapy/v1/onboarding',
		data: { status: onboarding },
	} );
}

interface SourceState {
	id: string;
	enabled: boolean;
}

async function enabledSources(
	requestUtils: RequestUtils
): Promise< string[] > {
	const { sources } = await requestUtils.rest< { sources: SourceState[] } >( {
		path: '/sortcapy/v1/sources',
	} );
	return sources
		.filter( ( source ) => source.enabled )
		.map( ( source ) => source.id );
}

/**
 * Turns exactly these Sources on.
 * @param requestUtils
 * @param ids
 */
async function setEnabledSources( requestUtils: RequestUtils, ids: string[] ) {
	const current = await enabledSources( requestUtils );
	for ( const id of new Set( [ ...current, ...ids ] ) ) {
		if ( current.includes( id ) !== ids.includes( id ) ) {
			await requestUtils.rest( {
				method: 'POST',
				path: `/sortcapy/v1/sources/${ id }`,
				data: { enabled: ids.includes( id ) },
			} );
		}
	}
}

/**
 * Requests of the routes the demo answers inside the browser.
 * @param page
 */
function watchDemoRoutes( page: Page ): Request[] {
	const leaked: Request[] = [];
	page.on( 'request', ( request ) => {
		if (
			/sortcapy\/v1\/(stats|review|jobs)/.test(
				decodeURIComponent( request.url() )
			)
		) {
			leaked.push( request );
		}
	} );
	return leaked;
}

test.describe( 'Setup assistant', () => {
	let before: string[] = [];

	test.beforeAll( async ( { requestUtils } ) => {
		before = await enabledSources( requestUtils );
	} );

	test.beforeEach( async ( { requestUtils } ) => {
		await resetSite( requestUtils, 'pending' );
		await setEnabledSources( requestUtils, [] );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		// Leave the test site as the other specs expect it: set up, no key.
		await resetSite( requestUtils, 'skipped' );
		await setEnabledSources( requestUtils, before );
	} );

	test( 'goes from the welcome to sorting that is on, with the keyboard', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		await expect(
			page.getByRole( 'heading', { level: 1, name: 'Set up SortCapy' } )
		).toBeVisible();
		const setup = page.getByTestId( 'sortcapy-setup' );
		await expect(
			setup.locator( 'li[aria-current="step"]' )
		).toContainText( 'Welcome' );
		await expect(
			setup.getByRole( 'checkbox', {
				name: 'Share anonymous usage statistics',
			} )
		).not.toBeChecked();
		await screenshot( page, 'en-01-welcome' );

		// Every step is reached with the keyboard alone.
		await setup.getByTestId( 'sortcapy-setup-start' ).focus();
		await page.keyboard.press( 'Enter' );
		const heading = setup.getByTestId( 'sortcapy-setup-heading' );
		await expect( heading ).toHaveText( 'Connect a provider' );
		await expect( heading ).toBeFocused();
		await expect(
			setup.getByRole( 'radio', { name: /OpenRouter/ } )
		).toBeChecked();
		const links = setup.locator( 'ol a[target="_blank"]' );
		await expect( links ).toHaveCount( 3 );
		for ( const href of await links.evaluateAll( ( items ) =>
			items.map( ( item ) => item.getAttribute( 'href' ) )
		) ) {
			expect( href ).toMatch( /^https:\/\/openrouter\.ai(\/|$)/ );
		}
		await screenshot( page, 'en-02-connect' );
		await expect(
			setup.getByTestId( 'sortcapy-setup-test' )
		).toBeDisabled();
		await setup.getByLabel( 'API key' ).fill( VALID_KEY );
		await page.keyboard.press( 'Enter' );

		await expect( heading ).toHaveText( 'What should be sorted?' );
		await expect( heading ).toBeFocused();
		const comments = setup.getByRole( 'switch', { name: /^Comments/ } );
		await expect( comments ).toBeChecked();
		await expect(
			setup.getByTestId( 'sortcapy-setup-cost' )
		).toContainText( 'ess than' );
		await screenshot( page, 'en-03-protect' );
		await setup.getByTestId( 'sortcapy-setup-next' ).focus();
		await page.keyboard.press( 'Enter' );

		await expect( heading ).toHaveText( 'Sorting is on' );
		await expect( heading ).toBeFocused();
		expect( await enabledSources( requestUtils ) ).toContain( 'comments' );
		await screenshot( page, 'en-04-done' );
		await setup.getByRole( 'button', { name: 'Overview' } ).click();
		await expect( setup ).toHaveCount( 0 );

		// Finished: the assistant does not come back.
		await page.reload();
		await expect( page.getByTestId( 'sortcapy-overview' ) ).toBeVisible();
		await expect( setup ).toHaveCount( 0 );
	} );

	test( 'a wrong key is never saved', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		const setup = page.getByTestId( 'sortcapy-setup' );
		await setup.getByTestId( 'sortcapy-setup-start' ).click();
		await setup.getByLabel( 'API key' ).fill( 'sk-e2e-wrong-key-0011' );
		await setup.getByTestId( 'sortcapy-setup-test' ).click();

		await expect( setup.getByText( 'Connection failed' ) ).toBeVisible();
		await expect(
			setup.getByTestId( 'sortcapy-setup-heading' )
		).toHaveText( 'Connect a provider' );
		const { key } = await requestUtils.rest< {
			key: { has_key: boolean };
		} >( { path: '/sortcapy/v1/settings' } );
		expect( key.has_key ).toBe( false );
	} );

	test( 'the consent to statistics is saved and can be taken back', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const enabled = async () =>
			(
				await requestUtils.rest< { enabled: boolean } >( {
					path: '/sortcapy/v1/usage',
				} )
			).enabled;
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		const box = page.getByRole( 'checkbox', {
			name: 'Share anonymous usage statistics',
		} );
		expect( await enabled() ).toBe( false );
		await page.getByRole( 'button', { name: 'See what is sent' } ).click();
		await expect( page.getByRole( 'dialog' ) ).toContainText(
			'"decisions_7_days"'
		);
		await page.keyboard.press( 'Escape' );
		await box.click();
		await expect.poll( enabled ).toBe( true );
		await expect( box ).toBeEnabled();
		await box.click();
		await expect.poll( enabled ).toBe( false );
	} );

	test( 'the Plugins screen points to it until it is dismissed', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'plugins.php' );
		const notice = page.locator( '[data-sortcapy-notice="setup"]' );
		await expect( notice ).toContainText( 'Finish setting up SortCapy.' );
		await screenshot( page, 'en-07-plugins-notice' );

		await notice.getByRole( 'link', { name: 'Dismiss' } ).click();
		await expect( page ).toHaveURL( /plugins\.php/ );
		await expect( notice ).toHaveCount( 0 );

		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		await expect( page.getByTestId( 'sortcapy-setup' ) ).toBeVisible();
	} );
} );

test.describe( 'Demo mode', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await resetSite( requestUtils, 'pending' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await resetSite( requestUtils, 'skipped' );
	} );

	test( 'shows sample data on every screen and changes nothing', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const post = await requestUtils.rest< { id: number } >( {
			method: 'POST',
			path: '/wp/v2/posts',
			data: { title: 'Demo mode post', status: 'publish' },
		} );
		const comment = await requestUtils.rest< { id: number } >( {
			method: 'POST',
			path: '/wp/v2/comments',
			data: {
				post: post.id,
				content: 'A real comment that the demo must not touch.',
				status: 'hold',
			},
		} );

		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		await page.getByTestId( 'sortcapy-setup-demo' ).click();
		const leaked = watchDemoRoutes( page );

		// The dashboard, with sample figures.
		const banner = page.getByTestId( 'sortcapy-demo-banner' );
		await expect( banner ).toContainText( 'Demo mode: sample data' );
		await expect( page.getByTestId( 'sortcapy-overview' ) ).toBeVisible();
		await screenshot( page, 'en-08-demo-dashboard' );

		// The review queue: a simulated confirmation.
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-review' );
		await expect( banner ).toBeVisible();
		const row = page
			.getByRole( 'listitem' )
			.filter( { hasText: 'Does tip 4 also work' } );
		await expect( row ).toBeVisible();
		await screenshot( page, 'en-09-demo-review' );
		await row.getByRole( 'button', { name: /^Confirm/ } ).click();
		await expect( row ).toHaveCount( 0 );

		// The bulk screen lists a sample job.
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-bulk' );
		await expect( banner ).toBeVisible();
		await expect( page.getByText( 'Latest jobs' ) ).toBeVisible();
		await screenshot( page, 'en-10-demo-bulk' );

		// Sources and Settings stay real, and say so.
		await admin.visitAdminPage(
			'admin.php',
			'page=sortcapy-settings&section=system'
		);
		await expect( banner ).toBeVisible();
		await expect(
			page.getByRole( 'switch', { name: 'Show sample data' } )
		).toBeChecked();
		await screenshot( page, 'en-11-demo-settings' );

		expect(
			leaked.map( ( request ) => request.url() ),
			'demo routes never reach the server'
		).toEqual( [] );
		const after = await requestUtils.rest< { status: string } >( {
			path: `/wp/v2/comments/${ comment.id }`,
			params: { context: 'edit' },
		} );
		expect( after.status ).toBe( 'hold' );

		// Leaving the demo talks to the real API again.
		await page.getByTestId( 'sortcapy-demo-leave' ).click();
		await expect( banner ).toHaveCount( 0 );
		await expect(
			page.getByRole( 'switch', { name: 'Show sample data' } )
		).not.toBeChecked();

		await requestUtils.rest( {
			method: 'DELETE',
			path: `/wp/v2/comments/${ comment.id }`,
			params: { force: true },
		} );
		await requestUtils.rest( {
			method: 'DELETE',
			path: `/wp/v2/posts/${ post.id }`,
			params: { force: true },
		} );
	} );

	test( 'the server refuses the demo while a key exists', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { api_key: VALID_KEY },
		} );
		await admin.visitAdminPage(
			'admin.php',
			'page=sortcapy-settings&section=system'
		);
		await expect(
			page.getByRole( 'switch', { name: 'Show sample data' } )
		).toBeDisabled();
		await expect(
			page.getByText(
				/an API key is set, so SortCapy shows real results/
			)
		).toBeVisible();
	} );
} );

test.describe( 'French', () => {
	test.beforeEach( async ( { context, requestUtils } ) => {
		await resetSite( requestUtils, 'pending' );
		await context.addCookies( [
			{
				name: 'sortcapy_e2e_locale',
				value: 'fr_FR',
				url: process.env.WP_BASE_URL ?? 'http://localhost:8889',
			},
		] );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await resetSite( requestUtils, 'skipped' );
	} );

	test( 'every screen is in French', async ( { admin, page } ) => {
		const root = page.locator( '#sortcapy-root' );

		// PHP strings (menu) and script strings (the app) are both translated.
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
		await expect(
			root.getByRole( 'heading', {
				level: 1,
				name: 'Configurer SortCapy',
			} )
		).toBeVisible();
		await expect(
			root.getByRole( 'navigation', {
				name: 'Étapes de la configuration',
			} )
		).toBeVisible();
		const submenu = page.locator( '#toplevel_page_sortcapy .wp-submenu' );
		await expect(
			submenu.getByRole( 'link', { name: 'Réglages' } )
		).toBeVisible();
		await expect(
			submenu.getByRole( 'link', { name: 'Vue d’ensemble' } )
		).toBeVisible();
		await screenshot( page, 'fr-01-assistant' );

		await root.getByTestId( 'sortcapy-setup-start' ).click();
		await expect(
			root.getByText(
				'Créez un compte OpenRouter gratuit, ou connectez-vous.'
			)
		).toBeVisible();
		await screenshot( page, 'fr-02-key-guide' );

		const screens: Array< [ string, string, string ] > = [
			[ 'sortcapy-review', 'À vérifier', 'fr-03-review' ],
			[ 'sortcapy-sources', 'Intégrations', 'fr-04-sources' ],
			[ 'sortcapy-bulk', 'Contenu existant', 'fr-05-bulk' ],
			[ 'sortcapy-settings', 'Réglages', 'fr-06-settings' ],
		];
		for ( const [ slug, title, shot ] of screens ) {
			await admin.visitAdminPage( 'admin.php', `page=${ slug }` );
			await expect(
				root.getByRole( 'heading', { level: 1, name: title } )
			).toBeVisible();
			await expect( root.getByText( /Loading|Chargement/ ) ).toHaveCount(
				0
			);
			const text = await root.innerText();
			for ( const english of [
				'Settings',
				'Save',
				'Loading',
				'Review queue',
				'Sources could not',
			] ) {
				expect( text, `"${ english }" on ${ slug }` ).not.toContain(
					english
				);
			}
			await screenshot( page, shot );
		}

		await expect(
			root.getByText( 'Données et confidentialité' )
		).toBeVisible();
	} );

	test( 'the demo is in French too', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { demo: true },
		} );
		await admin.visitAdminPage( 'admin.php', 'page=sortcapy-review' );
		await expect(
			page.getByTestId( 'sortcapy-demo-banner' )
		).toContainText( 'Mode démo : données d’exemple' );
		await expect(
			page.getByText( /L’astuce 4 marche-t-elle aussi/ )
		).toBeVisible();
		await screenshot( page, 'fr-07-demo-review' );
	} );
} );

test.describe( 'WordPress privacy tools', () => {
	test( 'the policy guide and Site Health know SortCapy', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'options-privacy.php', 'tab=policyguide' );
		await page
			.getByRole( 'button', { name: 'SortCapy', exact: true } )
			.click();
		await expect(
			page.getByText( /This site uses SortCapy to sort comments/ )
		).toBeVisible();
		await screenshot( page, 'en-12-policy-guide' );

		await admin.visitAdminPage( 'site-health.php', 'tab=debug' );
		const section = page.getByRole( 'button', {
			name: 'SortCapy',
			exact: true,
		} );
		await section.click();
		await expect( page.getByText( 'Source API version' ) ).toBeVisible();
		await screenshot( page, 'en-13-site-health-info' );

		await admin.visitAdminPage( 'site-health.php' );
		await expect(
			page.getByText(
				/SortCapy (is not connected|has an API key|is in demo mode)/
			)
		).toBeVisible( { timeout: 15000 } );
		await screenshot( page, 'en-14-site-health-status' );
	} );
} );
