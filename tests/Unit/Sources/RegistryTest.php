<?php
/**
 * Source registration.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Sources;

use InvalidArgumentException;
use SortCapy\Sources\Comments\CommentsSource;
use SortCapy\Sources\Comments\ReviewsSource;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Requirement;
use Brain\Monkey\Functions;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Sources\Registry
 * @covers \SortCapy\Sources\Requirement
 * @covers \SortCapy\Sources\Hook
 */
final class RegistryTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
	}

	public function test_built_in_sources_are_accepted_in_order(): void {
		$registry = new Registry( '1' );

		$this->assertTrue( $registry->add( new CommentsSource() ) );
		$this->assertTrue( $registry->add( new ReviewsSource() ) );
		$this->assertSame( array( 'comments', 'woocommerce_reviews' ), array_keys( $registry->all() ) );
		$this->assertSame( array(), $registry->rejected() );
	}

	public function test_a_duplicate_identifier_is_refused(): void {
		$registry = new Registry( '1' );
		$registry->add( new CommentsSource() );

		$this->assertFalse( $registry->add( new CommentsSource() ) );
		$this->assertCount( 1, $registry->all() );
		$this->assertStringContainsString( 'comments', (string) current( $registry->rejected() ) );
	}

	public function test_the_class_of_a_refused_source_is_kept(): void {
		$registry = new Registry( '1' );
		$registry->add( new CommentsSource() );
		$registry->add( new ReviewsSource() );
		$registry->add( new ReviewsSource() );

		$keys = array_keys( $registry->rejected() );
		$this->assertCount( 1, $keys );
		$this->assertSame( ReviewsSource::class, $registry->rejected_class( (string) $keys[0] ) );
		$this->assertSame( '', $registry->rejected_class( 'comments' ) );
	}

	public function test_an_invalid_identifier_is_refused(): void {
		$source = new class() extends CommentsSource {
			public function id(): string {
				return 'Not Valid!';
			}
		};

		$this->assertFalse( ( new Registry( '1' ) )->add( $source ) );
	}

	public function test_a_source_needing_a_newer_api_is_refused_with_a_reason(): void {
		$source   = new class() extends CommentsSource {
			public function id(): string {
				return 'future';
			}
			public function min_core_version(): string {
				return '1.1';
			}
		};
		$registry = new Registry( '1' );

		$this->assertFalse( $registry->add( $source ) );
		$this->assertNull( $registry->get( 'future' ) );
		$this->assertStringContainsString( '1.1', $registry->rejected()['future'] );
		$this->assertTrue( ( new Registry( '1.1' ) )->add( $source ), 'Accepted by a core that is recent enough.' );
	}

	public function test_requirements_decide_availability(): void {
		$registry = new Registry( '1' );
		$reviews  = new ReviewsSource();

		$missing = $registry->missing( $reviews );
		$this->assertSame( class_exists( 'WooCommerce' ), $registry->is_available( $reviews ) );
		$this->assertSame( 'WooCommerce', $missing[0]->label );
		$this->assertStringContainsString( 'Requires WooCommerce', $missing[0]->message() );
		$this->assertTrue( $registry->is_available( new CommentsSource() ) );

		$this->assertTrue( ( new Requirement( 'class', Registry::class, 'SortCapy' ) )->is_met() );
		$this->assertTrue( ( new Requirement( 'function', 'strlen', 'PHP' ) )->is_met() );
		$this->assertFalse( ( new Requirement( 'constant', 'SORTCAPY_NOT_DEFINED', 'Nothing' ) )->is_met() );
	}

	public function test_unknown_kinds_and_stages_are_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		new Requirement( 'plugin', 'woocommerce', 'WooCommerce' );
	}

	public function test_hook_stages_are_checked(): void {
		$this->assertSame( Hook::PRE, ( new Hook( 'pre_comment_approved', Hook::PRE, 20, 2 ) )->stage );
		$this->expectException( InvalidArgumentException::class );
		new Hook( 'wp_insert_comment', 'during' );
	}
}
