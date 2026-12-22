/**
 * The anti-spam positioning in the admin.
 *
 * SortCapy > Integrations lists contact forms first and the rest under "More
 * sources"; a Contact Form 7 Source gets the Complaint category and the
 * "Urgent" label in one click, and an urgent message reaches the label's
 * address once, with "[Urgent]" in its subject (dev mailbox,
 * tools/wp-env/sortcapy-dev-mailbox.php). The Dashboard starts with the
 * spam stopped, for real and in the demo mode, and the setup assistant ends
 * on contact forms and comments. Model answers come from
 * tests/e2e/fixtures/sortcapy-e2e-jev-mock.php ("price" → quote,
 * "backlink" → spam, a label is set when the message and its sentence share
 * a theme such as "urgent"). Set SORTCAPY_SCREENSHOTS_DIR to save the
 * screenshots (for example artifacts/screenshots), in English and
 * French.
 */
import { execFileSync } from 'node:child_process';
import type { BrowserContext, Page } from '@playwright/test';
import type { Admin, RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { test, expect, screenshot, screenshotOptions } from './fixtures';

const SITE = process.env.WP_BASE_URL ?? 'http://localhost:8889';
const VALID_KEY = 'sk-e2e-valid-key-for-positioning-0017';
const BOSS = 'boss@example.org';

type Mail = { to: string[]; subject: string };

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

/** Messages caught by the dev mailbox, newest first. */
function mailbox(): Mail[] {
	const raw = wp(
		'option',
		'get',
		'sortcapy_dev_mailbox',
		'--format=json'
	).replace( /^[^[]*/, '' );
	return raw ? ( JSON.parse( raw ) as Mail[] ) : [];
}

/**
 * No key, no demo, onboarding in the given state.
 *
 * @param requestUtils Request utils.
 * @param onboarding   Onboarding status.
 */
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
		data: { provider: 'openrouter', demo: false },
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: '/sortcapy/v1/onboarding',
		data: { status: onboarding },
	} );
}

async function french( context: BrowserContext ) {
	await context.addCookies( [
		{ name: 'sortcapy_e2e_locale', value: 'fr_FR', url: SITE },
	] );
}

async function english( context: BrowserContext ) {
	// Any other value keeps the site's locale (the mock reads fr_FR only).
	await context.addCookies( [
		{ name: 'sortcapy_e2e_locale', value: 'en_US', url: SITE },
	] );
}

/**
 * Screenshot of the viewport, once the open animations are over.
 *
 * @param page Page.
 * @param name File name.
 */
async function shot( page: Page, name: string ) {
	if ( process.env.SORTCAPY_SCREENSHOTS_DIR ) {
		await page.waitForTimeout( 400 );
		await page.screenshot( {
			path: `${ process.env.SORTCAPY_SCREENSHOTS_DIR }/${ name }.png`,
		} );
	}
}

async function openConfigure( admin: Admin, page: Page, id: string ) {
	await page.setViewportSize( { width: 1440, height: 1600 } );
	await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
	await page
		.getByTestId( `sortcapy-source-${ id }` )
		.getByRole( 'button', { name: /Configure|Configurer/ } )
		.click();
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog ).toBeVisible();
	return dialog;
}

test.use( screenshotOptions );
test.describe.configure( { mode: 'serial' } );

