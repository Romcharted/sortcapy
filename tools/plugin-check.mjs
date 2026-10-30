/**
 * Runs Plugin Check (WP-CLI, in the wp-env development site) against the
 * distributable build, the way wordpress.org sees the plugin.
 *
 * dist/sortcapy/ (built by tools/dist.php) is copied into the site as
 * `sortcapy-dist`, checked with the `sortcapy` slug while the development
 * copy is skipped for this WP-CLI run, then removed.
 */
import { spawnSync } from 'node:child_process';

const wpEnv = ( ...args ) =>
	spawnSync( 'npx', [ 'wp-env', 'run', 'cli', ...args ], {
		stdio: 'inherit',
		shell: process.platform === 'win32',
	} ).status;

const target = 'wp-content/plugins/sortcapy-dist';

wpEnv( 'rm', '-rf', target );
if (
	wpEnv( 'cp', '-r', 'wp-content/plugins/sortcapy/dist/sortcapy', target ) !==
	0
) {
	process.exit( 1 );
}

const status = wpEnv(
	'wp',
	'plugin',
	'check',
	'sortcapy-dist',
	'--slug=sortcapy',
	'--skip-plugins=sortcapy',
	'--require=./wp-content/plugins/plugin-check/cli.php',
	'--format=strict-table',
	...process.argv.slice( 2 )
);

wpEnv( 'rm', '-rf', target );
process.exit( status ?? 1 );
