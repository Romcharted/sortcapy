/**
 * Runs tools/cloud/setup.sh only inside a Claude Code cloud container.
 * Locally and in CI this is a no-op, on every OS (no bash needed).
 */
import { existsSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const isCi = Boolean( process.env.CI || process.env.GITHUB_ACTIONS );
const isCloud =
	process.env.CLAUDE_CODE_REMOTE === 'true' ||
	existsSync( '/root/.ccr/ca-bundle.crt' );

if ( ! isCi && isCloud ) {
	const script = join(
		dirname( fileURLToPath( import.meta.url ) ),
		'setup.sh'
	);
	const result = spawnSync( 'bash', [ script, ...process.argv.slice( 2 ) ], {
		stdio: 'inherit',
	} );
	process.exit( result.status ?? 1 );
}
