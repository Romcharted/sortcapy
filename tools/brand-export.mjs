/**
 * `npm run brand:export`: publishes the brand kit chosen in lot 2 and renders
 * every PNG from the SVGs with Playwright's Chromium (no image tool needed).
 *
 * 1. Copies the chosen explorations to their final names in assets/brand/
 *    (logo/, illustrations/, character/, menu-icon.svg).
 * 2. Renders, at their exact sizes:
 *    - .wordpress-org/: icon.svg, icon-128x128.png, icon-256x256.png,
 *      banner-772x250.png, banner-1544x500.png;
 *    - assets/brand/export/: github-social-1280x640.png, avatar-512x512.png,
 *      readme-logo-light.png and readme-logo-dark.png;
 *    - images/email-logo.png: the colour lockup at twice the 32 px height of
 *      the weekly summary e-mail (lot 20.5), shipped with the plugin.
 *
 * Run `npm run brand:wordmark` and `npm run brand:illustrations` first if the
 * explorations changed.
 */
import { copyFileSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from '@playwright/test';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const explorations = join( root, 'assets/brand/explorations' );
const brand = join( root, 'assets/brand' );
const wporg = join( root, '.wordpress-org' );
const exportDir = join( brand, 'export' );
const images = join( root, 'images' );

// Final name in assets/brand/ => chosen exploration.
const CHOSEN = {
	'logo/symbol.svg': 'capy-symbole-1-disque.svg',
	'logo/symbol-black.svg': 'capy-symbole-mono-black.svg',
	'logo/symbol-white.svg': 'capy-symbole-mono-white.svg',
	...Object.fromEntries(
		[ 'horizontal', 'stacked' ].flatMap( ( layout ) =>
			[ 'color', 'dark', 'black', 'white' ].map( ( variant ) => [
				`logo/sortcapy-${ layout }-${ variant }.svg`,
				`wordmark-bold-${ layout }-${ variant }.svg`,
			] )
		)
	),
	'menu-icon.svg': 'menu-icon-c.svg',
	'illustrations/welcome.svg': 'illustrations/1-accueil.svg',
	'illustrations/review-empty.svg': 'illustrations/2-revue-vide.svg',
	'illustrations/success.svg': 'illustrations/3-succes.svg',
	'illustrations/api-error.svg': 'illustrations/4-erreur-api.svg',
	'illustrations/bulk.svg': 'illustrations/5-traitement-masse.svg',
	'illustrations/demo.svg': 'illustrations/6-mode-demo.svg',
	'illustrations/stats.svg': 'illustrations/7-statistiques.svg',
	'character/standing.svg': 'illustrations/capy-debout.svg',
	'character/sitting.svg': 'illustrations/capy-assis.svg',
	'character/waving.svg': 'illustrations/capy-salue.svg',
};

for ( const [ target, source ] of Object.entries( CHOSEN ) ) {
	mkdirSync( dirname( join( brand, target ) ), { recursive: true } );
	copyFileSync( join( explorations, source ), join( brand, target ) );
}
// The menu icon ships inside Menu.php as a base64 data URI (Menu::ICON, kept
// in step by tests/Unit/Admin/MenuIconTest.php): one line, a plain title.
const menuIcon = join( brand, 'menu-icon.svg' );
writeFileSync(
	menuIcon,
	readFileSync( menuIcon, 'utf8' )
		.replace( /<title>[^<]*<\/title>/, '<title>SortCapy</title>' )
		.replace( /\n\s*/g, '' ) + '\n'
);
mkdirSync( wporg, { recursive: true } );
copyFileSync( join( brand, 'logo/symbol.svg' ), join( wporg, 'icon.svg' ) );

// Width of an SVG drawn at a given height, from its viewBox.
const widthAt = ( file, height ) => {
	const [ , , w, h ] = readFileSync( join( brand, file ), 'utf8' )
		.match( /viewBox="([^"]+)"/ )[ 1 ]
		.split( / +/ )
		.map( Number );
	return Math.ceil( ( height * w ) / h );
};
const uri = ( file ) =>
	`data:image/svg+xml;base64,${ readFileSync( join( brand, file ) ).toString( 'base64' ) }`;

