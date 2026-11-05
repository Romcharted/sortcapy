/**
 * `npm run mood -- <name> [--watch]`: rebuilds the admin with one of the lot 2
 * moods (assets/src/styles/moods/<name>.css) instead of tokens.css, so it can
 * be compared live on the dev site. `npm run mood -- default` (or a plain
 * `npm run build`) goes back to the shipped tokens. `npm run mood` alone lists
 * the moods. Development only: nothing here is shipped with the plugin.
 */
import { spawnSync } from 'node:child_process';
import { readdirSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const moodsDir = join( root, 'assets/src/styles/moods' );
const moods = readdirSync( moodsDir )
	.filter( ( file ) => file.endsWith( '.css' ) )
	.map( ( file ) => file.slice( 0, -4 ) )
	.sort();

const args = process.argv.slice( 2 );
const watch = args.includes( '--watch' );
const name = args.find( ( arg ) => ! arg.startsWith( '--' ) );

if ( ! name ) {
	process.stdout.write(
		`Moods: ${ moods.join( ', ' ) }, default\n` +
			'Usage: npm run mood -- <name> [--watch]\n'
	);
	process.exit( 0 );
}
if ( name !== 'default' && ! moods.includes( name ) ) {
	process.stderr.write(
		`Unknown mood "${ name }". Moods: ${ moods.join( ', ' ) }, default\n`
	);
	process.exit( 1 );
}

const require = createRequire( import.meta.url );
const wpScripts = join(
	dirname( require.resolve( '@wordpress/scripts/package.json' ) ),
	'bin/wp-scripts.js'
);

process.stdout.write(
	`Building the admin with the "${ name }" mood${
		watch ? ' (watching)' : ''
	}…\n`
);
const { status } = spawnSync(
	process.execPath,
	[ wpScripts, watch ? 'start' : 'build' ],
	{
		cwd: root,
		stdio: 'inherit',
		env: {
			...process.env,
			SORTCAPY_MOOD: name === 'default' ? '' : name,
		},
	}
);
if ( status === 0 ) {
	process.stdout.write(
		`Done: reload http://localhost:8888/wp-admin/admin.php?page=sortcapy to see "${ name }".\n`
	);
}
process.exit( status ?? 1 );
