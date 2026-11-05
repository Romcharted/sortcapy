/**
 * `npm run brand:wordmark`: draws the « SortCapy » lettering and the logo
 * lockups of lot 2, then renders a board with Playwright's Chromium.
 *
 * The letters are drawn here as geometric monoline strokes (circles, arcs
 * and straight stems with round caps): the logo uses no font at all, so
 * nothing has to be embedded or licensed. Writes to assets/brand/explorations/:
 * wordmark-<weight>-{horizontal,stacked}-{color,dark,black,white}.svg, and the
 * board to docs/screenshots/lot-2/logo/wordmark-board.{html,png}.
 */
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from '@playwright/test';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const srcDir = join( root, 'assets/brand/explorations' );
const outDir = join( root, 'docs/screenshots/lot-2/logo' );

// Metrics in user units: cap height 40, x-height 28, descender 14.
const CAP = 10;
const X = 22;
const BASE = 50;
const DESC = 64;
const R = 14; // Outer radius of the round letters (o, a, p).
const GAP = 4.5; // Space between the outer edges of two letters.

const n = ( value ) => Number( value.toFixed( 2 ) );
const rad = ( deg ) => ( deg * Math.PI ) / 180;

/**
 * One letter: its centerline path from left edge x0, for stroke width w.
 * Returns { d, width } where width is the outer advance.
 */
const LETTERS = {
	S( x0, w ) {
		const h = w / 2;
		const cx = x0 + 13;
		const ry = ( 40 - w ) / 4;
		const cyU = CAP + h + ry;
		const rxU = 13 - h - 1;
		const rxL = 13 - h;
		const a = rad( 38 );
		const top = [ cx + rxU * Math.cos( a ), cyU - ry * Math.sin( a ) ];
		const end = [
			cx - rxL * Math.cos( a ),
			cyU + 2 * ry + ry * Math.sin( a ),
		];
		return {
			d: `M${ n( top[ 0 ] ) } ${ n( top[ 1 ] ) }A${ n( rxU ) } ${ n( ry ) } 0 1 0 ${ n( cx ) } ${ n( cyU + ry ) }A${ n( rxL ) } ${ n( ry ) } 0 1 1 ${ n( end[ 0 ] ) } ${ n( end[ 1 ] ) }`,
			width: 26,
		};
	},
	o( x0, w ) {
		const r = R - w / 2;
		const cy = BASE - R;
		return {
			d: `M${ n( x0 + w / 2 ) } ${ cy }a${ n( r ) } ${ n( r ) } 0 1 0 ${ n( 2 * r ) } 0a${ n( r ) } ${ n( r ) } 0 1 0 ${ n( -2 * r ) } 0`,
			width: 2 * R,
		};
	},
	r( x0, w ) {
		const h = w / 2;
		const sx = x0 + h;
		const ra = 9;
		return {
			d: `M${ n( sx ) } ${ X + h }V${ BASE - h }M${ n( sx ) } ${ X + h + ra }a${ ra } ${ ra } 0 0 1 ${ ra } ${ -ra }h1.5`,
			width: w + ra + 1.5,
		};
	},
	t( x0, w ) {
		const h = w / 2;
		const sx = x0 + h + 6;
		return {
			d: `M${ n( sx ) } 13V${ BASE - h - 7 }a7 7 0 0 0 7 7h1M${ n( x0 + h ) } ${ X + h }h${ 14 }`,
			width: w + 14,
		};
	},
	C( x0, w ) {
		const r = 20 - w / 2;
		const cx = x0 + 20;
		const k = r * Math.cos( rad( 45 ) );
		return {
			d: `M${ n( cx + k ) } ${ n( 30 - k ) }A${ n( r ) } ${ n( r ) } 0 1 0 ${ n( cx + k ) } ${ n( 30 + k ) }`,
			width: 20 + k + w / 2,
		};
	},
	a( x0, w ) {
		const ring = LETTERS.o( x0, w );
		const sx = n( x0 + 2 * R - w / 2 );
		return {
			d: `${ ring.d }M${ sx } ${ X + w / 2 }V${ BASE - w / 2 }`,
			width: 2 * R,
		};
	},
	p( x0, w ) {
		const ring = LETTERS.o( x0, w );
		const sx = n( x0 + w / 2 );
		return {
			d: `${ ring.d }M${ sx } ${ X + w / 2 }V${ DESC - w / 2 }`,
			width: 2 * R,
		};
	},
	y( x0, w ) {
		const h = w / 2;
		const right = [ x0 + 26 - h, X + h ];
		const tail = [ x0 + h + 3, DESC - h ];
		const t = ( BASE - h - right[ 1 ] ) / ( tail[ 1 ] - right[ 1 ] );
		const meet = [ right[ 0 ] + ( tail[ 0 ] - right[ 0 ] ) * t, BASE - h ];
		return {
			d: `M${ n( x0 + h ) } ${ X + h }L${ n( meet[ 0 ] ) } ${ n( meet[ 1 ] ) }M${ n( right[ 0 ] ) } ${ n( right[ 1 ] ) }L${ n( tail[ 0 ] ) } ${ n( tail[ 1 ] ) }`,
			width: 26,
		};
	},
};

