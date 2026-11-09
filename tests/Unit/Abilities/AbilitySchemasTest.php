<?php
/**
 * Schemas and annotations of the abilities, and the shared settings schema.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Abilities;

use Brain\Monkey\Functions;
use SortCapy\Abilities\Classify;
use SortCapy\Abilities\GetRules;
use SortCapy\Abilities\Registrar;
use SortCapy\Abilities\Stats;
use SortCapy\Abilities\UpdateRules;
use SortCapy\Review\Stats as Volumes;
use SortCapy\Sources\SettingsSchema;
use SortCapy\Sources\SourceSettings;
use WP_Error;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Abilities\Registrar
 * @covers \SortCapy\Abilities\Classify
 * @covers \SortCapy\Abilities\Stats
 * @covers \SortCapy\Abilities\GetRules
 * @covers \SortCapy\Abilities\UpdateRules
 * @covers \SortCapy\Sources\SettingsSchema
 */
final class AbilitySchemasTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
	}

	public function test_the_meta_exposes_the_ability_to_rest_and_mcp(): void {
		$meta = Registrar::meta( read_only: false, destructive: true, idempotent: false );

		$this->assertSame(
			array(
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => false,
			),
			$meta['annotations']
		);
		$this->assertTrue( $meta['public'] );
		$this->assertTrue( $meta['show_in_rest'] );
		$this->assertSame(
			array(
				'public' => true,
				'type'   => 'tool',
			),
			$meta['mcp']
		);
	}

	public function test_the_rules_are_the_update_properties_without_enabled(): void {
		$rules  = SettingsSchema::rules();
		$update = SettingsSchema::update();

		$this->assertArrayNotHasKey( 'enabled', $rules );
		$this->assertSame( array( 'enabled' ), array_keys( array_diff_key( $update, $rules ) ) );
		$this->assertSame(
			array( 'auto_threshold', 'review_floor', 'category_thresholds', 'categories', 'options', 'flags' ),
			array_keys( $rules )
		);
		$this->assertSame( SourceSettings::MIN_CATEGORIES, $rules['categories']['minItems'] );
		$this->assertSame( SourceSettings::MAX_CATEGORIES, $rules['categories']['maxItems'] );
		$this->assertSame( SourceSettings::MAX_FLAGS, $rules['flags']['maxItems'] );
		$this->assertSame( array( 'id', 'label', 'description', 'action' ), $rules['categories']['items']['required'] );
	}

	public function test_update_rules_takes_a_source_and_the_shared_rules_only(): void {
		$schema = UpdateRules::input_schema();

		$this->assertSame( array( 'source' ), $schema['required'] );
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array_merge( array( 'source' ), array_keys( SettingsSchema::rules() ) ), array_keys( $schema['properties'] ) );
		$this->assertSame( SettingsSchema::rules()['auto_threshold'], $schema['properties']['auto_threshold'] );
	}

	public function test_sending_enabled_to_update_rules_gets_a_clear_error(): void {
		$error = UpdateRules::explain_enabled(
			true,
			array(
				'source'  => 'comments',
				'enabled' => true,
			),
			UpdateRules::NAME
		);
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'sortcapy_enabled_not_allowed', $error->code );

		// Another ability, or no `enabled`: the result is left as it was.
		$this->assertTrue( UpdateRules::explain_enabled( true, array( 'enabled' => true ), Stats::NAME ) );
		$this->assertTrue( UpdateRules::explain_enabled( true, array( 'source' => 'comments' ), UpdateRules::NAME ) );
		$this->assertNull( UpdateRules::explain_enabled( null, 'not an array', UpdateRules::NAME ) );
	}

	public function test_stats_reads_one_to_365_days_seven_by_default(): void {
		$schema = Stats::input_schema();

		$this->assertSame( 1, $schema['properties']['days']['minimum'] );
		$this->assertSame( Volumes::MAX_DAYS, $schema['properties']['days']['maximum'] );
		$this->assertSame( 7, $schema['properties']['days']['default'] );
		$this->assertSame( array(), $schema['default'], 'Callable without input.' );
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame(
			array( 'id', 'label', 'decisions', 'auto', 'suggested', 'pending_review' ),
			array_keys( Stats::output_schema()['properties']['sources']['items']['properties']['categories']['items']['properties'] )
		);
	}

	public function test_get_rules_describes_what_update_rules_changes(): void {
		$source = GetRules::source_schema();

		$this->assertSame( array( 'sources' ), array_keys( GetRules::output_schema()['properties'] ) );
		$this->assertSame( array(), GetRules::input_schema()['default'] );
		$this->assertSame( array_keys( SettingsSchema::values()['properties'] ), array_keys( $source['properties']['rules']['properties'] ) );
		foreach ( array( 'outcomes', 'flag_actions', 'categories_editable', 'enabled', 'available' ) as $key ) {
			$this->assertArrayHasKey( $key, $source['properties'], $key );
		}
	}

	public function test_classify_takes_a_text_and_a_source_or_categories(): void {
		$schema = Classify::input_schema();

		$this->assertSame( array( 'text' ), $schema['required'] );
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array( 'text', 'source', 'categories', 'instructions' ), array_keys( $schema['properties'] ) );
		$this->assertSame( SourceSettings::MIN_CATEGORIES, $schema['properties']['categories']['minItems'] );
		$this->assertSame( SourceSettings::MAX_CATEGORIES, $schema['properties']['categories']['maxItems'] );
		$this->assertSame( Classify::INSTRUCTIONS_MAX, $schema['properties']['instructions']['maxLength'] );
	}
}
