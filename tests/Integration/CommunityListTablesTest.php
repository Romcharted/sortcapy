<?php
/**
 * The SortCapy column on bbPress' and BuddyPress' screens.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Capabilities;
use SortCapy\Review\ActivityListTable;
use SortCapy\Review\ForumsListTable;
use SortCapy\Review\ListTable;
use SortCapy\Review\SignupsListTable;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Review\ForumsListTable
 * @covers \SortCapy\Review\ActivityListTable
 * @covers \SortCapy\Review\SignupsListTable
 */
final class CommunityListTablesTest extends SourceTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->enable( 'forums' );
		$this->enable( 'activity' );
		$this->enable( 'bp_signups' );
		$this->enable( 'posts' );
		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
	}

	public function tear_down(): void {
		unset( $_GET[ ListTable::FILTER_LABEL ], $_GET[ ActivityListTable::FILTER_HELD ], $_REQUEST[ ListTable::FILTER_LABEL ], $_REQUEST[ ActivityListTable::FILTER_HELD ] );
		parent::tear_down();
	}

	private function as_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function test_the_forum_screens_offer_the_forums_categories_only(): void {
		$table = $this->container_get( ForumsListTable::class );

		$this->assertTrue( $table->handles( bbp_get_topic_post_type() ) );
		$this->assertSame( 'edit-' . bbp_get_topic_post_type(), $table->screen_id() );
		$this->assertTrue( $table->handles( bbp_get_reply_post_type() ) );
		$this->assertFalse( $table->handles( 'post' ) );
		$this->assertSame( array( 'ham', 'spam', 'toxic' ), array_keys( $table->categories() ), 'Not the terms of the Posts Source.' );
	}

	public function test_a_held_activity_reads_held_for_review_not_spam(): void {
		$member = self::factory()->user->create();
		wp_set_current_user( $member );
		$this->http->respond( 200, FakeHttp::choice_body( 'toxic', 0.93 ) );
		$held = (int) bp_activity_post_update(
			array(
				'content' => 'You are all idiots.',
				'user_id' => $member,
			)
		);
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );
		$spam = (int) bp_activity_post_update(
			array(
				'content' => 'Replica watches https://spam.example/',
				'user_id' => $member,
			)
		);
		$this->as_admin();
		$table = $this->container_get( ActivityListTable::class );

		$cell = $table->cell( $held );
		$this->assertStringContainsString( 'Aggressive', $cell );
		$this->assertStringContainsString( 'Held for review', $cell );
		$this->assertStringContainsString( 'Confirm', $cell );
		$this->assertStringNotContainsString( '>Spam</span>', $cell );
		$this->assertStringContainsString( '>Spam</span>', $table->cell( $spam ) );
	}

	public function test_the_activity_filters_add_a_condition_on_the_mirror(): void {
		$this->as_admin();
		$table                                  = $this->container_get( ActivityListTable::class );
		$_GET[ ActivityListTable::FILTER_HELD ] = '1';
		$_REQUEST                               = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The test builds the request.
		set_current_screen( 'dashboard' );

		$where = $table->where( array( 'spam_sql' => 'a.is_spam = 1' ) );

		$this->assertIsArray( $where );
		$this->assertStringContainsString( '_sortcapy_held', implode( ' ', $where ) );

		ob_start();
		$table->views( admin_url( 'admin.php?page=bp-activity' ) );
		$views = (string) ob_get_clean();
		$this->assertStringContainsString( 'Held for review', $views );
		$this->assertStringContainsString( 'SortCapy: Spam', $views );
	}

	public function test_the_pending_accounts_column_says_the_activation_email_was_held(): void {
		update_option( 'users_can_register', 1 );
		$this->http->respond( 200, FakeHttp::choice_body( 'suspicious', 0.92 ) );
		bp_core_validate_user_signup( 'promo2024', 'promo2024@example.net' );
		bp_core_signup_user( 'promo2024', 'Correct-Horse-9-Battery', 'promo2024@example.net', array() );
		$signup = \BP_Signup::get( array( 'user_login' => 'promo2024' ) )['signups'][0];
		$this->as_admin();

		$cell = $this->container_get( SignupsListTable::class )->cell( (int) $signup->signup_id );

		$this->assertStringContainsString( 'Suspicious', $cell );
		$this->assertStringContainsString( 'Awaiting your approval (no activation e-mail)', $cell );
	}
}
