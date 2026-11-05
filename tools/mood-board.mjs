/**
 * `node tools/mood-board.mjs`: builds the lot 2 comparison board, an HTML
 * page outside the plugin that puts the moods side by side (intent, logo
 * font, palette with codes, shape and contrast, then the same screens), and
 * renders it to PNG with Playwright's Chromium.
 *
 * Reads assets/src/styles/moods/*.css and the screenshots saved by
 * tools/mood-tour.mjs in docs/screenshots/lot-2/moods/<mood>/. Writes
 * board.html, board.png (everything) and palettes.png (header only) there.
 * The logo font samples load from Google Fonts at render time (SIL OFL
 * fonts, preview only: nothing is bundled with the plugin).
 */
import { existsSync, readdirSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from '@playwright/test';
import { checkFile } from './contrast.mjs';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const moodsDir = join( root, 'assets/src/styles/moods' );
const outDir = join( root, 'docs/screenshots/lot-2/moods' );

const moods = readdirSync( moodsDir )
	.filter( ( file ) => file.endsWith( '.css' ) )
	.sort( ( a, b ) => order( a ) - order( b ) )
	.map( ( file ) => checkFile( join( moodsDir, file ) ) );

/**
 * Board order: from the quietest to the boldest.
 *
 * @param {string} file Mood file name.
 * @return {number} Position.
 */
function order( file ) {
	const position = [ 'slate', 'riverbank', 'mandarin', 'stamp' ].indexOf(
		file.replace( /\.css$/, '' )
	);
	return position === -1 ? 99 : position;
}

const SCREENS = [
	[ '01-dashboard', 'Dashboard' ],
	[ '02-sources', 'Sources (reviews greyed out)' ],
	[ '03-configure-select', 'Configure dialog, Select open' ],
	[ '04-settings-tested', 'Settings: key saved, test passed' ],
	[ '05-settings-wrong-key', 'Settings: wrong key' ],
	[ '06-sources-no-key', 'Sources without a key' ],
];

const SWATCHES = [
	[ 'background', 'Background' ],
	[ 'card', 'Card' ],
	[ 'foreground', 'Text' ],
	[ 'muted-foreground', 'Secondary text' ],
	[ 'primary', 'Primary' ],
	[ 'secondary', 'Secondary' ],
	[ 'accent', 'Accent' ],
	[ 'border', 'Border' ],
	[ 'input', 'Input' ],
	[ 'ring', 'Focus ring' ],
	[ 'success', 'Success' ],
	[ 'warning', 'Warning' ],
	[ 'destructive', 'Error' ],
];

const fonts = [
	...new Set(
		moods.map( ( mood ) => mood.meta[ 'logo font' ]?.split( ' (' )[ 0 ] )
	),
].filter( Boolean );
const fontsHref = `https://fonts.googleapis.com/css2?${ fonts
	.map( ( font ) => `family=${ font.replaceAll( ' ', '+' ) }:wght@400;700` )
	.join( '&' ) }&display=block`;

const escape = ( text ) =>
	String( text ).replace(
		/[&<>"]/g,
		( char ) =>
			( { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' } )[
				char
			]
	);
const label = ( index ) => String.fromCharCode( 65 + index );

const column = ( mood, index ) => {
	const t = mood.tokens;
	const font = mood.meta[ 'logo font' ]?.split( ' (' )[ 0 ] ?? 'sans-serif';
	const worst = mood.results
		.filter( ( row ) => row.gated )
		.reduce( ( min, row ) => ( row.ratio < min.ratio ? row : min ) );
	const swatches = SWATCHES.map(
		( [ token, name ] ) => `
			<div class="swatch">
				<span class="chip" style="background:${ t[ token ] }"></span>
				<span class="swatch-name">${ name }</span>
				<code>${ escape( t[ token ] ) }</code>
			</div>`
	).join( '' );
	return `
	<section class="mood" style="--bg:${ t.background };--fg:${ t.foreground };--card:${ t.card };--primary:${ t.primary };--primary-fg:${ t[ 'primary-foreground' ] };--accent:${ t.accent };--accent-fg:${ t[ 'accent-foreground' ] };--border:${ t.border };--muted:${ t[ 'muted-foreground' ] };--radius:${ t.radius };--shadow:${ t[ 'elevation-md' ] }">
		<header class="intro">
			<p class="letter">${ label( index ) } · ${ escape( mood.meta.character ?? '' ) }</p>
			<h2>${ escape( mood.meta.mood ?? mood.name ) }</h2>
			<p class="intent">${ escape( mood.meta.intent ?? '' ) }</p>
			<p class="wordmark" style="font-family:'${ font }',sans-serif"><span>Sort</span><b>Capy</b></p>
			<p class="font">Logo: ${ escape( mood.meta[ 'logo font' ] ?? '' ) }. Admin: WordPress system fonts.</p>
			<div class="demo">
				<span class="btn primary">Save settings</span>
				<span class="btn outline">Test connection</span>
				<span class="badge">Spam → Mark as spam</span>
			</div>
		</header>
		<div class="palette">${ swatches }</div>
		<dl class="shape">
			<div><dt>Radius</dt><dd>${ escape( t.radius ) }</dd></div>
			<div><dt>Density</dt><dd>${ escape( t.density ) } unit</dd></div>
			<div><dt>Shadow</dt><dd><code>${ escape( t[ 'elevation-md' ] ) }</code></dd></div>
			<div><dt>Lowest text contrast</dt><dd>${ worst.ratio.toFixed( 2 ) }:1 (${ escape( worst.text ) } / ${ escape( worst.background ) })</dd></div>
		</dl>
	</section>`;
};

const shots = SCREENS.map( ( [ file, title ] ) => {
	const cells = moods
		.map( ( mood, index ) => {
			const src = `${ mood.name }/${ file }.png`;
			return existsSync( join( outDir, src ) )
				? `<figure><figcaption>${ label( index ) } · ${ escape( mood.meta.mood ?? mood.name ) }</figcaption><img src="${ src }" alt=""></figure>`
				: `<figure><figcaption>${ label( index ) }</figcaption><p class="missing">Missing: ${ src }</p></figure>`;
		} )
		.join( '' );
	return `<h3>${ escape( title ) }</h3><div class="row">${ cells }</div>`;
} ).join( '' );

const html = `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>SortCapy — lot 2 moods</title>
<link rel="stylesheet" href="${ fontsHref }">
<style>
	* { box-sizing: border-box; }
	body { margin: 0; padding: 40px; background: #e9e9ec; color: #1d1d1f; font: 15px/1.45 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
	h1 { margin: 0 0 4px; font-size: 30px; }
	.lead { margin: 0 0 28px; color: #555; }
	.grid, .row { display: grid; grid-template-columns: repeat(${ moods.length }, 1fr); gap: 24px; }
	.mood { background: var(--bg); color: var(--fg); border-radius: 16px; padding: 24px; border: 1px solid rgb(0 0 0 / 0.08); }
	.letter { margin: 0; font-size: 12px; letter-spacing: .08em; text-transform: uppercase; color: var(--muted); }
	h2 { margin: 2px 0 6px; font-size: 26px; }
	.intent { margin: 0 0 14px; min-height: 44px; }
	.wordmark { margin: 0; font-size: 48px; line-height: 1.1; color: var(--fg); }
	.wordmark b { color: var(--primary); font-weight: 700; }
	.wordmark span { font-weight: 700; }
	.font { margin: 4px 0 16px; font-size: 13px; color: var(--muted); }
	.demo { display: flex; flex-wrap: wrap; gap: 8px; padding: 16px; background: var(--card); border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow); }
	.btn { display: inline-block; padding: 7px 14px; border-radius: calc(var(--radius) - 2px); font-size: 13px; font-weight: 600; }
	.btn.primary { background: var(--primary); color: var(--primary-fg); }
	.btn.outline { background: var(--card); border: 1px solid var(--border); box-shadow: var(--shadow); }
	.badge { padding: 4px 10px; border-radius: 999px; background: var(--accent); color: var(--accent-fg); font-size: 12px; font-weight: 600; }
	.palette { display: grid; grid-template-columns: 1fr 1fr; gap: 6px 12px; margin: 18px 0; }
	.swatch { display: grid; grid-template-columns: 28px 1fr auto; align-items: center; gap: 8px; font-size: 13px; }
	.chip { width: 28px; height: 28px; border-radius: 6px; border: 1px solid rgb(0 0 0 / 0.15); }
	code { font: 12px ui-monospace, Consolas, monospace; }
	.shape { display: grid; gap: 4px; margin: 0; font-size: 13px; }
	.shape div { display: grid; grid-template-columns: 150px 1fr; }
	.shape dt { color: var(--muted); }
	.shape dd { margin: 0; overflow-wrap: anywhere; }
	h3 { margin: 40px 0 12px; font-size: 20px; }
	figure { margin: 0; }
	figcaption { margin-bottom: 6px; font-weight: 600; font-size: 13px; }
	img { display: block; width: 100%; border-radius: 8px; box-shadow: 0 1px 3px rgb(0 0 0 / 0.2); }
	.missing { color: #a00; }
</style>
</head>
<body>
<h1>SortCapy — four moods</h1>
<p class="lead">Lot 2, phase 1. Same screens, same data (fake key, mocked Jev responses); only the design tokens change. Admin text keeps WordPress's system fonts; the font only applies to the logo.</p>
<div class="grid" id="palettes">${ moods.map( column ).join( '' ) }</div>
${ shots }
</body>
</html>
`;

const htmlPath = join( outDir, 'board.html' );
writeFileSync( htmlPath, html );

const browser = await chromium.launch();
const page = await browser.newPage( {
	viewport: { width: 2600, height: 1200 },
	deviceScaleFactor: 1,
} );
await page.goto( `file:///${ htmlPath.replaceAll( '\\', '/' ) }` );
await page.waitForLoadState( 'networkidle' );
await page.evaluate( () => document.fonts.ready );
await page
	.locator( '#palettes' )
	.screenshot( { path: join( outDir, 'palettes.png' ) } );
await page.screenshot( { path: join( outDir, 'board.png' ), fullPage: true } );
await browser.close();
process.stdout.write(
	`Board: ${ htmlPath }\n       ${ join( outDir, 'board.png' ) }\n       ${ join( outDir, 'palettes.png' ) }\n`
);
