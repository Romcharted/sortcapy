<?php
/**
 * The curated catalog of Source plugins.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Catalog;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use SortCapy\Catalog\Catalog;
use SortCapy\Catalog\Entry;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Catalog\Catalog
 * @covers \SortCapy\Catalog\Entry
 */
final class CatalogTest extends TestCase {

	private const SHIPPED = __DIR__ . '/../../../catalog/sources.json';

	public function set_up(): void {
		parent::set_up();
		Functions\when( 'sanitize_text_field' )->alias(
			static fn ( string $text ): string => trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( $text ) ) )
		);
		Functions\when( 'wp_json_file_decode' )->alias(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file, without WordPress.
			static fn ( string $file, array $options = array() ): mixed => json_decode( (string) file_get_contents( $file ), ! empty( $options['associative'] ) )
		);
	}

	/**
	 * A valid entry, with every field.
	 *
	 * @return array<string, mixed>
	 */
	private static function entry( array $changes = array() ): array {
		return array_merge(
			array(
				'slug'            => 'acme-forms-for-sortcapy',
				'name'            => 'Acme Forms for SortCapy',
				'description'     => 'Sorts Acme Forms entries.',
				'author'          => 'Acme',
				'sources'         => array( 'acme_forms' ),
				'integrates_with' => array(
					array(
						'name' => 'Acme Forms',
						'slug' => 'acme-forms',
					),
					array( 'name' => 'Acme Pro' ),
				),
				'min_api'         => '1.9',
				'tags'            => array( 'forms', 'contact-form' ),
			),
			$changes
		);
	}

	public function test_the_shipped_file_is_valid_json_and_every_entry_is_valid(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file, without WordPress.
		$data = json_decode( (string) file_get_contents( self::SHIPPED ), true );

		$this->assertIsArray( $data );
		$this->assertSame( 1, $data['version'] );
		$this->assertIsArray( $data['entries'] );
		foreach ( $data['entries'] as $index => $raw ) {
			$this->assertNotNull( Entry::from_array( $raw ), sprintf( 'Entry %d of catalog/sources.json is invalid.', $index ) );
		}
		$this->assertCount( count( $data['entries'] ), ( new Catalog( self::SHIPPED ) )->entries() );
	}

	public function test_a_valid_entry_is_read_with_defaults(): void {
		$entry = Entry::from_array(
			array(
				'slug'        => 'hello-dolly',
				'name'        => 'Hello Dolly',
				'description' => 'Lyrics.',
				'author'      => 'Matt',
			)
		);

		$this->assertNotNull( $entry );
		$this->assertSame( '1', $entry->min_api );
		$this->assertSame( array(), $entry->sources );
		$this->assertSame( array(), $entry->integrates_with );
	}

	public function test_integrations_without_a_slug_are_kept(): void {
		$entry = Entry::from_array( self::entry() );

		$this->assertNotNull( $entry );
		$this->assertSame(
			array(
				array(
					'name' => 'Acme Forms',
					'slug' => 'acme-forms',
				),
				array(
					'name' => 'Acme Pro',
					'slug' => '',
				),
			),
			$entry->integrates_with
		);
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function invalid_entries(): array {
		return array(
			'a URL instead of a slug'  => array( self::entry( array( 'slug' => 'https://example.com/plugin.zip' ) ) ),
			'an uppercase slug'        => array( self::entry( array( 'slug' => 'Acme' ) ) ),
			'SortCapy itself'          => array( self::entry( array( 'slug' => 'sortcapy' ) ) ),
			'a slug too long'          => array( self::entry( array( 'slug' => str_repeat( 'a', 101 ) ) ) ),
			'no name'                  => array( self::entry( array( 'name' => '' ) ) ),
			'HTML in the description'  => array( self::entry( array( 'description' => '<a href="https://ads.example">Buy</a>' ) ) ),
			'a description too long'   => array( self::entry( array( 'description' => str_repeat( 'a', 301 ) ) ) ),
			'no author'                => array( self::entry( array( 'author' => null ) ) ),
			'an invalid Source id'     => array( self::entry( array( 'sources' => array( 'Acme Forms' ) ) ) ),
			'too many tags'            => array( self::entry( array( 'tags' => array_map( 'strval', range( 1, 11 ) ) ) ) ),
			'a tag that is not a word' => array( self::entry( array( 'tags' => array( 'two words' ) ) ) ),
			'an invalid integration'   => array( self::entry( array( 'integrates_with' => array( array( 'slug' => 'acme' ) ) ) ) ),
			'an invalid API version'   => array( self::entry( array( 'min_api' => 'latest' ) ) ),
			'not an object'            => array( array( 'acme' ) ),
		);
	}

	/**
	 * @dataProvider invalid_entries
	 *
	 * @param array<string, mixed> $raw Entry.
	 */
	public function test_an_invalid_entry_is_left_out( array $raw ): void {
		$this->assertNull( Entry::from_array( $raw ) );
	}

	public function test_the_filter_adds_entries_that_are_checked_and_deduplicated(): void {
		Filters\expectApplied( Catalog::FILTER )
			->once()
			->andReturnUsing(
				static fn ( array $entries ): array => array_merge(
					$entries,
					array(
						self::entry(),
						self::entry( array( 'name' => 'Duplicate' ) ),
						self::entry( array( 'slug' => 'Not A Slug' ) ),
						'nothing',
					)
				)
			);

		$entries = ( new Catalog( self::SHIPPED ) )->entries();

		$this->assertSame( array( 'acme-forms-for-sortcapy' ), array_map( static fn ( Entry $entry ): string => $entry->slug, $entries ) );
		$this->assertSame( 'Acme Forms for SortCapy', $entries[0]->name );
	}

	public function test_a_filter_that_returns_no_list_empties_the_catalog(): void {
		Filters\expectApplied( Catalog::FILTER )->once()->andReturn( 'nothing' );

		$this->assertSame( array(), ( new Catalog( self::SHIPPED ) )->entries() );
	}

	public function test_a_missing_file_is_an_empty_catalog(): void {
		$this->assertSame( array(), ( new Catalog( __DIR__ . '/missing.json' ) )->shipped() );
	}

	public function test_the_list_is_capped(): void {
		Filters\expectApplied( Catalog::FILTER )
			->once()
			->andReturn( array_map( static fn ( int $n ): array => self::entry( array( 'slug' => 'plugin-' . $n ) ), range( 1, Catalog::MAX_ENTRIES + 5 ) ) );

		$this->assertCount( Catalog::MAX_ENTRIES, ( new Catalog( self::SHIPPED ) )->entries() );
	}
}
