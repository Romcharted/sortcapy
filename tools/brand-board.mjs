/**
 * `npm run brand:board -- [prefix]`: puts the lot 2 logo explorations side by
 * side at real sizes and renders the board to PNG with Playwright's Chromium.
 *
 * Reads assets/brand/explorations/<prefix>*.svg (default prefix "capy-head-")
 * and writes docs/screenshots/lot-2/logo/<prefix>board.html and .png. Each
 * SVG is shown at 256, 32 and 16 px on a light card and on wp-admin's dark
 * bar, plus the 32 and 16 px renders enlarged pixel by pixel, so what a
 * favicon or a menu icon really looks like is visible. The screenshot uses a
 * device scale factor of 1: small sizes are not flattered by a retina render.
 */
import { mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from '@playwright/test';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const srcDir = join( root, 'assets/brand/explorations' );
const outDir = join( root, 'docs/screenshots/lot-2/logo' );
const prefix = process.argv[ 2 ] ?? 'capy-head-';

const escape = ( text ) =>
	text
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' );

const items = readdirSync( srcDir )
	.filter( ( file ) => file.startsWith( prefix ) && file.endsWith( '.svg' ) )
	.sort()
	.map( ( file ) => {
		const svg = readFileSync( join( srcDir, file ), 'utf8' );
		const title = svg.match( /<title>([^<]*)<\/title>/ )?.[ 1 ] ?? file;
		return {
			file,
			title,
			uri: `data:image/svg+xml;base64,${ Buffer.from( svg ).toString( 'base64' ) }`,
		};
	} );

const columns = Math.min( items.length, 3 );

if ( ! items.length ) {
	process.stderr.write( `No ${ prefix }*.svg in ${ srcDir }\n` );
	process.exit( 1 );
}

const sizes = ( uri, bg ) => `
	<div class="sizes" style="background:${ bg }">
		<img src="${ uri }" width="256" height="256" alt="">
		<div class="small">
			<img src="${ uri }" width="32" height="32" alt="">
			<img src="${ uri }" width="16" height="16" alt="">
		</div>
	</div>`;

const zoom = ( uri, size, scale, bg ) =>
	`<canvas data-src="${ uri }" data-size="${ size }" data-bg="${ bg }" width="${ size }" height="${ size }" style="width:${ size * scale }px;height:${ size * scale }px"></canvas>`;

const html = `<!doctype html>
<meta charset="utf-8">
<title>SortCapy lot 2: logo explorations</title>
<style>
	body { margin: 0; padding: 32px; background: #f6f8f3; color: #1f2a22; font: 15px/1.45 -apple-system, "Segoe UI", Roboto, Ubuntu, sans-serif; }
	h1 { margin: 0 0 4px; font-size: 26px; }
	.lede { margin: 0 0 28px; color: #57655b; }
	.grid { display: grid; grid-template-columns: repeat(${ columns }, 560px); gap: 28px; }
	.card { background: #fdfefb; border: 1px solid #dde5d6; border-radius: 14px; padding: 20px; }
	h2 { margin: 0 0 14px; font-size: 17px; }
	.sizes { display: flex; align-items: center; gap: 28px; padding: 18px; border-radius: 10px; margin-bottom: 12px; }
	.small { display: flex; align-items: center; gap: 22px; }
	.zooms { display: flex; align-items: flex-end; gap: 18px; margin-top: 6px; }
	.zooms span { display: block; font-size: 12px; color: #57655b; margin-top: 4px; }
	canvas { image-rendering: pixelated; border-radius: 4px; }
	.file { font: 12px ui-monospace, Consolas, monospace; color: #57655b; margin-top: 12px; }
</style>
<h1>Capy: logo symbol</h1>
<p class="lede">Real sizes 256, 32 and 16 px on a light card and on wp-admin's dark bar; below, the 32 and 16 px renders enlarged pixel by pixel.</p>
<div class="grid">
${ items
	.map(
		( item ) => `<section class="card">
	<h2>${ escape( item.title ) }</h2>
	${ sizes( item.uri, '#fdfefb; border:1px solid #dde5d6' ) }
	${ sizes( item.uri, '#1d2327' ) }
	<div class="zooms">
		<div>${ zoom( item.uri, 32, 6, '#fdfefb' ) }<span>32 px ×6</span></div>
		<div>${ zoom( item.uri, 16, 8, '#fdfefb' ) }<span>16 px ×8</span></div>
		<div>${ zoom( item.uri, 16, 8, '#1d2327' ) }<span>16 px ×8, dark</span></div>
	</div>
	<div class="file">assets/brand/explorations/${ escape( item.file ) }</div>
</section>`
	)
	.join( '\n' ) }
</div>
<script>
	window.boardReady = Promise.all( [ ...document.querySelectorAll( 'canvas' ) ].map( ( canvas ) => new Promise( ( resolve ) => {
		const img = new Image();
		img.onload = () => {
			const ctx = canvas.getContext( '2d' );
			const size = Number( canvas.dataset.size );
			ctx.fillStyle = canvas.dataset.bg;
			ctx.fillRect( 0, 0, size, size );
			ctx.drawImage( img, 0, 0, size, size );
			resolve();
		};
		img.src = canvas.dataset.src;
	} ) ) );
</script>
`;

mkdirSync( outDir, { recursive: true } );
const htmlPath = join( outDir, `${ prefix }board.html` );
const pngPath = join( outDir, `${ prefix }board.png` );
writeFileSync( htmlPath, html );

const browser = await chromium.launch();
const page = await browser.newPage( {
	viewport: { width: 64 + columns * 588, height: 800 },
	deviceScaleFactor: 1,
} );
await page.goto( `file://${ htmlPath }` );
await page.evaluate( () => window.boardReady );
await page.screenshot( { path: pngPath, fullPage: true } );
await browser.close();
process.stdout.write( `Board: ${ htmlPath }\n       ${ pngPath }\n` );
