/**
 * `npm run screenshots [-- <dir>] [--grep=<text>]`: builds the admin, runs
 * tests/e2e/screenshots.spec.ts on the test site (:8889) and saves one
 * screenshot per SortCapy screen and state in <dir> (default
 * docs/screenshots/lot-2/admin). `--grep=<text>` only retakes the matching
 * screenshots and keeps the others. Fake keys and mocked Jev responses only.
 */
import { spawnSync } from 'node:child_process';
import { mkdirSync, rmSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const require = createRequire( import.meta.url );
const wpScripts = join(
	dirname( require.resolve( '@wordpress/scripts/package.json' ) ),
	'bin/wp-scripts.js'
);
const dirArg = process.argv
	.slice( 2 )
	.find( ( arg ) => ! arg.startsWith( '--' ) );
const dir = dirArg
	? resolve( dirArg )
	: join( root, 'docs/screenshots/lot-2/admin' );
const grep = process.argv
	.find( ( arg ) => arg.startsWith( '--grep=' ) )
	?.slice( 7 );

const run = ( args, env = {} ) =>
	spawnSync( process.execPath, args, {
		cwd: root,
		stdio: 'inherit',
		env: { ...process.env, ...env },
	} ).status;

if ( run( [ wpScripts, 'build' ] ) !== 0 ) {
	process.exit( 1 );
}
if ( ! grep ) {
	rmSync( dir, { recursive: true, force: true } );
}
mkdirSync( dir, { recursive: true } );
process.exit(
	run(
		[
			wpScripts,
			'test-playwright',
			'--wp-env-config=.wp-env.test.json',
			'tests/e2e/screenshots.spec.ts',
			...( grep ? [ `--grep=${ grep }` ] : [] ),
		],
		{ SORTCAPY_SCREENSHOTS_DIR: dir }
	) === 0
		? 0
		: 1
);
