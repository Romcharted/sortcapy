<?php
/**
 * Turns a local image into one a model can read, without what it should not.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Images;

use SortCapy\Jev\ImageSupport;
use SortCapy\Jev\PreparedImage;
use WP_Error;
use WP_Image_Editor;

/**
 * No image leaves the site as it is stored:
 *
 * 1. Checked before it is decoded: at most 10 MB and 40 megapixels (an image
 *    bomb is refused before it fills the memory), a type read from the bytes
 *    (JPEG, PNG, WebP, or the first frame of a GIF) that the file name agrees
 *    with: a script with an image header is refused.
 * 2. Re-encoded with WordPress' image editor, preferably GD, which writes no
 *    metadata: rotated upright from its EXIF orientation, scaled down to the
 *    Source's longest side and the model's, JPEG (PNG only for transparency
 *    the model reads), quality lowered until the model's size limit fits.
 * 3. Checked after: an output that still carries EXIF, XMP or text chunks
 *    (an editor that kept them) is not sent.
 *
 * Nothing is written anywhere but a temporary file, deleted at once.
 */
final class ImagePreparer {

	/**
	 * Largest file read, in bytes.
	 */
	public const MAX_SOURCE_BYTES = 10 * 1048576;

	/**
	 * Largest image decoded, in pixels.
	 */
	public const MAX_PIXELS = 40000000;

	/**
	 * Types read.
	 */
	public const SOURCE_TYPES = array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' );

	/**
	 * Why an image is not sent (stored with the decision, 32 characters at most).
	 */
	public const SKIP_TEXT_ONLY  = 'model_text_only';
	public const SKIP_TYPE       = 'type';
	public const SKIP_TOO_LARGE  = 'too_large';
	public const SKIP_TOO_SMALL  = 'too_small';
	public const SKIP_UNREADABLE = 'unreadable';
	public const SKIP_METADATA   = 'metadata';
	public const SKIP_LIMIT      = 'limit';
	public const SKIP_REJECTED   = 'image_rejected';

	/**
	 * JPEG qualities tried, best first.
	 */
	private const QUALITIES = array( 82, 70, 58, 46 );

	/**
	 * Times the image is scaled down again (×0.75) when the lowest quality
	 * is still too large.
	 */
	private const SHRINKS = 4;

	/**
	 * Prepares an item's images for a model, at most $max of them.
	 *
	 * @param ImageRef[]   $refs    The item's images.
	 * @phpstan-param list<ImageRef> $refs
	 * @param ImageSupport $support What the model takes.
	 * @param int          $max     Most images (the Source's setting).
	 * @param int          $side    Longest side (the Source's setting).
	 */
	public function prepare_all( array $refs, ImageSupport $support, int $max, int $side ): PreparedSet {
		if ( array() === $refs ) {
			return new PreparedSet();
		}
		if ( ! $support->sends() ) {
			return new PreparedSet( array(), self::SKIP_TEXT_ONLY );
		}

		$limit  = max( 1, min( $max, $support->max_count ) );
		$images = array();
		$note   = null;
		foreach ( $refs as $ref ) {
			if ( count( $images ) >= $limit ) {
				$note = $note ?? self::SKIP_LIMIT;
				break;
			}
			$image = $this->prepare( $ref, $support, $side );
			if ( is_string( $image ) ) {
				$note = $note ?? $image;
				continue;
			}
			$images[] = $image;
		}
		return new PreparedSet( $images, $note );
	}

	/**
	 * Prepares one image, or says why it cannot be sent (a SKIP_ code).
	 *
	 * @param ImageRef     $ref     Local file.
	 * @param ImageSupport $support What the model takes.
	 * @param int          $side    Longest side wanted, in pixels.
	 */
	public function prepare( ImageRef $ref, ImageSupport $support, int $side ): PreparedImage|string {
		$path  = $ref->path;
		$bytes = @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A file deleted meanwhile is an unreadable image, not a warning.
		if ( false === $bytes || 0 === $bytes ) {
			return self::SKIP_UNREADABLE;
		}
		if ( $bytes > self::MAX_SOURCE_BYTES ) {
			return self::SKIP_TOO_LARGE;
		}

		$mime = wp_get_image_mime( $path );
		if ( ! is_string( $mime ) || ! in_array( $mime, self::SOURCE_TYPES, true ) ) {
			return self::SKIP_TYPE;
		}
		// The name must agree with the bytes: a .php file with a GIF header is
		// not an image.
		$check = wp_check_filetype_and_ext( $path, wp_basename( $path ), self::mimes() );
		if ( ! is_string( $check['type'] ) || $check['type'] !== $mime ) {
			return self::SKIP_TYPE;
		}

		$size = wp_getimagesize( $path );
		if ( ! is_array( $size ) || (int) $size[0] <= 0 || (int) $size[1] <= 0 ) {
			return self::SKIP_UNREADABLE;
		}
		if ( (int) $size[0] * (int) $size[1] > self::MAX_PIXELS ) {
			return self::SKIP_TOO_LARGE;
		}

		$editor = self::editor( $path );
		if ( null === $editor ) {
			return self::SKIP_UNREADABLE;
		}
		$editor->maybe_exif_rotate();

		$side = max( 1, min( $side, $support->max_side ) );
		$out  = 'image/png' === $mime && in_array( 'image/png', $support->mimes, true ) && self::png_has_alpha( $path ) ? 'image/png' : 'image/jpeg';

		for ( $shrink = 0; $shrink <= self::SHRINKS; $shrink++ ) {
			// Only ever scales down; a smaller image keeps its size.
			$editor->resize( $side, $side, false );
			$dimensions = $editor->get_size();
			$width      = (int) $dimensions['width'];
			$height     = (int) $dimensions['height'];
			if ( min( $width, $height ) < $support->min_side ) {
				return self::SKIP_TOO_SMALL;
			}

			foreach ( 'image/png' === $out ? array( 100 ) : self::QUALITIES as $quality ) {
				$editor->set_quality( $quality );
				$encoded = self::encode( $editor, $out );
				if ( null === $encoded ) {
					return self::SKIP_UNREADABLE;
				}
				if ( strlen( $encoded ) <= $support->max_bytes ) {
					return self::has_metadata( $encoded, $out ) ? self::SKIP_METADATA : new PreparedImage( $out, $encoded, $width, $height );
				}
			}
			$side = (int) floor( max( $width, $height ) * 0.75 );
		}//end for
		return self::SKIP_TOO_LARGE;
	}

