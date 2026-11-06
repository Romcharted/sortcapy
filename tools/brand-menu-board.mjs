/**
 * `npm run brand:menu`: previews the admin menu icon candidates the way
 * WordPress shows them, and renders the board with Playwright's Chromium.
 *
 * WordPress recolours a data-URI menu icon by rewriting every fill="…" in it
 * (wp-admin/js/svg-painter.js): grey at rest, white on hover and on the
 * current page. This board does the same rewrite, in a mock of the admin
 * menu at 1x and 2x, plus the 20 px render enlarged pixel by pixel.
 * Reads assets/brand/explorations/menu-icon-*.svg; writes
 * docs/screenshots/lot-2/logo/menu-icon-board.{html,png}.
 */
import { mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from '@playwright/test';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const srcDir = join( root, 'assets/brand/explorations' );
const outDir = join( root, 'docs/screenshots/lot-2/logo' );

const paint = ( svg, color ) =>
	`data:image/svg+xml;base64,${ Buffer.from(
		svg.replace( /fill="(.+?)"/g, `fill="${ color }"` )
	).toString( 'base64' ) }`;

const icons = readdirSync( srcDir )
	.filter( ( file ) => /^menu-icon-.*\.svg$/.test( file ) )
	.sort()
	.map( ( file ) => {
		const svg = readFileSync( join( srcDir, file ), 'utf8' );
		return {
			file,
			svg,
			title: svg.match( /<title>([^<]*)<\/title>/ )?.[ 1 ] ?? file,
		};
	} );

// A slice of the default admin menu: a stock item, SortCapy at rest, hovered
// and current.
const menu = ( icon ) => `
	<ul class="menu">
		<li><span class="dashicon"></span>Comments</li>
		<li><img src="${ paint( icon.svg, '#a7aaad' ) }" alt="">SortCapy</li>
		<li class="hover"><img src="${ paint( icon.svg, '#72aee6' ) }" alt="">SortCapy <small>hover</small></li>
		<li class="current"><img src="${ paint( icon.svg, '#fff' ) }" alt="">SortCapy <small>current</small></li>
	</ul>`;

const html = `<!doctype html>
<meta charset="utf-8">
<title>SortCapy lot 2: admin menu icon</title>
<style>
	body { margin: 0; padding: 32px; background: #f6f8f3; color: #1f2a22; font: 15px/1.45 -apple-system, "Segoe UI", Roboto, Ubuntu, sans-serif; }
	h1 { margin: 0 0 4px; font-size: 26px; }
	.lede { margin: 0 0 24px; color: #57655b; max-width: 900px; }
	.grid { display: flex; gap: 28px; align-items: flex-start; }
	.card { background: #fdfefb; border: 1px solid #dde5d6; border-radius: 14px; padding: 20px; }
	h2 { margin: 0 0 14px; font-size: 16px; }
	.scales { display: flex; gap: 24px; align-items: flex-start; }
	.menu { list-style: none; margin: 0; padding: 0; width: 160px; background: #1d2327; font: 14px/1.3 -apple-system, "Segoe UI", Roboto, Ubuntu, sans-serif; }
	.menu li { display: flex; align-items: center; height: 34px; color: #f0f0f1; }
	.menu li img, .menu .dashicon { width: 20px; height: 20px; margin: 0 8px 0 8px; }
	.menu .dashicon { border-radius: 3px; background: #a7aaad; opacity: .8; transform: scale(.8); }
	.menu .hover { color: #72aee6; background: #2c3338; }
	.menu .current { background: #2271b1; }
	.menu small { margin-left: 6px; opacity: .7; font-size: 11px; }
	.x2 { zoom: 2; }
	.zooms { display: flex; gap: 16px; margin-top: 16px; align-items: flex-end; }
	.zooms span { display: block; font-size: 12px; color: #57655b; margin-top: 4px; }
	canvas { image-rendering: pixelated; width: 160px; height: 160px; border-radius: 4px; }
</style>
<h1>Admin menu icon</h1>
<p class="lede">20 × 20, one colour, recoloured by WordPress the same way as on the site (grey, hover blue, white on the current page). Left: real size; middle: 2x screens; right: the 20 px render enlarged ×8.</p>
<div class="grid">
${ icons
	.map(
		( icon ) => `<section class="card">
	<h2>${ icon.title }</h2>
	<div class="scales">
		<div>${ menu( icon ) }</div>
		<div class="x2">${ menu( icon ) }</div>
	</div>
	<div class="zooms">
		<div><canvas data-src="${ paint( icon.svg, '#a7aaad' ) }" data-bg="#1d2327" width="20" height="20"></canvas><span>rest ×8</span></div>
		<div><canvas data-src="${ paint( icon.svg, '#fff' ) }" data-bg="#2271b1" width="20" height="20"></canvas><span>current ×8</span></div>
	</div>
</section>`
	)
	.join( '\n' ) }
</div>
<script>
	window.boardReady = Promise.all( [ ...document.querySelectorAll( 'canvas' ) ].map( ( canvas ) => new Promise( ( resolve ) => {
		const img = new Image();
		img.onload = () => {
			const ctx = canvas.getContext( '2d' );
			ctx.fillStyle = canvas.dataset.bg;
			ctx.fillRect( 0, 0, 20, 20 );
			ctx.drawImage( img, 0, 0, 20, 20 );
			resolve();
		};
		img.src = canvas.dataset.src;
	} ) ) );
</script>
`;

mkdirSync( outDir, { recursive: true } );
const htmlPath = join( outDir, 'menu-icon-board.html' );
const pngPath = join( outDir, 'menu-icon-board.png' );
writeFileSync( htmlPath, html );
const browser = await chromium.launch();
const page = await browser.newPage( {
	viewport: { width: 64 + icons.length * 560, height: 600 },
	deviceScaleFactor: 1,
} );
await page.goto( `file://${ htmlPath }` );
await page.evaluate( () => window.boardReady );
await page.screenshot( { path: pngPath, fullPage: true } );
await browser.close();
process.stdout.write( `Board: ${ pngPath }\n` );
