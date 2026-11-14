<?php
/**
 * Colours of the weekly summary e-mail.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Digest;

/**
 * The Matcha palette of the admin (`assets/src/styles/tokens.css`, see
 * docs/brand.md), copied as plain values: mail clients do not read CSS
 * variables. `tests/Unit/Digest/PaletteTest.php` reads tokens.css and fails
 * when a value here no longer matches its token, so a change of art
 * direction cannot leave the e-mail behind.
 */
final class Palette {

	/**
	 * Token name => colour.
	 */
	public const TOKENS = array(
		'background'           => '#f6f8f3',
		'foreground'           => '#1f2a22',
		'card'                 => '#fdfefb',
		'primary'              => '#3d6b4f',
		'primary-foreground'   => '#ffffff',
		'secondary'            => '#e3ecdc',
		'secondary-foreground' => '#2f5340',
		'muted'                => '#edf1e8',
		'muted-foreground'     => '#57655b',
		'destructive'          => '#b42318',
		'success'              => '#2f7a3f',
		'border'               => '#dde5d6',
	);

	/**
	 * Corner radius of the cards, in pixels (`--radius: 0.875rem`).
	 */
	public const RADIUS = 14;

	/**
	 * The system font stack of wp-admin (docs/brand.md: nothing embedded).
	 */
	public const FONT = "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen-Sans, Ubuntu, Cantarell, 'Helvetica Neue', Arial, sans-serif";

	/**
	 * A colour of the palette.
	 *
	 * @param string $token Token name, without the leading dashes.
	 */
	public static function color( string $token ): string {
		return self::TOKENS[ $token ] ?? self::TOKENS['foreground'];
	}
}
