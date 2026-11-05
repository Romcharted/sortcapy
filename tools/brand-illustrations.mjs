/**
 * `npm run brand:illustrations`: draws Capy's character sheet and the state
 * illustrations of lot 2 as flat SVG, then renders a board with
 * Playwright's Chromium.
 *
 * Capy is built from one set of parts (head, ear, eye, body, legs) shared
 * by every pose, so it stays the same from one picture to the next. The
 * head is the one of the logo symbol. Writes 240 x 240 SVGs with a
 * transparent background to assets/brand/explorations/illustrations/ and the
 * board to docs/screenshots/lot-2/illustrations/board.{html,png}.
 */
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from '@playwright/test';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const outSvg = join( root, 'assets/brand/explorations/illustrations' );
const outBoard = join( root, 'docs/screenshots/lot-2/illustrations' );

// Palette: Matcha tokens plus Capy's fur.
const C = {
	fur: '#9a6a45',
	furFar: '#7d5536',
	furShade: '#91623f',
	ear: '#6b4630',
	nose: '#3b2618',
	ink: '#1f2a22',
	cream: '#f1e3c8',
	paper: '#fdfefb',
	line: '#57655b',
	sage: '#3d6b4f',
	sageMid: '#6b9b72',
	sageLight: '#a9c79f',
	mist: '#e3ecdc',
	wood: '#c49a6c',
	woodDark: '#a87c50',
	amber: '#e3a008',
	success: '#2f7a3f',
	danger: '#b42318',
};

// --- Capy ------------------------------------------------------------------

// Head in the units of the logo symbol (64), facing right.
const HEAD =
	'M5 46V40c0-12 7-21 17-23 5-1 9 .5 12 2.3 2.5 1.5 4.5 2.2 7 2.2H52c4.5 0 7.6 3.4 7.6 8v10c0 4.4-3.6 8-8 8H18C10 50.8 5 50 5 46z';
const EYES = {
	calm: `<path d="M23.5 28h8a4 4 0 0 1-8 0z" fill="${ C.ink }"/>`,
	closed: `<path d="M23.5 29q4 3.2 8 0" fill="none" stroke="${ C.ink }" stroke-width="2.4" stroke-linecap="round"/>`,
	happy: `<path d="M23.5 31q4-4.4 8 0" fill="none" stroke="${ C.ink }" stroke-width="2.6" stroke-linecap="round"/>`,
	puzzled: `<circle cx="27.5" cy="29" r="2.8" fill="${ C.ink }"/><path d="M22.5 21.5l9.5-2.2" fill="none" stroke="${ C.ink }" stroke-width="2.2" stroke-linecap="round"/>`,
};
const GLASSES = `<g fill="none" stroke="${ C.ink }" stroke-width="2"><circle cx="27.5" cy="28.5" r="6.2"/><path d="M21.3 27.5L13 24.5"/></g>`;

const head = ( { x, y, s = 1, r = 0, eye = 'calm', glasses = false } ) => `
	<g transform="translate(${ x } ${ y }) rotate(${ r }) scale(${ s })">
		<ellipse cx="14.5" cy="21" rx="4.6" ry="3.9" transform="rotate(-25 14.5 21)" fill="${ C.ear }"/>
		<path d="${ HEAD }" fill="${ C.fur }"/>
		${ EYES[ eye ] }
		<rect x="52.5" y="25.5" width="5" height="3.4" rx="1.7" fill="${ C.nose }"/>
		${ glasses ? GLASSES : '' }
	</g>`;

/**
 * Capy standing, in a 160 x 112 box (ground at y = 112). Drawn from photos:
 * the back is one arch, highest at the rump, sloping down to a head that
 * carries the line on; no visible neck or tail; slim front legs.
 *
 * @param {Object} o Options: eye, glasses.
 * @return {string} SVG markup.
 */