test.describe( 'Anti-spam and form sorting', () => {
	let formId = 0;
	let pageId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await resetSite( requestUtils, 'skipped' );
		const ids = wp(
			'eval',
			'$form = WPCF7_ContactForm::get_template( array( "title" => "Anti-spam contact" ) ); $form->save(); $page = wp_insert_post( array( "post_type" => "page", "post_status" => "publish", "post_title" => "Anti-spam contact", "post_content" => "[contact-form-7 id=\\"" . $form->id() . "\\"]" ) ); echo $form->id() . "," . $page;'
		).split( ',' );
		formId = Number( ids[ 0 ] );
		pageId = Number( ids[ 1 ] );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/cf7/reset',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/cf7',
			data: { enabled: false },
		} );
		wp( 'post', 'delete', String( formId ), String( pageId ), '--force' );
		wp(
			'eval',
			'global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}sortcapy_decisions WHERE source = \'cf7\'" );'
		);
		// Leave the test site as the other specs expect it: set up, no key.
		await resetSite( requestUtils, 'skipped' );
	} );

	test( 'the demo Dashboard starts with the spam stopped and the categories', async ( {
		admin,
		context,
		page,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/settings',
			data: { demo: true },
		} );
		try {
			await page.setViewportSize( { width: 1440, height: 1400 } );
			for ( const locale of [ 'en', 'fr' ] ) {
				await ( locale === 'fr' ? french : english )( context );
				await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
				const spam = page.getByTestId( 'sortcapy-spam-stopped' );
				await expect( spam ).toContainText(
					locale === 'fr' ? 'Spam bloqué' : 'Spam stopped'
				);
				await expect( spam ).toContainText( /\d/ );
				const table = page.getByRole( 'table', {
					name:
						locale === 'fr'
							? 'Messages par catégorie'
							: 'Messages by category',
				} );
				await expect(
					table.getByText(
						locale === 'fr' ? 'Réclamation' : 'Complaint'
					)
				).toBeVisible();
				await shot( page, `${ locale }-05-demo-dashboard` );
			}
		} finally {
			await english( context );
			await requestUtils.rest( {
				method: 'POST',
				path: '/sortcapy/v1/settings',
				data: { demo: false },
			} );
		}
	} );

	test( 'the setup assistant ends on contact forms and comments', async ( {
		admin,
		context,
		page,
		requestUtils,
	} ) => {
		// French first: the English assistant stays on screen for the end.
		for ( const locale of [ 'fr', 'en' ] ) {
			await resetSite( requestUtils, 'pending' );
			await ( locale === 'fr' ? french : english )( context );
			await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
			const setup = page.getByTestId( 'sortcapy-setup' );
			await setup.getByTestId( 'sortcapy-setup-start' ).click();
			await setup.getByTestId( 'sortcapy-setup-next' ).click();
			await setup
				.getByRole( 'button', { name: /I have my key|J’ai ma clé/ } )
				.click();
			await setup.getByLabel( /^(API key|Clé d’API)$/ ).fill( VALID_KEY );
			await setup.getByTestId( 'sortcapy-setup-test' ).click();
			await expect(
				setup.getByText( /Connected to the model|Connecté au modèle/ )
			).toBeVisible();
			await setup.getByTestId( 'sortcapy-setup-next' ).click();
			await expect(
				setup.getByTestId( 'sortcapy-setup-cost' )
			).toBeVisible();
			await setup.getByTestId( 'sortcapy-setup-next' ).click();

			const forms = setup.getByTestId( 'sortcapy-setup-forms' );
			// The form plugins found on the site, once the Sources are read.
			await expect( forms ).toContainText(
				locale === 'fr'
					? /Trouvés sur ce site : .*Contact Form 7/
					: /Found on this site: .*Contact Form 7/
			);
			await expect(
				setup.getByTestId( 'sortcapy-setup-comments' )
			).toBeVisible();
			await screenshot( page, `${ locale }-06-setup-done` );
		}

		// Protect: Comments opens the Sources at the comments group.
		await page.getByRole( 'button', { name: 'Protect: Comments' } ).click();
		await expect( page ).toHaveURL( /page=sortcapy-sources#comments$/ );
		const heading = page.getByRole( 'heading', {
			level: 2,
			name: 'Comments and reviews',
		} );
		await expect( heading ).toBeFocused();
		await expect( heading ).toBeInViewport();
	} );

	test( 'SortCapy > Integrations lists contact forms first and the rest under More sources', async ( {
		admin,
		context,
		page,
	} ) => {
		await page.setViewportSize( { width: 1440, height: 1100 } );
		for ( const locale of [ 'en', 'fr' ] ) {
			await ( locale === 'fr' ? french : english )( context );
			await admin.visitAdminPage( 'admin.php', 'page=sortcapy-sources' );
			await expect(
				page.getByTestId( 'sortcapy-source-cf7' )
			).toBeVisible();
			const titles = await page
				.locator( '[data-testid^="sortcapy-group-"] > h2' )
				.allTextContents();
			expect( titles ).toEqual(
				locale === 'fr'
					? [
							'Formulaires de contact',
							'Commentaires et avis',
							'Inscriptions et communautés',
							'Autres sources',
						]
					: [
							'Contact forms',
							'Comments and reviews',
							'Registrations and communities',
							'More sources',
						]
			);
			await expect(
				page
					.getByTestId( 'sortcapy-group-forms' )
					.getByTestId( 'sortcapy-source-cf7' )
			).toBeVisible();
			await expect(
				page
					.getByTestId( 'sortcapy-group-more' )
					.getByTestId( 'sortcapy-source-posts' )
			).toBeVisible();
			await shot( page, `${ locale }-01-sources` );
		}
		await english( context );

		// Loading the page on an anchor goes to its group (from another page:
		// the same address with a new anchor would not load it again).
		await page.goto( 'about:blank' );
		await page.goto(
			`${ SITE }/wp-admin/admin.php?page=sortcapy-sources#forms`
		);
		await expect(
			page.getByRole( 'heading', { level: 2, name: 'Contact forms' } )
		).toBeFocused();
	} );

	test( 'a form gets Complaint, and Urgent in one click reaches its address once', async ( {
		admin,
		context,
		page,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/cf7/reset',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/sortcapy/v1/sources/cf7',
			data: { enabled: true, flags: [] },
		} );
		const admins = wp( 'option', 'get', 'admin_email' );

		const dialog = await openConfigure( admin, page, 'cf7' );
		await expect(
			dialog.locator( 'input[value="Complaint"]' )
		).toBeVisible();
		await shot( page, 'en-02-configure-form' );

		const labels = dialog.getByTestId( 'sortcapy-flags' );
		await labels.getByRole( 'button', { name: 'Urgent' } ).click();
		await expect( labels.getByTestId( 'sortcapy-flag' ) ).toHaveCount( 1 );
		await labels
			.getByRole( 'checkbox', {
				name: 'Also send the notification to its addresses',
			} )
			.check();
		// The site's address is already a recipient: it must get one copy.
		await labels
			.getByLabel( 'Send to' )
			.fill( `${ BOSS }, ${ admins.toUpperCase() }` );
		await labels.scrollIntoViewIfNeeded();
		await shot( page, 'en-03-form-labels' );
		await dialog.getByRole( 'button', { name: 'Save' } ).click();
		await expect( dialog ).toHaveCount( 0 );

		await french( context );
		const fr = await openConfigure( admin, page, 'cf7' );
		// Saved from an English screen, a default name still follows the language.
		await expect(
			fr.locator( 'input[value="Réclamation"]' )
		).toBeVisible();
		await fr.getByTestId( 'sortcapy-flags' ).scrollIntoViewIfNeeded();
		await shot( page, 'fr-03-form-labels' );
		await english( context );

		wp( 'option', 'delete', 'sortcapy_dev_mailbox' );
		await page.goto( `/?page_id=${ pageId }` );
		const form = page.locator( 'form.wpcf7-form' );
		await form.getByLabel( 'Your name' ).fill( 'Jane Doe' );
		await form.getByLabel( 'Your email' ).fill( 'jane.doe@example.org' );
		await form.getByLabel( 'Subject' ).fill( 'Chairs' );
		await form
			.getByLabel( 'Your message' )
			.fill(
				'What is your price for 40 chairs? It is urgent: we open on Monday.'
			);
		await form.getByRole( 'button', { name: 'Submit' } ).click();
		await expect( form.locator( '.wpcf7-response-output' ) ).not.toBeEmpty(
			{ timeout: 15_000 }
		);

		const mail = mailbox()[ 0 ]!;
		expect( mail.subject ).toMatch( /^\[Urgent\] \[Quote request\] / );
		expect( mail.to.map( ( to ) => to.toLowerCase() ).sort() ).toEqual(
			[ admins.toLowerCase(), BOSS ].sort()
		);
		await admin.visitAdminPage( 'tools.php', 'page=sortcapy-dev-mailbox' );
		await screenshot( page, 'en-04-mailbox-urgent' );
	} );

	test( 'the Overview counts the spam a form stopped', async ( {
		admin,
		context,
		page,
	} ) => {
		await page.goto( `/?page_id=${ pageId }` );
		const form = page.locator( 'form.wpcf7-form' );
		await form.getByLabel( 'Your name' ).fill( 'Spam Bot' );
		await form.getByLabel( 'Your email' ).fill( 'bot@example.org' );
		await form.getByLabel( 'Subject' ).fill( 'SEO' );
		await form
			.getByLabel( 'Your message' )
			.fill( 'Cheap backlink packages for your site!' );
		await form.getByRole( 'button', { name: 'Submit' } ).click();
		await expect( form.locator( '.wpcf7-response-output' ) ).not.toBeEmpty(
			{ timeout: 15_000 }
		);

		await page.setViewportSize( { width: 1440, height: 1400 } );
		for ( const locale of [ 'en', 'fr' ] ) {
			await ( locale === 'fr' ? french : english )( context );
			await admin.visitAdminPage( 'admin.php', 'page=sortcapy' );
			const spam = page.getByTestId( 'sortcapy-spam-stopped' );
			await expect( spam ).toBeVisible();
			const count = Number(
				(
					await spam
						.locator( '[data-slot="card-title"]' )
						.textContent()
				)?.replace( /\D/g, '' )
			);
			expect( count ).toBeGreaterThanOrEqual( 1 );
			await expect(
				page
					.getByTestId( 'sortcapy-by-category' )
					.getByText( 'Contact Form 7' )
					.first()
			).toBeVisible();
			await shot( page, `${ locale }-07-dashboard` );
		}
		await english( context );
	} );

	test( 'bulk work is now a clean-up of existing content', async ( {
		admin,
		context,
		page,
	} ) => {
		await page.setViewportSize( { width: 1440, height: 1100 } );
		for ( const locale of [ 'en', 'fr' ] ) {
			await ( locale === 'fr' ? french : english )( context );
			await admin.visitAdminPage( 'admin.php', 'page=sortcapy-bulk' );
			await expect(
				page.getByText(
					locale === 'fr'
						? 'Nettoyer le contenu existant'
						: 'Clean up existing content'
				)
			).toBeVisible();
			await shot( page, `${ locale }-08-bulk` );
		}
		await english( context );
	} );
} );
