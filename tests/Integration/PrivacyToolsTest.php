<?php
/**
 * Personal data exporter and eraser, through the WordPress filters.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Db\MetaMirror;
use SortCapy\Plugin;
use SortCapy\Privacy\PersonalObjects;
use Yoast\WPTestUtils\WPIntegration\TestCase;

// phpcs:disable WordPress.DB -- Test fixtures in the plugin's own tables.

/**
 * Builds rows by hand (decisions, feedback, jobs) around real comments,
 * users, posts and form entries, then calls the callbacks WordPress would
 * call from Tools > Export / Erase Personal Data.
 *
 * @coversNothing
 */
final class PrivacyToolsTest extends TestCase {

	private const EMAIL = 'ada@example.org';

	public function set_up(): void {
		parent::set_up();
		$container = Plugin::instance()->container();
		$container->reset_all_resolved();
		Plugin::instance()->register_sources();
	}

	public function tear_down(): void {
		Plugin::instance()->container()->reset_all_resolved();
		parent::tear_down();
	}

	public function test_both_tools_are_registered(): void {
		$this->assertArrayHasKey( 'sortcapy', apply_filters( 'wp_privacy_personal_data_exporters', array() ) );
		$this->assertArrayHasKey( 'sortcapy', apply_filters( 'wp_privacy_personal_data_erasers', array() ) );
	}

	public function test_an_unknown_address_exports_and_erases_nothing(): void {
		$comment = $this->comment( 'someone-else@example.org' );
		$this->decision( 'comments', 'comment', $comment );

		$export = $this->export( 'nobody@example.org' );
		$this->assertSame( array(), $export['data'] );
		$this->assertTrue( $export['done'] );

		$erase = $this->erase( 'nobody@example.org' );
		$this->assertFalse( $erase['items_removed'] );
		$this->assertFalse( $erase['items_retained'] );
		$this->assertTrue( $erase['done'] );
		$this->assertSame( 1, $this->count_decisions() );
	}

	public function test_comments_are_exported_then_erased_with_their_mirror(): void {
		$mine     = $this->comment( self::EMAIL );
		$other    = $this->comment( 'someone-else@example.org' );
		$decision = $this->decision( 'comments', 'comment', $mine, 'spam', 0.97 );
		$this->decision( 'comments', 'comment', $other );
		update_comment_meta( $mine, MetaMirror::LABEL, 'spam' );
		update_comment_meta( $mine, MetaMirror::DECISION_ID, $decision );
		$feedback = $this->feedback( $decision, 0 );

		$export = $this->export( self::EMAIL );
		$this->assertTrue( $export['done'] );
		$this->assertCount( 1, $export['data'] );
		$item = $export['data'][0];
		$this->assertSame( 'sortcapy-decisions', $item['group_id'] );
		$this->assertSame( 'sortcapy-decision-' . $decision, $item['item_id'] );
		$values = array_column( $item['data'], 'value', 'name' );
		$this->assertSame( 'spam', $values['Category'] );
		$this->assertSame( '97%', $values['Confidence'] );
		$this->assertSame( 'comment #' . $mine, $values['Item'] );

		$erase = $this->erase( self::EMAIL );
		$this->assertTrue( $erase['items_removed'] );
		$this->assertTrue( $erase['done'] );
		$this->assertSame( 1, $this->count_decisions(), 'Only the other visitor\'s decision is left.' );
		$this->assertSame( '', get_comment_meta( $mine, MetaMirror::LABEL, true ) );
		$this->assertSame( '', get_comment_meta( $mine, MetaMirror::DECISION_ID, true ) );
		$this->assertSame( '0', $this->feedback_column( $feedback, 'decision_id' ), 'Feedback is kept, detached.' );
		$this->assertNotNull( get_comment( $mine ), 'The comment itself belongs to WordPress.' );
	}