const capyStanding = ( o = {} ) => `
	<rect x="32" y="80" width="13" height="32" rx="6" fill="${ C.furFar }"/>
	<rect x="88" y="78" width="11" height="34" rx="5.5" fill="${ C.furFar }"/>
	<path d="M14 92C4 78 6 44 32 31c22-11 48-8 72 4l20 12c8 14 2 30-12 36-18 8-56 10-80 9z" fill="${ C.fur }"/>
	<path d="M98 40l32 20c-2 12-9 20-19 24l-15-4z" fill="${ C.fur }"/>
	<ellipse cx="34" cy="72" rx="20" ry="19" fill="${ C.furShade }"/>
	<rect x="16" y="82" width="15" height="30" rx="6.5" fill="${ C.fur }"/>
	<rect x="101" y="78" width="12" height="34" rx="6" fill="${ C.fur }"/>
	${ head( { x: 100, y: 4, s: 1.05, r: 14, ...o } ) }`;

/**
 * Capy sitting, in a 140 x 140 box (ground at y = 112, head up to y = -28).
 * Like the photos: an upright, egg-shaped body on a big rump, the long hind
 * foot flat on the ground, straight front legs, the head held level. With
 * `wave`, the near front leg reaches forward (waving, pointing, holding).
 *
 * @param {Object} o Options: eye, glasses, wave.
 * @return {string} SVG markup.
 */
const capySitting = ( o = {} ) => `
	<rect x="98" y="58" width="11" height="54" rx="5.5" fill="${ C.furFar }"/>
	<path d="M18 112C6 106 6 80 14 62 24 40 42 26 62 22c18-3 34 4 40 18 6 14 2 32-4 46l-4 26z" fill="${ C.fur }"/>
	<ellipse cx="38" cy="89" rx="23" ry="20" fill="${ C.furShade }"/>
	<path d="M68 21h46c0 13-6 23-14 29l-22-8z" fill="${ C.fur }"/>
	<rect x="30" y="104" width="42" height="8" rx="4" fill="${ C.furFar }"/>
	${ o.wave ? '' : `<rect x="86" y="60" width="12" height="52" rx="6" fill="${ C.fur }"/>` }
	${ head( { x: 62, y: -26, s: 1.05, r: -4, ...o } ) }
	${
		o.wave
			? `<rect x="-6" y="-46" width="12" height="50" rx="6" transform="translate(94 60) rotate(68)" fill="${ C.fur }"/>`
			: ''
	}`;

const shadow = ( cx, cy, rx ) =>
	`<ellipse cx="${ cx }" cy="${ cy }" rx="${ rx }" ry="${ rx / 11 }" fill="${ C.ink }" opacity=".08"/>`;
const place = ( x, y, s, body ) =>
	`<g transform="translate(${ x } ${ y }) scale(${ s })">${ body }</g>`;

// --- Props -----------------------------------------------------------------

const envelope = ( x, y, s = 1, r = 0 ) => `
	<g transform="translate(${ x } ${ y }) rotate(${ r }) scale(${ s })">
		<rect x="-15" y="-10" width="30" height="20" rx="2.5" fill="${ C.paper }" stroke="${ C.line }" stroke-width="2"/>
		<path d="M-13.5 -8.5L0 2l13.5-10.5" fill="none" stroke="${ C.line }" stroke-width="2" stroke-linejoin="round"/>
	</g>`;
const bubble = ( x, y, s = 1 ) => `
	<g transform="translate(${ x } ${ y }) scale(${ s })">
		<path d="M-14 -10h28a4 4 0 0 1 4 4v10a4 4 0 0 1-4 4H-2l-7 6v-6h-5a4 4 0 0 1-4-4V-6a4 4 0 0 1 4-4z" fill="${ C.mist }" stroke="${ C.sage }" stroke-width="2" stroke-linejoin="round"/>
	</g>`;
const card = ( x, y, s = 1 ) => `
	<g transform="translate(${ x } ${ y }) scale(${ s })">
		<rect x="-12" y="-9" width="24" height="18" rx="3" fill="${ C.cream }" stroke="${ C.woodDark }" stroke-width="2"/>
		<path d="M-7 -3h14M-7 3h9" stroke="${ C.woodDark }" stroke-width="2" stroke-linecap="round"/>
	</g>`;
