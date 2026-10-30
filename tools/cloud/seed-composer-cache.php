<?php
/**
 * Cloud sessions only: seeds Composer's file cache for packages that Packagist
 * publishes as GitHub API zipballs without a git source (e.g. phpstan/phpstan).
 *
 * The sandbox proxy refuses api.github.com for repositories outside the session
 * but serves anonymous git reads, so the archive is rebuilt with `git archive`
 * from the exact commit pinned in composer.lock and stored under the cache key
 * Composer computes (name/sha1(url).zip). Called by tools/cloud/setup.sh.
 *
 * @package SortCapy
 */

declare(strict_types=1);

$root = dirname( __DIR__, 2 );
$lock = json_decode( (string) file_get_contents( $root . '/composer.lock' ), true );
if ( ! is_array( $lock ) ) {
	fwrite( STDERR, "composer.lock not found or invalid.\n" );
	exit( 0 );
}

$cache_dir = trim( (string) shell_exec( 'composer config --global cache-files-dir 2>/dev/null' ) );
if ( '' === $cache_dir ) {
	exit( 0 );
}

$packages = array_merge( $lock['packages'] ?? array(), $lock['packages-dev'] ?? array() );
foreach ( $packages as $package ) {
	$url = $package['dist']['url'] ?? '';
	if ( isset( $package['source'] ) || ! preg_match( '#^https://api\.github\.com/repos/([^/]+)/([^/]+)/zipball/([0-9a-f]{40})$#', $url, $m ) ) {
		continue;
	}
	[ , $owner, $repo, $ref ] = $m;
	$target                   = $cache_dir . '/' . $package['name'] . '/' . sha1( $url ) . '.zip';
	if ( is_file( $target ) ) {
		continue;
	}
	@mkdir( dirname( $target ), 0777, true );
	$tmp = sys_get_temp_dir() . '/sortcapy-seed-' . $repo . '-' . $ref;
	$cmd = sprintf(
		'rm -rf %1$s && git init -q %1$s && git -C %1$s fetch -q --depth 1 %2$s %3$s && git -C %1$s archive --format=zip --prefix=%4$s/ -o %5$s FETCH_HEAD && rm -rf %1$s',
		escapeshellarg( $tmp ),
		escapeshellarg( "https://github.com/$owner/$repo" ),
		escapeshellarg( $ref ),
		escapeshellarg( "$owner-$repo-" . substr( $ref, 0, 7 ) ),
		escapeshellarg( $target )
	);
	passthru( $cmd, $status );
	echo ( 0 === $status ? 'Seeded ' : 'Could not seed ' ) . $package['name'] . ' ' . $package['version'] . "\n";
}//end foreach