// Each export: a page of the exact size, rendered at 1x. The ones marked
// transparent keep an alpha background.
const MIST = '#e3ecdc';
const PAPER = '#f6f8f3';
const pond = ( w, h ) =>
	`<svg style="position:absolute;inset:0" width="${ w }" height="${ h }" viewBox="0 0 ${ w } ${ h }"><ellipse cx="${ w * 0.62 }" cy="${ h * 1.02 }" rx="${ w * 0.55 }" ry="${ h * 0.26 }" fill="${ MIST }"/></svg>`;
const EXPORTS = [
	...[ 128, 256 ].map( ( size ) => ( {
		file: join( wporg, `icon-${ size }x${ size }.png` ),
		width: size,
		height: size,
		transparent: true,
		html: `<img src="${ uri( 'logo/symbol.svg' ) }" style="width:${ size }px;height:${ size }px;display:block">`,
	} ) ),
	...[
		[ 772, 250 ],
		[ 1544, 500 ],
	].map( ( [ width, height ] ) => ( {
		// wordpress.org writes the plugin name over the lower left of the
		// banner: the left third stays calm.
		file: join( wporg, `banner-${ width }x${ height }.png` ),
		width,
		height,
		html: `<div style="position:relative;width:${ width }px;height:${ height }px;background:${ PAPER };overflow:hidden">
			${ pond( width, height ) }
			<img src="${ uri( 'illustrations/review-empty.svg' ) }" style="position:absolute;left:${ width * 0.36 }px;top:${ height * 0.2 }px;height:${ height * 0.8 }px">
			<img src="${ uri( 'illustrations/success.svg' ) }" style="position:absolute;right:${ width * 0.03 }px;bottom:${ height * 0.02 }px;height:${ height * 0.96 }px">
		</div>`,
	} ) ),
	{
		file: join( exportDir, 'github-social-1280x640.png' ),
		width: 1280,
		height: 640,
		html: `<div style="position:relative;width:1280px;height:640px;background:${ PAPER };overflow:hidden">
			${ pond( 1280, 640 ) }
			<img src="${ uri( 'logo/sortcapy-horizontal-color.svg' ) }" style="position:absolute;left:96px;top:250px;height:132px">
			<img src="${ uri( 'illustrations/welcome.svg' ) }" style="position:absolute;right:70px;bottom:20px;height:540px">
		</div>`,
	},
	{
		file: join( exportDir, 'avatar-512x512.png' ),
		width: 512,
		height: 512,
		transparent: true,
		html: `<img src="${ uri( 'logo/symbol.svg' ) }" style="width:512px;height:512px;display:block">`,
	},
	...[
		[ 'light', 'color' ],
		[ 'dark', 'dark' ],
	].map( ( [ name, variant ] ) => ( {
		file: join( exportDir, `readme-logo-${ name }.png` ),
		width: widthAt( `logo/sortcapy-horizontal-${ variant }.svg`, 160 ),
		height: 160,
		transparent: true,
		html: `<img src="${ uri( `logo/sortcapy-horizontal-${ variant }.svg` ) }" style="height:160px;display:block">`,
	} ) ),
	{
		// The e-mail shows it 32 px high: twice that for sharp screens.
		file: join( images, 'email-logo.png' ),
		width: widthAt( 'logo/sortcapy-horizontal-color.svg', 64 ),
		height: 64,
		transparent: true,
		html: `<img src="${ uri( 'logo/sortcapy-horizontal-color.svg' ) }" style="height:64px;display:block">`,
	},
];

mkdirSync( exportDir, { recursive: true } );
mkdirSync( images, { recursive: true } );
const browser = await chromium.launch();
for ( const item of EXPORTS ) {
	const page = await browser.newPage( {
		viewport: { width: item.width, height: item.height },
		deviceScaleFactor: 1,
	} );
	await page.setContent(
		`<!doctype html><html><body style="margin:0;background:transparent">${ item.html }</body></html>`
	);
	await page.evaluate( () =>
		Promise.all( [ ...document.images ].map( ( img ) => img.decode() ) )
	);
	await page.screenshot( {
		path: item.file,
		clip: { x: 0, y: 0, width: item.width, height: item.height },
		omitBackground: Boolean( item.transparent ),
	} );
	await page.close();
	process.stdout.write(
		`${ item.width }x${ item.height }  ${ item.file.slice( root.length + 1 ) }\n`
	);
}
await browser.close();