const badge = ( x, y, r, fill, mark ) => `
	<circle cx="${ x }" cy="${ y }" r="${ r }" fill="${ fill }"/>
	<path d="${ mark }" transform="translate(${ x } ${ y }) scale(${ r / 16 })" fill="none" stroke="#fff" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round"/>`;
const CHECK = 'M-7 0l4.5 4.5L7.5-5';
const question = ( x, y, s = 1, color = C.ink ) => `
	<g transform="translate(${ x } ${ y }) scale(${ s })" fill="none" stroke="${ color }" stroke-width="4" stroke-linecap="round">
		<path d="M-7 -8a7.5 7.5 0 1 1 9 7.5c-2 .6-2 2-2 4.5"/>
		<circle cx="0" cy="12" r=".6" stroke-width="4.5"/>
	</g>`;
const ripples = ( list ) =>
	`<path d="${ list
		.map(
			( [ x, y, w ] ) => `M${ x } ${ y }q${ w / 2 } -${ w / 4 } ${ w } 0`
		)
		.join(
			''
		) }" fill="none" stroke="${ C.sageLight }" stroke-width="3" stroke-linecap="round"/>`;

// --- Scenes (240 x 240) ----------------------------------------------------

const SCENES = {
	'1-accueil': {
		title: 'Accueil : Capy salue',
		body: `${ shadow( 112, 204, 78 ) }
	${ place( 34, 70, 1.2, capySitting( { eye: 'happy', wave: true } ) ) }
	<path d="M202 104q8 8 0 18M212 96q13 14 0 32" fill="none" stroke="${ C.sageMid }" stroke-width="3.5" stroke-linecap="round"/>`,
	},
	'2-revue-vide': {
		title: 'Revue vide : Capy se repose dans l’eau',
		body: `<defs><clipPath id="pond"><ellipse cx="120" cy="168" rx="110" ry="42"/></clipPath></defs>
	<ellipse cx="120" cy="168" rx="110" ry="42" fill="${ C.sage }"/>
	<path d="M38 162C44 136 82 126 114 140v22z" fill="${ C.fur }"/>
	${ head( { x: 104, y: 92, s: 1.55, eye: 'closed' } ) }
	<g transform="translate(146 112)">
		<path d="M-14 -2l-7-5 8 .5z" fill="${ C.sage }"/>
		<ellipse cx="-4" cy="0" rx="10" ry="7" fill="${ C.sageMid }"/>
		<circle cx="6" cy="-7" r="5.5" fill="${ C.sageMid }"/>
		<path d="M11 -8l6 2.3-6 2z" fill="${ C.amber }"/>
		<path d="M5 -8q1.5 1.2 3 0" fill="none" stroke="${ C.ink }" stroke-width="1.5" stroke-linecap="round"/>
	</g>
	<path clip-path="url(#pond)" d="M0 158c10-5 20-5 30 0s20 5 30 0 20-5 30 0 20 5 30 0 20-5 30 0 20 5 30 0 20-5 30 0 20 5 30 0V240H0z" fill="${ C.sage }"/>
	${ ripples( [
		[ 40, 182, 18 ],
		[ 150, 192, 22 ],
		[ 196, 170, 16 ],
	] ) }`,
	},
	'3-succes': {
		title: 'Succès : les casiers sont bien rangés',
		body: `${ shadow( 120, 206, 104 ) }
	<rect x="14" y="66" width="122" height="138" rx="8" fill="${ C.wood }"/>
	${ [ 0, 1, 2 ]
		.flatMap( ( row ) =>
			[ 0, 1, 2 ].map(
				( col ) =>
					`<rect x="${ 22 + col * 38 }" y="${ 74 + row * 42 }" width="32" height="36" rx="4" fill="${ C.cream }"/>`
			)
		)
		.join( '' ) }
	${ envelope( 38, 92, 0.75 ) }${ bubble( 76, 92, 0.75 ) }${ card( 114, 92, 0.85 ) }
	${ card( 38, 134, 0.85 ) }${ envelope( 76, 134, 0.75 ) }${ bubble( 114, 134, 0.75 ) }
	${ bubble( 38, 176, 0.75 ) }${ card( 76, 176, 0.85 ) }${ envelope( 114, 176, 0.75 ) }
	${ place( 128, 112, 0.82, capySitting( { eye: 'happy' } ) ) }
	${ badge( 136, 62, 17, C.success, CHECK ) }`,
	},
	'4-erreur-api': {
		title: 'Erreur d’API : Capy perplexe, câble débranché',
		body: `${ shadow( 100, 204, 92 ) }
	<rect x="198" y="112" width="28" height="40" rx="6" fill="${ C.mist }" stroke="${ C.line }" stroke-width="2.5"/>
	<path d="M207 126v8M217 126v8" stroke="${ C.ink }" stroke-width="3" stroke-linecap="round"/>
	${ place( 6, 84, 1, capySitting( { eye: 'puzzled' } ) ) }
	<path d="M96 196c20 6 40 2 58-6" fill="none" stroke="${ C.ink }" stroke-width="4" stroke-linecap="round"/>
	<g transform="translate(160 186) rotate(-24)">
		<rect x="-4" y="-9" width="20" height="18" rx="4" fill="${ C.line }"/>
		<path d="M16 -4h7M16 4h7" stroke="${ C.line }" stroke-width="3" stroke-linecap="round"/>
	</g>
	<path d="M190 150l-8 6M192 160l-10 1M188 168l-8-3" stroke="${ C.danger }" stroke-width="2.5" stroke-linecap="round" opacity=".7"/>
	${ question( 104, 46, 1.25 ) }`,
	},
	'5-traitement-masse': {
		title: 'Traitement en masse : Capy trie une pile',
		body: `${ shadow( 120, 206, 110 ) }
	${ envelope( 26, 152, 1, -14 ) }${ card( 50, 150, 1 ) }${ bubble( 36, 140, 0.95 ) }${ envelope( 52, 132, 0.9, 10 ) }
	<path d="M6 158h64l-6 46H12z" fill="${ C.wood }"/>
	<path d="M4 158h68" stroke="${ C.woodDark }" stroke-width="5" stroke-linecap="round"/>
	<path d="M16 176h44M20 190h36" stroke="${ C.woodDark }" stroke-width="2.5" stroke-linecap="round" opacity=".6"/>
	${ place( 58, 98, 0.8, capySitting( { eye: 'calm', wave: true } ) ) }
	${ [ 0, 1, 2 ]
		.map(
			( i ) =>
				`<path d="M${ 150 + i * 30 } 166h26l-3 38h-20z" fill="${ i === 1 ? C.sageMid : C.sage }"/>`
		)
		.join( '' ) }
	${ envelope( 163, 184, 0.5 ) }${ bubble( 193, 184, 0.5 ) }${ card( 223, 184, 0.55 ) }
	<path d="M172 136q14 4 16 24" fill="none" stroke="${ C.sageLight }" stroke-width="3" stroke-linecap="round" stroke-dasharray="1 6"/>
	${ envelope( 166, 126, 0.62, -10 ) }`,
	},
	'6-mode-demo': {
		title: 'Mode démo : Capy et son petit panneau',
		body: `${ shadow( 112, 204, 100 ) }
	<rect x="183" y="96" width="7" height="108" rx="3" fill="${ C.woodDark }"/>
	<rect x="144" y="54" width="86" height="58" rx="10" fill="${ C.paper }" stroke="${ C.sage }" stroke-width="3.5"/>
	<path d="M167 70l3.5 8.5 8.5 3.5-8.5 3.5-3.5 8.5-3.5-8.5-8.5-3.5 8.5-3.5z" fill="${ C.amber }"/>
	<path d="M188 76h28M188 88h20" stroke="${ C.sageLight }" stroke-width="5" stroke-linecap="round"/>
	${ place( 6, 98, 0.94, capyStanding( { eye: 'calm' } ) ) }`,
	},
	'7-statistiques': {
		title: 'Statistiques : Capy à lunettes et son graphique',
		body: `${ shadow( 116, 204, 104 ) }
	<rect x="138" y="62" width="94" height="112" rx="10" fill="${ C.paper }" stroke="${ C.mist }" stroke-width="4"/>
	<path d="M152 156h66" stroke="${ C.line }" stroke-width="2.5" stroke-linecap="round"/>
	<rect x="156" y="126" width="12" height="30" rx="3" fill="${ C.sageLight }"/>
	<rect x="174" y="108" width="12" height="48" rx="3" fill="${ C.sageMid }"/>
	<rect x="192" y="92" width="12" height="64" rx="3" fill="${ C.sage }"/>
	<rect x="210" y="78" width="12" height="78" rx="3" fill="${ C.amber }"/>
	${ place( 4, 92, 0.98, capySitting( { eye: 'calm', glasses: true, wave: true } ) ) }`,
	},
};