/**
 * Lays out a word.
 *
 * @param {string} text Letters, each one a key of LETTERS.
 * @param {number} x0   Left edge.
 * @param {number} w    Stroke width.
 * @return {{d: string, width: number}} Centerline path and outer width.
 */
const word = ( text, x0, w ) => {
	let x = x0;
	const parts = [];
	for ( const char of text ) {
		const glyph = LETTERS[ char ]( x, w );
		parts.push( glyph.d );
		x += glyph.width + GAP;
	}
	return { d: parts.join( '' ), width: x - GAP - x0 };
};

const lettering = ( x0, w, colors ) => {
	const sort = word( 'Sort', x0, w );
	const capy = word( 'Capy', x0 + sort.width + GAP + 1, w );
	const stroke = `fill="none" stroke-width="${ w }" stroke-linecap="round" stroke-linejoin="round"`;
	return {
		svg: `<path d="${ sort.d }" stroke="${ colors.sort }" ${ stroke }/>\n\t<path d="${ capy.d }" stroke="${ colors.capy }" ${ stroke }/>`,
		width: sort.width + GAP + 1 + capy.width,
	};
};

// The chosen symbol (colour) and its one-colour version: a disc of the ink
// with Capy's head knocked out and the eye, nostril and water kept.
const symbolColor = readFileSync(
	join( srcDir, 'capy-symbole-1-disque.svg' ),
	'utf8'
)
	.replace( /<title>[^<]*<\/title>\s*/, '' )
	.replace( /^<svg[^>]*>/, '' )
	.replace( /<\/svg>\s*$/, '' )
	.trim();
const symbolInner = ( ink, id ) => {
	if ( ! ink ) {
		return symbolColor.replace( /capy-symbol-disc/g, id );
	}
	// Ring; inside it, the head as a solid shape cut at the water line, with
	// the eye and nostril cut out, and the water as three wave lines.
	const wave = ( y ) =>
		`M0 ${ y }c5.3-3 10.7-3 16 0s10.7 3 16 0 10.7-3 16 0 10.7 3 16 0`;
	return `<defs>
		<clipPath id="${ id }-clip"><circle cx="32" cy="32" r="26.5"/></clipPath>
		<mask id="${ id }-mask">
			<rect width="64" height="64" fill="#fff"/>
			<path d="M23.5 28h8a4 4 0 0 1-8 0z" fill="#000"/>
			<rect x="52.5" y="25.5" width="5" height="3.4" rx="1.7" fill="#000"/>
			<path d="${ wave( 35 ) }V64H0z" fill="#000"/>
		</mask>
	</defs>
	<circle cx="32" cy="32" r="30" fill="none" stroke="${ ink }" stroke-width="3.5"/>
	<g clip-path="url(#${ id }-clip)">
		<g mask="url(#${ id }-mask)" fill="${ ink }">
			<ellipse cx="14.5" cy="21" rx="4.6" ry="3.9" transform="rotate(-25 14.5 21)"/>
			<path d="M5 64V40c0-12 7-21 17-23 5-1 9 .5 12 2.3 2.5 1.5 4.5 2.2 7 2.2H52c4.5 0 7.6 3.4 7.6 8V64z"/>
		</g>
		<path d="${ wave( 39.5 ) }${ wave( 47 ) }${ wave( 54.5 ) }" fill="none" stroke="${ ink }" stroke-width="3.5" stroke-linecap="round"/>
	</g>`;
};
const symbol = ( x, y, size, ink, id ) =>
	`<svg x="${ n( x ) }" y="${ n( y ) }" width="${ n( size ) }" height="${ n( size ) }" viewBox="0 0 64 64">\n\t${ symbolInner( ink, id ) }\n\t</svg>`;

const VARIANTS = {
	color: { sort: '#1f2a22', capy: '#9a6a45', ink: null, bg: '#fdfefb' },
	dark: { sort: '#f6f8f3', capy: '#d9a77c', ink: null, bg: '#1d2327' },
	black: { sort: '#000', capy: '#000', ink: '#000', bg: '#fdfefb' },
	white: { sort: '#fff', capy: '#fff', ink: '#fff', bg: '#1d2327' },
};
const WEIGHTS = { regular: 5, bold: 7 };

