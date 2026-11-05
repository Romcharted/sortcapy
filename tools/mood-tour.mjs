/**
 * `npm run mood:tour [-- <mood>…]`: for each mood (all of them by default,
 * plus "default"), builds the admin with it, runs tests/e2e/moods.spec.ts on
 * the test site (:8889) and saves the screenshots in
 * docs/screenshots/lot-2/moods/<mood>/. Then rebuilds the default tokens and
 * renders the comparison board (tools/mood-board.mjs). `--grep=<text>` only
 * retakes the matching screenshots and keeps the others. Development only.
 */
import { spawnSync } from 'node:child_process';
import { mkdirSync, readdirSync, rmSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const require = createRequire( import.meta.url );
const wpScripts = join(
	dirname( require.resolve( '@wordpress/scripts/package.json' ) ),
	'bin/wp-scripts.js'
);
const all = [
	'default',
	...readdirSync( join( root, 'assets/src/styles/moods' ) )
		.filter( ( file ) => file.endsWith( '.css' ) )
		.map( ( file ) => file.slice( 0, -4 ) )
		.sort(),
];
const requested = process.argv
	.slice( 2 )
	.filter( ( arg ) => ! arg.startsWith( '--' ) );
const moods = requested.length ? requested : all;
const grep = process.argv
	.find( ( arg ) => arg.startsWith( '--grep=' ) )
	?.slice( 7 );

const run = ( args, env = {} ) =>
	spawnSync( process.execPath, args, {
		cwd: root,
		stdio: 'inherit',
		env: { ...process.env, ...env },
	} ).status;

let failed = false;
for ( const mood of moods ) {
	process.stdout.write( `\n▶ Mood tour: ${ mood }\n` );
	if ( run( [ 'tools/mood.mjs', mood ] ) !== 0 ) {
		failed = true;
		continue;
	}
	const dir = join( root, 'docs/screenshots/lot-2/moods', mood );
	if ( ! grep ) {
		rmSync( dir, { recursive: true, force: true } );
	}
	mkdirSync( dir, { recursive: true } );
	const status = run(
		[
			wpScripts,
			'test-playwright',
			'--wp-env-config=.wp-env.test.json',
			'tests/e2e/moods.spec.ts',
			...( grep ? [ `--grep=${ grep }` ] : [] ),
		],
		{ SORTCAPY_MOOD: mood, SORTCAPY_SCREENSHOTS_DIR: dir }
	);
	failed ||= status !== 0;
}

process.stdout.write( '\n▶ Back to the default tokens\n' );
run( [ 'tools/mood.mjs', 'default' ] );
if ( ! failed ) {
	failed = run( [ 'tools/mood-board.mjs' ] ) !== 0;
}
process.exit( failed ? 1 : 0 );
