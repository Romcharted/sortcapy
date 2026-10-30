<?php
/**
 * Builds the distributable plugin in dist/sortcapy/ and, with --zip,
 * sortcapy.zip (plugin folder at the root, ready for Plugins > Add New).
 *
 *   php tools/dist.php        Build dist/sortcapy/
 *   php tools/dist.php --zip  Build dist/sortcapy/ and sortcapy.zip
 *
 * Steps: copy the repository minus .distignore, install production Composer
 * dependencies in the copy (the repository's own vendor/ keeps its dev tools),
 * then remove VCS folders from vendor/. build/ must exist (npm run build).
 * Plain PHP CLI on purpose: Composer already requires PHP, so it works on
 * Linux, macOS and Windows alike.
 *
 * @package SortCapy
 */

declare(strict_types=1);

$root   = dirname( __DIR__ );
$dist   = $root . '/dist/sortcapy';
$zip    = in_array( '--zip', $argv, true );
$output = $root . '/sortcapy.zip';

/**
 * Prints a message and stops.
 *
 * @param string $message Error message.
 */
function sortcapy_fail( string $message ): never {
	fwrite( STDERR, "dist: $message\n" );
	exit( 1 );
}

/**
 * Deletes a file or folder recursively.
 *
 * @param string $path Path to delete.
 */
function sortcapy_remove( string $path ): void {
	if ( is_link( $path ) || is_file( $path ) ) {
		unlink( $path );
		return;
	}
	if ( ! is_dir( $path ) ) {
		return;
	}
	foreach ( scandir( $path ) as $entry ) {
		if ( '.' !== $entry && '..' !== $entry ) {
			sortcapy_remove( $path . '/' . $entry );
		}
	}
	rmdir( $path );
}

/**
 * Whether a path relative to the root matches a .distignore pattern.
 *
 * @param string       $relative Path relative to the root, with forward slashes.
 * @param list<string> $patterns Patterns from .distignore.
 */
function sortcapy_ignored( string $relative, array $patterns ): bool {
	foreach ( $patterns as $pattern ) {
		if ( str_starts_with( $pattern, '/' ) ) {
			if ( fnmatch( ltrim( rtrim( $pattern, '/' ), '/' ), $relative, FNM_PATHNAME ) ) {
				return true;
			}
		} elseif ( fnmatch( rtrim( $pattern, '/' ), basename( $relative ) ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Copies $source to $target, skipping ignored paths.
 *
 * @param string       $source   Absolute source folder.
 * @param string       $target   Absolute target folder.
 * @param string       $relative Current path relative to the root.
 * @param list<string> $patterns Patterns from .distignore.
 */
function sortcapy_copy( string $source, string $target, string $relative, array $patterns ): void {
	if ( ! is_dir( $target ) ) {
		mkdir( $target, 0755, true );
	}
	foreach ( scandir( $source ) as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}
		$path = ltrim( $relative . '/' . $entry, '/' );
		if ( sortcapy_ignored( $path, $patterns ) ) {
			continue;
		}
		if ( is_dir( $source . '/' . $entry ) ) {
			sortcapy_copy( $source . '/' . $entry, $target . '/' . $entry, $path, $patterns );
		} else {
			copy( $source . '/' . $entry, $target . '/' . $entry );
		}
	}
}

if ( ! is_file( $root . '/build/index.asset.php' ) ) {
	sortcapy_fail( 'build/ is missing, run `npm run build` first.' );
}

$patterns = array_values(
	array_filter(
		array_map( 'trim', file( $root . '/.distignore' ) ),
		static fn ( string $line ): bool => '' !== $line && ! str_starts_with( $line, '#' )
	)
);

sortcapy_remove( $root . '/dist' );
sortcapy_copy( $root, $dist, '', $patterns );

// Production dependencies only, installed in the copy.
copy( $root . '/composer.lock', $dist . '/composer.lock' );
$command = sprintf(
	'composer install --working-dir=%s --no-dev --optimize-autoloader --no-interaction --no-progress --quiet',
	escapeshellarg( $dist )
);
passthru( $command, $status );
if ( 0 !== $status ) {
	sortcapy_fail( 'composer install failed.' );
}
unlink( $dist . '/composer.lock' );

// Drop VCS metadata (present when Composer installed from source).
$vcs = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $dist . '/vendor', FilesystemIterator::SKIP_DOTS ),
	RecursiveIteratorIterator::SELF_FIRST
);
$to_remove = array();
foreach ( $vcs as $file ) {
	if ( in_array( $file->getFilename(), array( '.git', '.github', '.gitattributes', '.gitignore' ), true ) ) {
		$to_remove[] = $file->getPathname();
	}
}
array_map( 'sortcapy_remove', $to_remove );

echo "Built dist/sortcapy/\n";

if ( ! $zip ) {
	exit( 0 );
}

if ( is_file( $output ) ) {
	unlink( $output );
}
$archive = new ZipArchive();
if ( true !== $archive->open( $output, ZipArchive::CREATE ) ) {
	sortcapy_fail( 'cannot create sortcapy.zip.' );
}
$files = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $dist, FilesystemIterator::SKIP_DOTS )
);
$count = 0;
foreach ( $files as $file ) {
	$relative = 'sortcapy/' . str_replace( '\\', '/', substr( $file->getPathname(), strlen( $dist ) + 1 ) );
	$archive->addFile( $file->getPathname(), $relative );
	++$count;
}
$archive->close();

printf( "Created sortcapy.zip (%d files, %s KB)\n", $count, number_format( filesize( $output ) / 1024 ) );
