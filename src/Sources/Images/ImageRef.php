<?php
/**
 * A local image file an item points to.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Images;

/**
 * Where an item's image is on this server: a Media Library attachment or a
 * file a form plugin keeps. Only files are ever read, never URLs (no request
 * can be pointed at another host or at a private address), and only below
 * an allowed folder: the uploads folder, or the form plugin's own temporary
 * folder. The real path is resolved once, so a symbolic link that leaves the
 * folder is refused.
 */
final class ImageRef {

	/**
	 * Builds a reference; use the named constructors.
	 *
	 * @param string $path          Real path of the file.
	 * @param int    $attachment_id Attachment, 0 for a form plugin's file.
	 */
	private function __construct(
		public readonly string $path,
		public readonly int $attachment_id = 0,
	) {
	}

	/**
	 * An image attachment of the Media Library, if its file is in the uploads
	 * folder.
	 *
	 * @param int $attachment_id Attachment identifier.
	 */
	public static function from_attachment( int $attachment_id ): ?self {
		if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) || ! wp_attachment_is_image( $attachment_id ) ) {
			return null;
		}
		$file = get_attached_file( $attachment_id, true );
		if ( ! is_string( $file ) || '' === $file ) {
			return null;
		}
		$ref = self::from_file( $file, self::uploads_root() );
		return null === $ref ? null : new self( $ref->path, $attachment_id );
	}

	/**
	 * A file below a folder.
	 *
	 * @param string $file File path.
	 * @param string $root Folder it must be in.
	 */
	public static function from_file( string $file, string $root ): ?self {
		if ( '' === $root || '' === $file || str_contains( $file, "\0" ) || 1 === preg_match( '#^[a-z][a-z0-9+.-]*://#i', $file ) ) {
			return null;
		}
		$real_root = realpath( $root );
		$real_file = realpath( $file );
		if ( false === $real_root || false === $real_file || ! is_file( $real_file ) || ! is_readable( $real_file ) ) {
			return null;
		}
		$prefix = rtrim( wp_normalize_path( $real_root ), '/' ) . '/';
		if ( ! str_starts_with( wp_normalize_path( $real_file ), $prefix ) ) {
			return null;
		}
		return new self( $real_file );
	}

	/**
	 * The uploads folder (base directory of every site's Media Library).
	 */
	public static function uploads_root(): string {
		$uploads = wp_get_upload_dir();
		return is_string( $uploads['basedir'] ) ? $uploads['basedir'] : '';
	}
}