// Character sheet poses (their own boxes).
const POSES = {
	'capy-debout': {
		title: 'Debout, de profil',
		viewBox: '-6 -6 172 124',
		body: capyStanding(),
	},
	'capy-assis': {
		title: 'Assis',
		viewBox: '-6 -34 152 152',
		body: capySitting(),
	},
	'capy-salue': {
		title: 'Assis, patte levée',
		viewBox: '-6 -34 152 152',
		body: capySitting( { eye: 'happy', wave: true } ),
	},
	'capy-tete': {
		title: 'Tête (symbole)',
		viewBox: '0 0 64 64',
		body: readFileSync(
			join( root, 'assets/brand/explorations/capy-symbole-1-disque.svg' ),
			'utf8'
		)
			.replace( /^<svg[^>]*>/, '' )
			.replace( /<\/svg>\s*$/, '' )
			.replace( /<title>[^<]*<\/title>/, '' ),
	},
};

const svgFile = ( dir, name, viewBox, title, body ) => {
	const file = join( dir, `${ name }.svg` );
	writeFileSync(
		file,
		`<svg xmlns="http://www.w3.org/2000/svg" viewBox="${ viewBox }">\n\t<title>${ title }</title>\n\t${ body.trim() }\n</svg>\n`
	);
	return file;
};

