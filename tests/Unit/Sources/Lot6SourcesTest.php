<?php
/**
 * Decision rules of the Posts and Registrations Sources.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Sources;

use Brain\Monkey\Functions;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Decision;
use SortCapy\Review\ReviewGuard;
use SortCapy\Sources\Posts\PostsSource;
use SortCapy\Sources\Registrations\RegistrationsSource;
use SortCapy\Sources\SourceSettingsStore;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Sources\Posts\PostsSource
 * @covers \SortCapy\Sources\Registrations\RegistrationsSource
 */
final class Lot6SourcesTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
	}

	private static function decision( string $status, ?string $label, ?string $action ): Decision {
		return new Decision( $status, $label, null === $label ? null : 0.9, $action, null, null, 0, 'v', 'openrouter', 'jev' );
	}

	private static function posts(): PostsSource {
		return new PostsSource( new SourceSettingsStore(), new MetaMirror(), new ReviewGuard() );
	}

	public function test_posts_assign_only_at_the_automatic_threshold_in_add_mode(): void {
		$source = self::posts();

		$this->assertSame( 'assign', $source->target( self::decision( Decision::AUTO, 't12', 'assign' ) ) );
		$this->assertSame( 'suggest', $source->target( self::decision( Decision::SUGGESTED, 't12', 'assign' ) ) );
		$this->assertSame( 'suggest', $source->target( self::decision( Decision::PENDING_REVIEW, 't12', 'assign' ) ) );
		$this->assertSame( 'suggest', $source->target( self::decision( Decision::AUTO, 't12', 'suggest' ) ) );
		$this->assertSame( 'none', $source->target( self::decision( Decision::AUTO, 'none', 'none' ) ) );
		$this->assertSame( 'none', $source->target( Decision::deferred( 'network', 'v', 'openrouter', 'jev' ) ) );
	}

	public function test_posts_declare_api_1_2_and_their_hooks(): void {
		$source = self::posts();

		$this->assertSame( '1.2', $source->min_core_version() );
		$this->assertSame( 'post', $source->object_type() );
		$this->assertSame( array( 'wp_insert_post_data', 'wp_after_insert_post' ), array_map( static fn ( $hook ) => $hook->name, $source->hooks() ) );
		$this->assertSame( 't42', PostsSource::category_id( 42 ) );
		$this->assertSame( array( 'assign', 'suggest', 'none' ), array_keys( $source->outcomes() ) );
	}

	public function test_registrations_never_refuse_without_a_sure_answer(): void {
		$source = new RegistrationsSource();

		$this->assertSame( 'block', $source->target( self::decision( Decision::AUTO, 'bot', 'block' ) ) );
		$this->assertSame( 'hold', $source->target( self::decision( Decision::SUGGESTED, 'bot', 'block' ) ) );
		$this->assertSame( 'flag', $source->target( self::decision( Decision::PENDING_REVIEW, 'bot', 'block' ) ) );
		$this->assertSame( 'flag', $source->target( Decision::deferred( 'network', 'v', 'openrouter', 'jev' ) ) );
		$this->assertSame( 'no_role', $source->target( self::decision( Decision::SUGGESTED, 'suspicious', 'no_role' ) ) );
		$this->assertSame( 'allow', $source->target( self::decision( Decision::AUTO, 'legit', 'allow' ) ) );
		$this->assertSame( 'flag', $source->target( self::decision( Decision::AUTO, 'odd', 'unknown_action' ) ) );
	}

	public function test_registration_helpers_keep_only_coarse_data(): void {
		$this->assertSame( 'example.org', RegistrationsSource::domain( 'Jane.Doe@Example.ORG ' ) );
		$this->assertSame( '', RegistrationsSource::domain( 'no-at-sign' ) );
		$this->assertSame(
			array(
				'length'                => 11,
				'digits'                => 4,
				'symbols'               => 0,
				'longest_consonant_run' => 5,
			),
			RegistrationsSource::traits( 'xkcdq4821zz' )
		);
		$this->assertSame( RegistrationsSource::correlation( 'Jane@Example.org' ), RegistrationsSource::correlation( ' jane@example.org' ) );
		$this->assertStringNotContainsString( 'jane', RegistrationsSource::correlation( 'jane@example.org' ) );
	}

	public function test_registrations_declare_their_hooks_and_actions(): void {
		$source = new RegistrationsSource();

		$this->assertSame( 'user', $source->object_type() );
		$this->assertSame( array( 'registration_errors', 'woocommerce_registration_errors', 'user_register' ), array_map( static fn ( $hook ) => $hook->name, $source->hooks() ) );
		$this->assertSame( array( 'allow', 'flag', 'no_role', 'hold', 'block' ), array_keys( $source->outcomes() ) );
		$this->assertSame( array( 'legit', 'suspicious', 'bot' ), array_map( static fn ( $category ) => $category->id, $source->default_settings()->categories ) );
	}
}
