/**
 * `npm run check`: runs every quality gate in sequence and prints a summary.
 * Every step runs even if an earlier one fails; the exit code is non-zero if
 * any step failed. The wp-env environments must be running (npm run env:start).
 */
import { spawnSync } from 'node:child_process';

const steps = [
	[ 'PHP lint (PHPCS)', 'composer', [ 'lint' ] ],
	[ 'PHP static analysis (PHPStan)', 'composer', [ 'analyse' ] ],
	[ 'PHP unit tests', 'composer', [ 'test:unit' ] ],
	[ 'JS and CSS lint', 'npm', [ 'run', 'lint' ] ],
	[ 'TypeScript', 'npm', [ 'run', 'typecheck' ] ],
	[ 'JS unit tests', 'npm', [ 'run', 'test:unit' ] ],
	[ 'Translations', 'npm', [ 'run', 'i18n:check' ] ],
	[ 'Build', 'npm', [ 'run', 'build' ] ],
	[ 'PHP integration tests', 'npm', [ 'run', 'test:integration' ] ],
	[ 'E2E tests', 'npm', [ 'run', 'test:e2e' ] ],
	[ 'Plugin Check', 'npm', [ 'run', 'plugin-check' ] ],
];

const results = [];
for ( const [ label, command, args ] of steps ) {
	process.stdout.write( `\n\x1b[1m▶ ${ label }\x1b[0m\n` );
	const start = Date.now();
	const { status } = spawnSync( command, args, {
		stdio: 'inherit',
		shell: process.platform === 'win32',
	} );
	results.push( {
		label,
		ok: status === 0,
		seconds: ( ( Date.now() - start ) / 1000 ).toFixed( 1 ),
	} );
}

process.stdout.write( '\n\x1b[1mSummary\x1b[0m\n' );
for ( const { label, ok, seconds } of results ) {
	process.stdout.write(
		`  ${ ok ? '\x1b[32m✔' : '\x1b[31m✘' }\x1b[0m ${ label.padEnd( 32 ) } ${ seconds }s\n`
	);
}

const failed = results.filter( ( result ) => ! result.ok ).length;
process.stdout.write(
	failed
		? `\n\x1b[31m${ failed } step(s) failed.\x1b[0m\n`
		: '\n\x1b[32mAll checks passed.\x1b[0m\n'
);
process.exit( failed ? 1 : 0 );
