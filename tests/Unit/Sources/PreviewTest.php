<?php
/**
 * Preview of a classified object.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Sources;

use Brain\Monkey\Functions;
use SortCapy\Sources\Preview;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Sources\Preview
 */
final class PreviewTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Functions\when( 'esc_url_raw' )->alias( static fn ( $url, $protocols = null ) => in_array( parse_url( (string) $url, PHP_URL_SCHEME ), (array) $protocols, true ) ? (string) $url : '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Test stub.
	}

	public function test_only_http_links_reach_the_review_screen(): void {
		$edit = 'https://example.org/wp-admin/comment.php?action=editcomment&c=7';
		$this->assertSame( $edit, ( new Preview( 'Post', 'Hello', 'Ada', $edit ) )->to_array()['url'] );
		$this->assertSame( '', ( new Preview( 'Post', 'Hello', 'Ada', 'javascript:alert(1)' ) )->to_array()['url'], 'A Source of another plugin cannot put a script in the link.' );
		$this->assertSame( '', ( new Preview( 'Post', 'Hello' ) )->to_array()['url'] );
	}
}