	/**
	 * Whether an encoded image still carries metadata: EXIF or XMP (JPEG
	 * APP1), Photoshop/IPTC (APP13), or PNG eXIf and text chunks.
	 *
	 * @param string $bytes Encoded image.
	 * @param string $mime  Its type.
	 */
	public static function has_metadata( string $bytes, string $mime ): bool {
		if ( 'image/png' === $mime ) {
			$offset = 8;
			$length = strlen( $bytes );
			while ( $offset + 8 <= $length ) {
				$chunk = unpack( 'Nsize', substr( $bytes, $offset, 4 ) );
				$type  = substr( $bytes, $offset + 4, 4 );
				if ( in_array( $type, array( 'eXIf', 'tEXt', 'iTXt', 'zTXt' ), true ) ) {
					return true;
				}
				if ( 'IEND' === $type || ! is_array( $chunk ) ) {
					return false;
				}
				$offset += 12 + (int) $chunk['size'];
			}
			return false;
		}

		// JPEG: walk the segments up to the image data (SOS).
		$offset = 2;
		$length = strlen( $bytes );
		while ( $offset + 4 <= $length && "\xFF" === $bytes[ $offset ] ) {
			$marker = ord( $bytes[ $offset + 1 ] );
			if ( 0xDA === $marker ) {
				return false;
			}
			if ( 0xE1 === $marker || 0xED === $marker ) {
				return true;
			}
			$size = unpack( 'nsize', substr( $bytes, $offset + 2, 2 ) );
			if ( ! is_array( $size ) ) {
				return false;
			}
			$offset += 2 + (int) $size['size'];
		}
		return false;
	}

	/**
	 * Whether a PNG has an alpha channel (colour type 4 or 6) or a
	 * transparency chunk.
	 *
	 * @param string $path File.
	 */
	public static function png_has_alpha( string $path ): bool {
		$head = (string) file_get_contents( $path, false, null, 0, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file's header.
		if ( strlen( $head ) < 26 ) {
			return false;
		}
		return in_array( ord( $head[25] ), array( 4, 6 ), true ) || str_contains( $head, 'tRNS' );
	}

	/**
	 * Image types accepted by name.
	 *
	 * @return array<string, string>
	 */
	private static function mimes(): array {
		return array(
			'jpg|jpeg|jpe' => 'image/jpeg',
			'png'          => 'image/png',
			'webp'         => 'image/webp',
			'gif'          => 'image/gif',
		);
	}

	/**
	 * WordPress' image editor for a file, GD first: it writes no metadata.
	 *
	 * @param string $path File.
	 */
	private static function editor( string $path ): ?WP_Image_Editor {
		$gd_first = static function ( array $editors ): array {
			return in_array( 'WP_Image_Editor_GD', $editors, true ) ? array( 'WP_Image_Editor_GD' ) : $editors;
		};
		add_filter( 'wp_image_editors', $gd_first, PHP_INT_MAX );
		$editor = wp_get_image_editor( $path );
		remove_filter( 'wp_image_editors', $gd_first, PHP_INT_MAX );

		if ( $editor instanceof WP_Error ) {
			// GD cannot read this type here: the site's other editor.
			$editor = wp_get_image_editor( $path );
		}
		if ( $editor instanceof WP_Error ) {
			return null;
		}
		if ( ! $editor instanceof WP_Image_Editor ) {
			return null;
		}
		return $editor;
	}

	/**
	 * Encodes the editor's image through a temporary file, deleted at once.
	 *
	 * @param WP_Image_Editor $editor Editor.
	 * @param string          $mime   Output type.
	 */
	private static function encode( WP_Image_Editor $editor, string $mime ): ?string {
		// A site that turns uploads into WebP or AVIF must not change the
		// type a model reads.
		$keep  = static fn (): array => array();
		add_filter( 'image_editor_output_format', $keep, PHP_INT_MAX );
		$temp  = wp_tempnam( 'sortcapy-image' );
		$saved = $editor->save( $temp, $mime );
		remove_filter( 'image_editor_output_format', $keep, PHP_INT_MAX );

		$files = array( $temp );
		$bytes = null;
		if ( is_array( $saved ) && isset( $saved['path'] ) && is_string( $saved['path'] ) ) {
			$files[] = $saved['path'];
			$read    = file_get_contents( $saved['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Our own temporary file.
			$bytes   = false === $read || '' === $read ? null : $read;
		}
		foreach ( array_unique( $files ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		return $bytes;
	}
}
