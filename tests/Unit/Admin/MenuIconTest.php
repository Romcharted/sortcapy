<?php
/**
 * Unit tests for the admin menu icon.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Admin;

use SortCapy\Admin\Menu;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Admin\Menu
 */
final class MenuIconTest extends TestCase {

	private const PREFIX = 'data:image/svg+xml;base64,';

	/**
	 * Decodes the data URI of Menu::ICON.
	 */
	private function decoded_icon(): string {
		$this->assertStringStartsWith( self::PREFIX, Menu::ICON, 'WordPress only recolours base64 SVG data URIs.' );
		$svg = base64_decode( substr( Menu::ICON, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reads back a data URI.
		$this->assertIsString( $svg );
		return $svg;
	}

	public function test_icon_matches_the_brand_file(): void {
		$file = dirname( __DIR__, 3 ) . '/assets/brand/menu-icon.svg';
		$this->assertSame(
			(string) file_get_contents( $file ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file of the repository.
			$this->decoded_icon(),
			'Run npm run brand:export and copy the new data URI into Menu::ICON.'
		);
	}

	public function test_icon_uses_fills_only(): void {
		$svg = $this->decoded_icon();
		// svg-painter.js rewrites fill="…" to the menu colour: strokes, masks or
		// styles would keep their own colour.
		$this->assertStringContainsString( 'viewBox="0 0 20 20"', $svg );
		$this->assertStringContainsString( 'fill="', $svg );
		$this->assertStringNotContainsString( 'stroke', $svg );
		$this->assertStringNotContainsString( '<mask', $svg );
		$this->assertStringNotContainsString( 'style=', $svg );
	}
}
