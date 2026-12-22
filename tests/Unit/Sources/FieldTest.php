<?php
/**
 * Source-specific fields and their validation (Source API 1.2).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Sources;

use Brain\Monkey\Functions;
use InvalidArgumentException;
use SortCapy\Sources\Field;
use SortCapy\Sources\SourceSettings;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Sources\Field
 * @covers \SortCapy\Sources\SourceSettings
 */
final class FieldTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
	}

	/**
	 * Post type, then taxonomies that depend on it, then a toggle.
	 *
	 * @return list<Field>
	 */
	private static function fields(): array {
		return array(
			new Field(
				'post_type',
				Field::SELECT,
				'Content type',
				'',
				'post',
				array(
					array(
						'value' => 'post',
						'label' => 'Posts',
					),
					array(
						'value' => 'recipe',
						'label' => 'Recipes',
					),
				)
			),
			new Field(
				'taxonomies',
				Field::MULTISELECT,
				'Taxonomies',
				'',
				array( 'category' ),
				array(
					array(
						'value'   => 'category',
						'label'   => 'Categories',
						'parents' => array( 'post' ),
					),
					array(
						'value'   => 'post_tag',
						'label'   => 'Tags',
						'parents' => array( 'post' ),
					),
					array(
						'value'   => 'cuisine',
						'label'   => 'Cuisines',
						'parents' => array( 'recipe' ),
					),
				),
				'post_type'
			),
			new Field( 'hold', Field::TOGGLE, 'Hold for review', '', false ),
		);
	}

	private static function base( array $options = array() ): SourceSettings {
		return new SourceSettings( false, 0.85, 0.6, array(), $options );
	}

	public function test_identifiers_and_types_are_checked(): void {
		$this->expectException( InvalidArgumentException::class );
		new Field( 'Not valid', Field::SELECT, 'x', '', '' );
	}

	public function test_unknown_types_are_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		new Field( 'mode', 'radio', 'x', '', '' );
	}

	public function test_defaults_fill_missing_values(): void {
		$settings = SourceSettings::from_array( array(), self::base(), array(), self::fields() );

		$this->assertSame(
			array(
				'post_type'  => 'post',
				'taxonomies' => array( 'category' ),
				'hold'       => false,
			),
			$settings->options
		);
		$this->assertSame( 'post', $settings->option_string( 'post_type' ) );
		$this->assertSame( array( 'category' ), $settings->option_list( 'taxonomies' ) );
		$this->assertFalse( $settings->option_bool( 'hold' ) );
	}

	public function test_given_values_are_validated_against_the_parent(): void {
		$settings = SourceSettings::from_array(
			array(
				'options' => array(
					'post_type'  => 'recipe',
					'taxonomies' => array( 'cuisine', 'category', 'unknown' ),
					'hold'       => 1,
				),
			),
			self::base(),
			array(),
			self::fields()
		);

		$this->assertSame( array( 'cuisine' ), $settings->option_list( 'taxonomies' ), 'Taxonomies of another post type are dropped.' );
		$this->assertTrue( $settings->option_bool( 'hold' ) );
	}

	public function test_a_given_value_that_does_not_apply_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		SourceSettings::from_array(
			array(
				'options' => array(
					'post_type'  => 'recipe',
					'taxonomies' => array( 'category' ),
				),
			),
			self::base(),
			array(),
			self::fields()
		);
	}

	public function test_an_unknown_select_value_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		SourceSettings::from_array( array( 'options' => array( 'post_type' => 'page' ) ), self::base(), array(), self::fields() );
	}

	public function test_a_stored_value_that_no_longer_applies_falls_back(): void {
		$settings = SourceSettings::from_array(
			array( 'options' => array( 'post_type' => 'recipe' ) ),
			self::base(
				array(
					'post_type'  => 'post',
					'taxonomies' => array( 'post_tag' ),
				)
			),
			array(),
			self::fields()
		);

		$this->assertSame( array( 'cuisine' ), $settings->option_list( 'taxonomies' ), 'The first taxonomy of the new post type.' );
	}

	public function test_options_survive_copies_and_storage(): void {
		$settings = SourceSettings::from_array( array( 'options' => array( 'hold' => true ) ), self::base(), array(), self::fields() );

		$this->assertTrue( $settings->with_enabled( true )->option_bool( 'hold' ) );
		$this->assertTrue( $settings->with_categories( array() )->option_bool( 'hold' ) );
		$this->assertSame( $settings->options, $settings->to_array()['options'] );
	}

	public function test_allowed_values_and_wire_format(): void {
		$taxonomies = self::fields()[1];

		$this->assertSame( array( 'category', 'post_tag' ), $taxonomies->allowed( 'post' ) );
		$this->assertSame( array( 'category', 'post_tag', 'cuisine' ), $taxonomies->allowed() );
		$this->assertSame( 'post_type', $taxonomies->to_array()['depends_on'] );
		$this->assertSame( array( 'category' ), $taxonomies->to_array()['default'] );
	}

	public function test_a_number_field_accepts_whole_numbers_in_its_range(): void {
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'number_format_i18n' )->alias( static fn ( $number ): string => number_format( (float) $number ) );
		Functions\when( 'get_option' )->justReturn( array() );
		$field = Field::text_length( 2000 );

		$this->assertSame( array( Field::TEXT_LENGTH, Field::NUMBER, 2000, 200, 58000 ), array( $field->id, $field->type, $field->initial, $field->min, $field->max ) );
		$this->assertStringContainsString( 'reads at most 30,000', $field->description, 'The limit of the selected model (Jev by default).' );
		$this->assertSame( 500, $field->sanitize( 500 ) );
		$this->assertSame( 58000, $field->sanitize( '58000' ), 'A number sent as text.' );
		foreach ( array( 199, 58001, '12.5', 12.5, 'abc', '', true, array( 500 ) ) as $invalid ) {
			try {
				$field->sanitize( $invalid );
				$this->fail( 'Refused: ' . var_export( $invalid, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			} catch ( InvalidArgumentException $error ) {
				$this->assertSame( 'Enter a whole number between 200 and 58,000 for "Maximum text length".', $error->getMessage() );
			}
		}
		$this->assertSame( array( 200, 58000 ), array( $field->to_array()['min'], $field->to_array()['max'] ) );

		$settings = SourceSettings::from_array( array( 'options' => array( Field::TEXT_LENGTH => 800 ) ), new SourceSettings( true, 0.85, 0.6, array() ), array(), array( $field ) );
		$this->assertSame( 800, $settings->option_int( Field::TEXT_LENGTH, 2000 ) );
		$this->assertSame( 800, $settings->text_length( 2000 ) );
		$this->assertSame( 2000, ( new SourceSettings( true, 0.85, 0.6, array() ) )->option_int( Field::TEXT_LENGTH, 2000 ), 'Missing: the fallback.' );
		$defaults = SourceSettings::from_array( array(), new SourceSettings( true, 0.85, 0.6, array() ), array(), array( $field ) );
		$this->assertSame( 2000, $defaults->options[ Field::TEXT_LENGTH ], 'The initial value is stored.' );
	}

	public function test_the_text_length_never_exceeds_what_the_selected_model_reads(): void {
		Functions\when( 'is_multisite' )->justReturn( false );
		$long = SourceSettings::from_array( array( 'options' => array( Field::TEXT_LENGTH => 50000 ) ), new SourceSettings( true, 0.85, 0.6, array() ), array(), array( new Field( Field::TEXT_LENGTH, Field::NUMBER, 'Length', '', 2000, array(), null, 200, 58000 ) ) );

		Functions\when( 'get_option' )->justReturn( array() );
		$this->assertSame( 30000, $long->text_length( 2000 ), 'Jev on OpenRouter by default: 30,000.' );

		Functions\when( 'get_option' )->justReturn(
			array(
				'provider' => 'cloudflare',
				'models'   => array( 'cloudflare' => '@cf/cloudflare/clef' ),
			)
		);
		$this->assertSame( 50000, $long->text_length( 2000 ), 'Clef reads 58,000.' );

		Functions\when( 'get_option' )->justReturn(
			array(
				'provider' => 'cloudflare',
				'models'   => array( 'cloudflare' => '@cf/cloudflare/clef-flash' ),
			)
		);
		$this->assertSame( 22000, $long->text_length( 2000 ), 'Clef Flash reads 22,000.' );
	}

	public function test_a_number_field_needs_min_below_max(): void {
		$this->expectException( InvalidArgumentException::class );
		new Field( 'size', Field::NUMBER, 'Size', '', 5, array(), null, 10, 1 );
	}

	public function test_a_multiselect_with_min_0_may_be_empty(): void {
		$choices  = array(
			array(
				'value'   => 'price',
				'label'   => 'price',
				'parents' => array( 'event' ),
			),
			array(
				'value'   => 'venue',
				'label'   => 'Venue (ACF: venue)',
				'parents' => array( 'event', 'post' ),
			),
		);
		$optional = new Field( 'meta_fields', Field::MULTISELECT, 'Custom fields', '', array(), $choices, 'post_type', 0 );
		$required = new Field( 'taxonomies', Field::MULTISELECT, 'Taxonomies', '', array(), $choices, 'post_type' );

		$this->assertTrue( $optional->may_be_empty() );
		$this->assertFalse( $required->may_be_empty() );
		$this->assertSame( array(), $optional->sanitize( array(), 'post' ) );
		$this->assertSame( array(), $optional->sanitize( array( 'price' ), 'post' ), 'A key of another post type is dropped.' );
		$this->assertSame( array( 'price', 'venue' ), $optional->sanitize( array( 'price', 'venue', 'unknown' ), 'event' ) );

		$this->expectException( InvalidArgumentException::class );
		$required->sanitize( array(), 'post' );
	}

	public function test_an_empty_default_stays_empty_when_nothing_is_stored(): void {
		$fields   = array(
			new Field(
				'post_type',
				Field::SELECT,
				'Type',
				'',
				'post',
				array(
					array(
						'value' => 'post',
						'label' => 'Posts',
					),
				)
			),
			new Field(
				'meta_fields',
				Field::MULTISELECT,
				'Custom fields',
				'',
				array(),
				array(
					array(
						'value'   => 'price',
						'label'   => 'price',
						'parents' => array( 'post' ),
					),
				),
				'post_type',
				0
			),
		);
		$settings = SourceSettings::from_array( array(), new SourceSettings( false, 0.85, 0.6, array(), array() ), array(), $fields );

		$this->assertSame( array(), $settings->option_list( 'meta_fields' ), 'Nothing is sent unless the owner checks it.' );
	}
}