	public function test_the_whole_erasure_removes_the_decisions_before_the_comments_lose_their_address(): void {
		$mine     = $this->comment( self::EMAIL );
		$decision = $this->decision( 'comments', 'comment', $mine, 'spam', 0.97 );
		update_comment_meta( $mine, MetaMirror::LABEL, 'spam' );
		update_comment_meta( $mine, MetaMirror::DECISION_ID, $decision );

		// Every eraser in its order, as Tools > Erase Personal Data runs them.
		foreach ( apply_filters( 'wp_privacy_personal_data_erasers', array() ) as $eraser ) {
			$page = 1;
			do {
				$result = call_user_func( $eraser['callback'], self::EMAIL, $page );
				++$page;
			} while ( false === ( $result['done'] ?? true ) && $page < 20 );
		}

		$this->assertNotSame( self::EMAIL, get_comment( $mine )->comment_author_email, 'WordPress anonymised the comment.' );
		$this->assertSame( 0, $this->count_decisions() );
		$this->assertSame( '', get_comment_meta( $mine, MetaMirror::LABEL, true ) );
	}

	public function test_an_account_exports_its_registration_posts_reviews_and_jobs(): void {
		$user = self::factory()->user->create( array( 'user_email' => self::EMAIL ) );
		$post = self::factory()->post->create( array( 'post_author' => $user ) );
		$this->decision( 'registrations', 'user', $user, 'genuine' );
		$this->decision( 'posts', 'post', $post, 'news' );
		$reviewed = $this->decision( 'comments', 'comment', $this->comment( 'visitor@example.org' ) );
		$this->feedback( $reviewed, $user );
		$this->job( $user );
		$this->mark_reviewed( $reviewed, $user );

		$groups = array_count_values( array_column( $this->export( self::EMAIL )['data'], 'group_id' ) );
		$this->assertSame( 2, $groups['sortcapy-decisions'] );
		$this->assertSame( 1, $groups['sortcapy-reviews'] );
		$this->assertSame( 1, $groups['sortcapy-jobs'] );

		$erase = $this->erase( self::EMAIL );
		$this->assertTrue( $erase['items_removed'] );
		$this->assertNotSame( array(), $erase['messages'] );
		$this->assertSame( 1, $this->count_decisions(), 'The reviewed comment decision belongs to its visitor.' );

		global $wpdb;
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_feedback WHERE user_id = %d", $user ) ) );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_jobs WHERE user_id = %d", $user ) ) );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT reviewed_by FROM {$wpdb->prefix}sortcapy_decisions WHERE id = %d", $reviewed ) ) );
		$this->assertSame( array(), $this->export( self::EMAIL )['data'] );
	}

	public function test_contact_form_7_messages_are_found_through_flamingo(): void {
		if ( ! class_exists( 'Flamingo_Inbound_Message' ) ) {
			$this->markTestSkipped( 'Flamingo is not installed on the test site.' );
		}
		$message = self::factory()->post->create( array( 'post_type' => \Flamingo_Inbound_Message::post_type ) );
		update_post_meta( $message, '_from_email', self::EMAIL );
		$this->decision( 'cf7', 'post', $message, 'sales' );

		$this->assertCount( 1, $this->export( self::EMAIL )['data'] );
		$this->assertTrue( $this->erase( self::EMAIL )['items_removed'] );
		$this->assertSame( 0, $this->count_decisions() );
	}

	public function test_fluent_forms_entries_are_found_by_a_whole_value(): void {
		global $wpdb;
		if ( ! defined( 'FLUENTFORM' ) ) {
			$this->markTestSkipped( 'Fluent Forms is not installed on the test site.' );
		}
		$wpdb->insert(
			$wpdb->prefix . 'fluentform_submissions',
			array(
				'form_id'    => 1,
				'response'   => wp_json_encode(
					array(
						'email'   => self::EMAIL,
						'message' => 'Hello',
					)
				),
				'status'     => 'unread',
				'created_at' => current_time( 'mysql' ),
				'updated_at' => current_time( 'mysql' ),
			)
		);
		$mine = (int) $wpdb->insert_id;
		$wpdb->insert(
			$wpdb->prefix . 'fluentform_submissions',
			array(
				'form_id'    => 1,
				'response'   => wp_json_encode( array( 'email' => 'not-' . self::EMAIL ) ),
				'status'     => 'unread',
				'created_at' => current_time( 'mysql' ),
				'updated_at' => current_time( 'mysql' ),
			)
		);
		$other = (int) $wpdb->insert_id;
		$this->decision( 'fluentforms', 'fluentform', $mine );
		$this->decision( 'fluentforms', 'fluentform', $other );

		$this->assertCount( 1, $this->export( self::EMAIL )['data'], 'A longer address that contains it does not match.' );
		$this->erase( self::EMAIL );
		$this->assertSame( 1, $this->count_decisions() );
	}

	public function test_both_tools_page_through_many_objects(): void {
		$count = PersonalObjects::PER_PAGE + 3;
		for ( $i = 0; $i < $count; $i++ ) {
			$this->decision( 'comments', 'comment', $this->comment( self::EMAIL ) );
		}

		$first = $this->export( self::EMAIL, 1 );
		$this->assertFalse( $first['done'] );
		$this->assertCount( PersonalObjects::PER_PAGE, $first['data'] );
		$second = $this->export( self::EMAIL, 2 );
		$this->assertTrue( $second['done'] );
		$this->assertCount( 3, $second['data'] );

		$this->assertFalse( $this->erase( self::EMAIL, 1 )['done'] );
		$this->assertTrue( $this->erase( self::EMAIL, 2 )['done'] );
		$this->assertSame( 0, $this->count_decisions() );
	}

	/**
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	private function export( string $email, int $page = 1 ): array {
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		return call_user_func( $exporters['sortcapy']['callback'], $email, $page );
	}

	/**
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	private function erase( string $email, int $page = 1 ): array {
		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		return call_user_func( $erasers['sortcapy']['callback'], $email, $page );
	}

	private function comment( string $email ): int {
		return self::factory()->comment->create(
			array(
				'comment_post_ID'      => self::factory()->post->create(),
				'comment_author_email' => $email,
			)
		);
	}

	private function decision( string $source, string $type, int $object_id, string $label = 'genuine', float $confidence = 0.9 ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'sortcapy_decisions',
			array(
				'source'         => $source,
				'object_type'    => $type,
				'object_id'      => $object_id,
				'prompt_version' => 'test',
				'answers'        => '{}',
				'label'          => $label,
				'confidence'     => $confidence,
				'provider'       => 'openrouter',
				'model'          => 'typesafe/jev-1.14',
				'status'         => 'auto',
				'created_at'     => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function feedback( int $decision_id, int $user_id ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'sortcapy_feedback',
			array(
				'decision_id'    => $decision_id,
				'source'         => 'comments',
				'model'          => 'typesafe/jev-1.14',
				'prompt_version' => 'test',
				'predicted'      => 'spam',
				'label'          => 'genuine',
				'is_correct'     => 0,
				'feedback_type'  => 'corrected',
				'user_id'        => $user_id > 0 ? $user_id : null,
				'created_at'     => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function job( int $user_id ): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'sortcapy_jobs',
			array(
				'source'     => 'posts',
				'status'     => 'done',
				'user_id'    => $user_id,
				'created_at' => current_time( 'mysql', true ),
				'updated_at' => current_time( 'mysql', true ),
			)
		);
	}

	private function mark_reviewed( int $decision_id, int $user_id ): void {
		global $wpdb;
		$wpdb->update(
			$wpdb->prefix . 'sortcapy_decisions',
			array(
				'reviewed_by' => $user_id,
				'reviewed_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $decision_id )
		);
	}

	private function feedback_column( int $id, string $column ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT {$column} FROM {$wpdb->prefix}sortcapy_feedback WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test helper, constant column.
	}

	private function count_decisions(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sortcapy_decisions" );
	}
}
