<?php
/**
 * Definitions of custom Sources (lot 18 bis).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Sources;

use Brain\Monkey\Functions;
use InvalidArgumentException;
use SortCapy\Abilities\SubmitItem;
use SortCapy\Sources\Custom\Definition;
use SortCapy\Sources\Custom\Submission;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Sources\Custom\Definition
 * @covers \SortCapy\Abilities\SubmitItem
 */
final class CustomDefinitionTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
		Functions\when( 'sanitize_text_field' )->alias( static fn ( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn ( string $text ): string => trim( strip_tags( $text ) ) );
		Functions\when( 'remove_accents' )->alias(
			static fn ( string $text ): string => strtr(
				$text,
				array(
					'é' => 'e',
					'è' => 'e',
					'à' => 'a',
				)
			)
		);
	}

	public function test_a_valid_definition_is_kept_as_given(): void {
		$definition = Definition::from_array(
			array(
				'id'           => 'custom_tickets',
				'name'         => ' Support <b>tickets</b> ',
				'description'  => 'From the help desk.',
				'instructions' => 'Sort this support ticket.',
			)
		);
		$this->assertSame( 'custom_tickets', $definition->id );
		$this->assertSame( 'Support tickets', $definition->name );
		$this->assertSame(
			array(
				'id'           => 'custom_tickets',
				'name'         => 'Support tickets',
				'description'  => 'From the help desk.',
				'instructions' => 'Sort this support ticket.',
			),
			$definition->to_array()
		);
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function invalid(): array {
		$valid = array(
			'id'           => 'custom_tickets',
			'name'         => 'Tickets',
			'instructions' => 'Sort it.',
		);
		return array(
			'no prefix'             => array( array( 'id' => 'tickets' ) + $valid ),
			'a built-in identifier' => array( array( 'id' => 'comments' ) + $valid ),
			'uppercase'             => array( array( 'id' => 'custom_Tickets' ) + $valid ),
			'too long'              => array( array( 'id' => 'custom_' . str_repeat( 'a', 26 ) ) + $valid ),
			'no name'               => array( array( 'name' => '  ' ) + $valid ),
			'a long name'           => array( array( 'name' => str_repeat( 'n', 61 ) ) + $valid ),
			'no instructions'       => array( array( 'instructions' => '' ) + $valid ),
			'long instructions'     => array( array( 'instructions' => str_repeat( 'i', 501 ) ) + $valid ),
			'long description'      => array( array( 'description' => str_repeat( 'd', 201 ) ) + $valid ),
			'a name that is a list' => array( array( 'name' => array( 'x' ) ) + $valid ),
		);
	}

	/**
	 * @dataProvider invalid
	 *
	 * @param array<string, mixed> $data Definition.
	 */
	public function test_an_invalid_definition_is_refused( array $data ): void {
		$this->expectException( InvalidArgumentException::class );
		Definition::from_array( $data );
	}

	public function test_an_update_keeps_the_identifier_and_the_missing_values(): void {
		$base    = new Definition( 'custom_tickets', 'Tickets', 'Old', 'Sort it.' );
		$updated = Definition::from_array(
			array(
				'id'   => 'custom_other',
				'name' => 'Help desk',
			),
			$base
		);
		$this->assertSame( 'custom_tickets', $updated->id );
		$this->assertSame( 'Help desk', $updated->name );
		$this->assertSame( 'Old', $updated->description );
		$this->assertSame( 'Sort it.', $updated->instructions );
	}

	public function test_an_identifier_is_made_from_the_name(): void {
		$this->assertSame( 'custom_support_tickets', Definition::id_from_name( 'Support tickets' ) );
		$this->assertSame( 'custom_demandes_a_traiter', Definition::id_from_name( 'Demandes à traiter !' ) );
		$this->assertSame( 'custom_source', Definition::id_from_name( '!!!' ) );
		$long = Definition::id_from_name( str_repeat( 'abc ', 20 ) );
		$this->assertSame( 1, preg_match( Definition::ID_PATTERN, $long ) );
	}

	public function test_the_ability_input_shares_the_route_limits(): void {
		$with    = SubmitItem::input_schema( true );
		$without = SubmitItem::input_schema( false );
		$this->assertSame( array( 'source', 'text' ), $with['required'] );
		$this->assertSame( array( 'text' ), $without['required'] );
		$this->assertArrayNotHasKey( 'source', $without['properties'] );
		$this->assertSame( '^custom_[a-z0-9_]{1,25}$', $with['properties']['source']['pattern'] );
		$this->assertSame( Submission::CONTEXT_MAX_KEYS, $with['properties']['context']['maxProperties'] );
		$this->assertSame( Submission::REFERENCE_MAX, $with['properties']['reference']['maxLength'] );
		$this->assertSame( array( Submission::SYNC, Submission::ASYNC ), $with['properties']['mode']['enum'] );
		$this->assertFalse( $with['additionalProperties'] );
	}
}
