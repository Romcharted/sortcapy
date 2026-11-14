<?php
/**
 * The e-mail palette follows the admin tokens.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Digest;

use PHPUnit\Framework\TestCase;
use SortCapy\Digest\Palette;

/**
 * Mail clients do not read CSS variables, so the e-mail copies the colours of
 * `assets/src/styles/tokens.css`: this test fails when the art direction
 * changes there and not here.
 *
 * @covers \SortCapy\Digest\Palette
 */
final class PaletteTest extends TestCase {

	/**
	 * A hex colour in six lower-case digits.
	 *
	 * @param string $hex Colour.
	 */
	private static function normalize( string $hex ): string {
		$hex = strtolower( ltrim( trim( $hex ), '#' ) );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		return '#' . $hex;
	}

	public function test_every_colour_matches_its_token(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 3 ) . '/assets/src/styles/tokens.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of the repository.
		$this->assertNotSame( '', $css );

		foreach ( Palette::TOKENS as $token => $colour ) {
			$this->assertSame(
				1,
				preg_match( '/--' . preg_quote( $token, '/' ) . ':\s*(#[0-9a-fA-F]{3,6})\s*;/', $css, $match ),
				"--{$token} is not a hex colour of tokens.css any more."
			);
			$this->assertSame( self::normalize( $match[1] ), self::normalize( $colour ), "--{$token} changed in tokens.css." );
		}
	}

	public function test_an_unknown_token_falls_back_to_the_text_colour(): void {
		$this->assertSame( Palette::TOKENS['foreground'], Palette::color( 'nope' ) );
	}
}