const file = ( name, viewBox, title, body ) => {
	writeFileSync(
		join( srcDir, name ),
		`<svg xmlns="http://www.w3.org/2000/svg" viewBox="${ viewBox }">\n\t<title>${ title }</title>\n\t${ body }\n</svg>\n`
	);
	return name;
};

const made = [];
for ( const [ weight, w ] of Object.entries( WEIGHTS ) ) {
	for ( const [ variant, colors ] of Object.entries( VARIANTS ) ) {
		const id = `capy-${ weight }-${ variant }`;
		// Horizontal: symbol on the left, centred on the capitals.
		const size = 58;
		const text = lettering( size + 12, w, colors );
		const hWidth = n( size + 12 + text.width + w / 2 + 1 );
		const horizontal = file(
			`wordmark-${ weight }-horizontal-${ variant }.svg`,
			`0 0 ${ hWidth } 66`,
			`SortCapy, horizontal, ${ weight }, ${ variant }`,
			`${ symbol( 0, 1, size, colors.ink, `${ id }-h` ) }\n\t${ text.svg }`
		);
		// Stacked: symbol above, lettering centred below.
		const sWidth = text.width + w;
		const stackedText = lettering( w / 2, w, colors );
		const stacked = file(
			`wordmark-${ weight }-stacked-${ variant }.svg`,
			`0 0 ${ n( sWidth ) } 150`,
			`SortCapy, stacked, ${ weight }, ${ variant }`,
			`${ symbol( ( sWidth - 76 ) / 2, 0, 76, colors.ink, `${ id }-s` ) }\n\t<g transform="translate(0 76)">\n\t${ stackedText.svg }\n\t</g>`
		);
		made.push( { weight, variant, bg: colors.bg, horizontal, stacked } );
	}
}

// The one-colour symbol on its own, for places that cannot show colour.
for ( const ink of [ 'black', 'white' ] ) {
	file(
		`capy-symbole-mono-${ ink }.svg`,
		'0 0 64 64',
		`SortCapy symbol, one colour (${ ink })`,
		symbolInner( ink === 'black' ? '#000' : '#fff', `capy-mono-${ ink }` )
	);
}

// Board.
const uri = ( name ) =>
	`data:image/svg+xml;base64,${ readFileSync( join( srcDir, name ) ).toString( 'base64' ) }`;
const rows = made
	.map(
		(
			m
		) => `<section style="background:${ m.bg }" class="${ m.bg === '#1d2327' ? 'dark' : '' }">
	<h2>${ m.weight } · ${ m.variant }</h2>
	<div class="row">
		<img src="${ uri( m.horizontal ) }" style="height:96px" alt="">
		<img src="${ uri( m.horizontal ) }" style="height:40px" alt="">
		<img src="${ uri( m.horizontal ) }" style="height:24px" alt="">
		<img src="${ uri( m.stacked ) }" style="height:180px" alt="">
		<img src="${ uri( m.stacked ) }" style="height:72px" alt="">
	</div>
</section>`
	)
	.join( '\n' );
const html = `<!doctype html>
<meta charset="utf-8">
<title>SortCapy lot 2: wordmark</title>
<style>
	body { margin: 0; padding: 32px; background: #f6f8f3; color: #1f2a22; font: 15px/1.45 -apple-system, "Segoe UI", Roboto, Ubuntu, sans-serif; width: 1500px; }
	h1 { margin: 0 0 4px; font-size: 26px; }
	.lede { margin: 0 0 24px; color: #57655b; }
	section { border: 1px solid #dde5d6; border-radius: 14px; padding: 16px 24px 24px; margin-bottom: 16px; }
	section.dark { color: #c3c4c7; border-color: #1d2327; }
	h2 { margin: 0 0 12px; font-size: 14px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; }
	.row { display: flex; align-items: center; gap: 48px; }
</style>
<h1>SortCapy: wordmark and lockups</h1>
<p class="lede">Lettering drawn as geometric strokes, no font. Horizontal at 96, 40 and 24 px high; stacked at 180 and 72 px. Two weights.</p>
${ rows }
`;
mkdirSync( outDir, { recursive: true } );
const htmlPath = join( outDir, 'wordmark-board.html' );
const pngPath = join( outDir, 'wordmark-board.png' );
writeFileSync( htmlPath, html );
const browser = await chromium.launch();
const page = await browser.newPage( {
	viewport: { width: 1564, height: 900 },
	deviceScaleFactor: 1,
} );
await page.goto( `file://${ htmlPath }` );
await page.screenshot( { path: pngPath, fullPage: true } );
await browser.close();
process.stdout.write(
	`${ made.length * 2 } SVG files in ${ srcDir }\nBoard: ${ pngPath }\n`
);
