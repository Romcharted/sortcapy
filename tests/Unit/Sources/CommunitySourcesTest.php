<?php
/**
 * Decision rules of the community Sources (bbPress, BuddyPress) and the
 * Source API 1.9 meta tables.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Sources;

use Brain\Monkey\Functions;
use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Community\ActivitySource;
use SortCapy\Sources\Community\ForumsSource;
use SortCapy\Sources\Community\SignupsSource;
use SortCapy\Sources\Item;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Sources\Community\ForumsSource
 * @covers \SortCapy\Sources\Community\ActivitySource
 * @covers \SortCapy\Sources\Community\SignupsSource
 * @covers \SortCapy\Db\MetaMirror
 */
final class CommunitySourcesTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
	}

	private static function decision( string $status, ?string $label, ?string $action ): Decision {
		return new Decision( $status, $label, null === $label ? null : 0.9, $action, null, null, 0, 'v', 'openrouter', 'jev' );
	}

	private static function outage(): Decision {
		return Decision::deferred( 'network', 'v', 'openrouter', 'jev' );
	}

	/**
	 * @param int $bbpress_publishes 1 when bbPress would publish the message.
	 */
	private static function message( int $bbpress_publishes ): Item {
		return new Item( array( 'text' => 'x' ), 'topic:3:7', 0, false, array( 'wp_verdict' => $bbpress_publishes ) );
	}

	public function test_forums_follow_the_comments_rules(): void {
		$source = new ForumsSource();

		$this->assertSame( 'approve', $source->target( self::decision( Decision::AUTO, 'ham', 'approve' ), self::message( 1 ) ) );
		$this->assertSame( 'hold', $source->target( self::decision( Decision::AUTO, 'ham', 'approve' ), self::message( 0 ) ), 'bbPress\' moderation is never overridden.' );
		$this->assertSame( 'approve', $source->target( self::decision( Decision::SUGGESTED, 'ham', 'approve' ), self::message( 1 ) ) );
		$this->assertSame( 'spam', $source->target( self::decision( Decision::AUTO, 'spam', 'spam' ), self::message( 1 ) ) );
		$this->assertSame( 'hold', $source->target( self::decision( Decision::SUGGESTED, 'spam', 'spam' ), self::message( 1 ) ) );
		$this->assertSame( 'trash', $source->target( self::decision( Decision::AUTO, 'junk', 'trash' ), self::message( 1 ) ) );
		$this->assertSame( 'hold', $source->target( self::decision( Decision::AUTO, 'toxic', 'hold' ), self::message( 1 ) ) );
		$this->assertSame( 'hold', $source->target( self::decision( Decision::PENDING_REVIEW, 'ham', 'approve' ), self::message( 1 ) ) );
		$this->assertSame( 'hold', $source->target( self::outage(), self::message( 1 ) ), 'An outage holds.' );
	}

	public function test_forums_declare_bbpress_hooks_and_actions(): void {
		$source = new ForumsSource();

		$this->assertSame( 'forums', $source->id() );
		$this->assertSame( 'post', $source->object_type() );
		$this->assertSame(
			array( 'bbp_new_topic_pre_insert', 'bbp_new_reply_pre_insert', 'bbp_new_topic', 'bbp_new_reply' ),
			array_map( static fn ( $hook ) => $hook->name, $source->hooks() )
		);
		$this->assertSame( 20, $source->hooks()[0]->priority, 'After bbPress\' Akismet extension (priority 1).' );
		$this->assertSame( array( 'approve', 'hold', 'spam', 'trash' ), array_keys( $source->outcomes() ) );
		$this->assertSame( array( 'topic', 'reply' ), $source->post_types(), 'Without settings: both.' );
		$this->assertSame( 'topic:12:0', ForumsSource::correlation( 'topic', 12, 0 ) );
		$this->assertSame( array( 'pending', 'published', 'all' ), array_keys( $source->bulk_statuses() ) );
	}

	public function test_activities_publish_on_an_outage_and_hide_what_should_wait(): void {
		$source = new ActivitySource();

		$this->assertSame( 'approve', $source->target( self::outage() ), 'BuddyPress has no queue: published as without SortCapy.' );
		$this->assertSame( 'approve', $source->target( self::decision( Decision::AUTO, 'ham', 'approve' ) ) );
		$this->assertSame( 'approve', $source->target( self::decision( Decision::SUGGESTED, 'ham', 'approve' ) ) );
		$this->assertSame( 'spam', $source->target( self::decision( Decision::AUTO, 'spam', 'spam' ) ) );
		$this->assertSame( 'hold', $source->target( self::decision( Decision::SUGGESTED, 'spam', 'spam' ) ) );
		$this->assertSame( 'hold', $source->target( self::decision( Decision::AUTO, 'toxic', 'hold' ) ) );
		$this->assertSame( 'hold', $source->target( self::decision( Decision::PENDING_REVIEW, 'ham', 'approve' ) ) );
	}

	public function test_activities_declare_api_1_9_and_their_hooks(): void {
		$source = new ActivitySource();

		$this->assertSame( '1.9', $source->min_core_version() );
		$this->assertSame( 'activity', $source->object_type() );
		$this->assertSame( array( 'bp_activity_before_save', 'bp_activity_after_save' ), array_map( static fn ( $hook ) => $hook->name, $source->hooks() ) );
		$this->assertSame( 5, $source->hooks()[0]->priority, 'After the moderation keys (2) and Akismet (4), before the mentions (10).' );
		$this->assertSame( array( 'approve', 'hold', 'spam' ), array_keys( $source->outcomes() ) );
		$this->assertSame( array( ActivitySource::KIND_UPDATE, ActivitySource::KIND_REPLY ), $source->types() );
		$this->assertSame( array( 'published' ), array_keys( $source->bulk_statuses() ) );
	}

	public function test_sign_ups_follow_the_registrations_rules(): void {
		$source = new SignupsSource();

		$this->assertSame( 'block', $source->target( self::decision( Decision::AUTO, 'bot', 'block' ) ) );
		$this->assertSame( 'hold', $source->target( self::decision( Decision::SUGGESTED, 'bot', 'block' ) ) );
		$this->assertSame( 'hold', $source->target( self::decision( Decision::AUTO, 'suspicious', 'hold' ) ) );
		$this->assertSame( 'flag', $source->target( self::decision( Decision::PENDING_REVIEW, 'bot', 'block' ) ) );
		$this->assertSame( 'flag', $source->target( self::outage() ), 'An outage lets the sign-up go on, marked.' );
		$this->assertSame( 'allow', $source->target( self::decision( Decision::AUTO, 'legit', 'allow' ) ) );
		$this->assertSame( 'flag', $source->target( self::decision( Decision::AUTO, 'legit', 'no_role' ) ), 'No "without a role" before activation.' );
	}

	public function test_sign_ups_are_rows_without_a_meta_table(): void {
		$source = new SignupsSource();

		$this->assertSame( 'bp_signups', $source->id() );
		$this->assertSame( 'bp_signup', $source->object_type() );
		$this->assertSame( '1.4', $source->min_core_version() );
		$this->assertSame( array( 'bp_core_validate_user_signup', 'bp_core_signups_after_add' ), array_map( static fn ( $hook ) => $hook->name, $source->hooks() ) );
		$this->assertSame( SignupsSource::correlation( 'Jane@Example.org ' ), SignupsSource::correlation( 'jane@example.org' ) );
		$this->assertStringNotContainsString( 'jane', SignupsSource::correlation( 'jane@example.org' ) );
	}

	public function test_the_key_column_is_renamed_outside_quoted_values(): void {
		$this->assertSame(
			"SELECT id FROM wp_bp_activity_meta WHERE meta_key = 'meta_id' AND activity_id = 4 ORDER BY id ASC",
			MetaMirror::rename_key_column( "SELECT meta_id FROM wp_bp_activity_meta WHERE meta_key = 'meta_id' AND activity_id = 4 ORDER BY meta_id ASC" )
		);
		$this->assertSame( "UPDATE t SET meta_value = 'it\\'s meta_id' WHERE id = 1", MetaMirror::rename_key_column( "UPDATE t SET meta_value = 'it\\'s meta_id' WHERE meta_id = 1" ) );
		$this->assertNull( MetaMirror::rename_key_column( null ) );
	}
}
