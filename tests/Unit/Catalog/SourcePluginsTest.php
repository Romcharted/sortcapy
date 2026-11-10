<?php
/**
 * Ties Sources to their plugins.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Catalog;

use SortCapy\Catalog\SourcePlugins;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Catalog\SourcePlugins
 */
final class SourcePluginsTest extends TestCase {

	private const DIR = '/var/www/html/wp-content/plugins';

	private const PLUGINS = array(
		'hello.php',
		'akismet/akismet.php',
		'example-source-for-sortcapy/example-source-for-sortcapy.php',
		'sortcapy/sortcapy.php',
	);

	public function test_a_class_file_belongs_to_the_plugin_of_its_folder(): void {
		$this->assertSame(
			'example-source-for-sortcapy/example-source-for-sortcapy.php',
			SourcePlugins::owner( self::DIR . '/example-source-for-sortcapy/includes/class-guestbook-source.php', self::DIR, self::PLUGINS )
		);
		$this->assertSame( 'sortcapy/sortcapy.php', SourcePlugins::owner( self::DIR . '/sortcapy/src/Sources/Comments/CommentsSource.php', self::DIR . '/', self::PLUGINS ) );
	}

	public function test_a_single_file_plugin_owns_its_file_only(): void {
		$this->assertSame( 'hello.php', SourcePlugins::owner( self::DIR . '/hello.php', self::DIR, self::PLUGINS ) );
		$this->assertSame( '', SourcePlugins::owner( self::DIR . '/other.php', self::DIR, self::PLUGINS ) );
	}

	public function test_code_outside_the_plugins_directory_belongs_to_no_plugin(): void {
		$this->assertSame( '', SourcePlugins::owner( '/var/www/html/wp-content/mu-plugins/source.php', self::DIR, self::PLUGINS ) );
		$this->assertSame( '', SourcePlugins::owner( '/var/www/html/wp-content/themes/acme/functions.php', self::DIR, self::PLUGINS ) );
		$this->assertSame( '', SourcePlugins::owner( '', self::DIR, self::PLUGINS ) );
		// A folder whose name starts like another plugin's.
		$this->assertSame( '', SourcePlugins::owner( self::DIR . '/akismet-extra/file.php', self::DIR, self::PLUGINS ) );
	}

	public function test_windows_paths_are_compared_with_slashes(): void {
		$this->assertSame(
			'akismet/akismet.php',
			SourcePlugins::owner( 'C:\\site\\wp-content\\plugins\\akismet\\class.akismet.php', 'C:\\site\\wp-content\\plugins', self::PLUGINS )
		);
	}

	public function test_slugs_and_rest_identifiers(): void {
		$this->assertSame( 'hello', SourcePlugins::slug_of( 'hello.php' ) );
		$this->assertSame( 'akismet', SourcePlugins::slug_of( 'akismet/akismet.php' ) );
		$this->assertSame( 'akismet/akismet', SourcePlugins::rest_id( 'akismet/akismet.php' ) );
		$this->assertSame( 'hello', SourcePlugins::rest_id( 'hello.php' ) );

		$plugins = array_fill_keys( self::PLUGINS, array() );
		$this->assertSame( 'akismet/akismet.php', SourcePlugins::find( 'akismet', $plugins ) );
		$this->assertSame( 'hello.php', SourcePlugins::find( 'hello', $plugins ) );
		$this->assertSame( '', SourcePlugins::find( 'woocommerce', $plugins ) );
	}

	public function test_the_requires_plugins_header_is_read_as_slugs(): void {
		$this->assertSame( array( 'sortcapy', 'acme-forms' ), SourcePlugins::requires_slugs( ' SortCapy , acme-forms,,sortcapy, Not a slug ' ) );
		$this->assertSame( array(), SourcePlugins::requires_slugs( '' ) );
	}
}