mkdirSync( outSvg, { recursive: true } );
mkdirSync( outBoard, { recursive: true } );
const uri = ( file ) =>
	`data:image/svg+xml;base64,${ readFileSync( file ).toString( 'base64' ) }`;

const poses = Object.entries( POSES ).map( ( [ name, p ] ) => ( {
	...p,
	uri: uri(
		svgFile( outSvg, name, p.viewBox, `Capy: ${ p.title }`, p.body )
	),
} ) );
const scenes = Object.entries( SCENES ).map( ( [ name, s ] ) => ( {
	...s,
	uri: uri( svgFile( outSvg, name, '0 0 240 240', s.title, s.body ) ),
} ) );

const swatches = [
	[ 'Pelage', C.fur ],
	[ 'Pattes du fond', C.furFar ],
	[ 'Oreille', C.ear ],
	[ 'Nez', C.nose ],
	[ 'Encre', C.ink ],
	[ 'Eau', C.sage ],
	[ 'Eau claire', C.sageMid ],
	[ 'Reflets', C.sageLight ],
	[ 'Brume', C.mist ],
	[ 'Bois', C.wood ],
	[ 'Crème', C.cream ],
	[ 'Ambre', C.amber ],
];

const html = `<!doctype html>
<meta charset="utf-8">
<title>SortCapy lot 2: Capy</title>
<style>
	body { margin: 0; padding: 32px; width: 1400px; background: #f6f8f3; color: #1f2a22; font: 15px/1.45 -apple-system, "Segoe UI", Roboto, Ubuntu, sans-serif; }
	h1 { margin: 0 0 4px; font-size: 26px; } h2 { margin: 32px 0 12px; font-size: 19px; }
	.lede { margin: 0 0 20px; color: #57655b; max-width: 1000px; }
	.card { background: #fdfefb; border: 1px solid #dde5d6; border-radius: 14px; padding: 18px; }
	.poses { display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; }
	.poses img { width: 100%; height: 190px; object-fit: contain; }
	.label { font-size: 13px; color: #57655b; margin-top: 6px; }
	.swatches { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 16px; }
	.swatch { display: flex; align-items: center; gap: 8px; font-size: 12px; background: #fdfefb; border: 1px solid #dde5d6; border-radius: 10px; padding: 6px 10px 6px 6px; }
	.swatch i { width: 26px; height: 26px; border-radius: 7px; display: block; box-shadow: inset 0 0 0 1px rgb(0 0 0 / .08); }
	.rules { margin: 14px 0 0; padding-left: 20px; color: #3a4a3e; }
	.scenes { display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; }
	.scene .pair { display: flex; gap: 12px; align-items: flex-end; }
	.scene .light { background: #fdfefb; border: 1px solid #dde5d6; border-radius: 10px; }
	.scene .dark { background: #1d2327; border-radius: 10px; }
	.scene img.big { width: 240px; height: 240px; display: block; }
	.scene img.small { width: 96px; height: 96px; display: block; }
</style>
<h1>Capy : fiche personnage et illustrations d’états</h1>
<p class="lede">SVG plats écrits à la main (en code), sans dégradé ni image intégrée. Capy est construit à partir des mêmes pièces dans chaque image : la tête du logo, le même corps, les mêmes pattes.</p>
<div class="card">
	<div class="poses">${ poses
		.map(
			( p ) =>
				`<div><img src="${ p.uri }" alt=""><div class="label">${ p.title }</div></div>`
		)
		.join( '' ) }</div>
	<div class="swatches">${ swatches
		.map(
			( [ name, hex ] ) =>
				`<span class="swatch"><i style="background:${ hex }"></i>${ name } <code>${ hex }</code></span>`
		)
		.join( '' ) }</div>
	<ul class="rules">
		<li>Silhouette d’après photos : debout, le dos est une seule arche, plus haute à la croupe, qui descend jusqu’à la tête ; ni cou ni queue visibles ; pattes avant fines. Assis : torse droit en œuf sur une grosse croupe, long pied arrière à plat, tête tenue droite.</li>
		<li>Toujours de profil, tourné vers la droite ; oreille petite et en arrière ; œil mi-clos par défaut (calme), fermé au repos, en arc quand il est content.</li>
		<li>Aplats seulement : pas de contour autour de Capy, pas de dégradé ; les accessoires ont un trait de 2 px à 240 px.</li>
	</ul>
</div>
<h2>Illustrations d’états (240 px, fond transparent ; à droite, 96 px sur fond sombre)</h2>
<div class="scenes">${ scenes
	.map(
		( s ) => `<div class="card scene">
	<div class="pair"><div class="light"><img class="big" src="${ s.uri }" alt=""></div><div class="dark"><img class="small" src="${ s.uri }" alt=""></div></div>
	<div class="label">${ s.title }</div>
</div>`
	)
	.join( '' ) }</div>
`;

const htmlPath = join( outBoard, 'board.html' );
const pngPath = join( outBoard, 'board.png' );
writeFileSync( htmlPath, html );
const browser = await chromium.launch();
const page = await browser.newPage( {
	viewport: { width: 1464, height: 900 },
	deviceScaleFactor: 1,
} );
await page.goto( `file://${ htmlPath }` );
await page.screenshot( { path: pngPath, fullPage: true } );
await browser.close();
process.stdout.write(
	`${ poses.length + scenes.length } SVG files in ${ outSvg }\nBoard: ${ pngPath }\n`
);
