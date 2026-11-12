<?php
/**
 * The shadow model: a sample of the real traffic classified again in the
 * background, without any action (lot 20.2).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Db\ShadowRepository;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Jev\ErrorKind;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\Shadow;
use SortCapy\Pipeline\ShadowBudget;
use SortCapy\Plugin;
use SortCapy\Settings\Settings;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Pipeline\Shadow
 * @covers \SortCapy\Pipeline\ShadowBudget
 * @covers \SortCapy\Db\ShadowRepository
 * @covers \SortCapy\Settings\Settings
 * @covers \SortCapy\Jev\Client
 */
final class ShadowModelTest extends SourceTestCase {

	private const SPAM = 'Buy cheap backlinks now!!! 10000 links for $5 >>> http://cheap-seo-links.example/buy-now';

	private const SHADOW_SNAPSHOT = 'typesafe/jev-1.13-20260901';

	public function set_up(): void {
		parent::set_up();
		$this->enable( 'comments' );
		delete_option( Shadow::BREAKER_OPTION );
		$this->delete_spend();
		// Jev 1.13 at the same provider: same key, inside zero data retention.
		$this->container_get( Settings::class )->update_shadow(
			array(
				'enabled'     => true,
				'provider'    => 'openrouter',
				'model'       => 'typesafe/jev-1.13',
				'sample_rate' => 100,
				'monthly_cap' => 1,
			)
		);
	}

	public function tear_down(): void {
		$this->delete_spend();
		delete_option( Shadow::BREAKER_OPTION );
		parent::tear_down();
	}

	private function delete_spend(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( ShadowBudget::OPTION_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB
		wp_cache_flush();
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function shadow_rows( int $decision_id ): array {
		return $this->container_get( ShadowRepository::class )->for_decisions( array( $decision_id ) );
	}

	private function queued( int $decision_id ): bool {
		return as_has_scheduled_action( Shadow::HOOK, array( $decision_id ), Plugin::ACTION_GROUP );
	}

	/**
	 * Posts a spam comment the active model catches; returns [comment, decision].
	 *
	 * @return array{int, int}
	 */
	private function spam_comment(): array {
		static $n = 0;
		++$n;
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );
		// A new text each time: the real-time gate remembers an item it saw.
		$id = $this->post_comment( self::SPAM . ' #' . $n );
		$this->assertIsInt( $id );
		return array( $id, (int) $this->decisions( $id )[0]['id'] );
	}

	public function test_a_sampled_comment_is_asked_again_in_the_background_and_nothing_is_applied(): void {
		list( $comment, $decision ) = $this->spam_comment();

		$this->assertCount( 1, $this->http->requests, 'The visitor never waits for the shadow model.' );
		$this->assertTrue( $this->queued( $decision ), 'The decision waits in Action Scheduler, by its identifier only.' );
		$this->assertSame( array(), $this->shadow_rows( $decision ) );

		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.8, array(), self::SHADOW_SNAPSHOT ) );
		do_action( Shadow::HOOK, $decision );

		$this->assertCount( 2, $this->http->requests );
		$this->assertSame( 'typesafe/jev-1.13', $this->http->sent_body( 1 )['model'] );
		$this->assertSame( $this->sent_state( 0 ), $this->sent_state( 1 ), 'Both models read the same item.' );
		$this->assertSame( $this->http->sent_body( 0 )['questions'], $this->http->sent_body( 1 )['questions'] );

		$rows = $this->shadow_rows( $decision );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'comments', $rows[0]['source'] );
		$this->assertSame( 'comment', $rows[0]['object_type'] );
		$this->assertSame( (string) $comment, (string) $rows[0]['object_id'] );
		$this->assertSame( 'openrouter', $rows[0]['provider'] );
		$this->assertSame( 'typesafe/jev-1.13', $rows[0]['requested_model'] );
		$this->assertSame( self::SHADOW_SNAPSHOT, $rows[0]['model'] );
		$this->assertSame( 'ham', $rows[0]['label'] );
		$this->assertSame( Decision::SUGGESTED, $rows[0]['would_status'] );
		$this->assertNull( $rows[0]['error_code'] );
		$this->assertGreaterThan( 0, (int) $rows[0]['cost_nanos'] );

		$this->assertSame( 'spam', $this->status_of( $comment ), 'The shadow model changes nothing.' );
		$this->assertCount( 1, $this->decisions( $comment ), 'Its answer is not a decision.' );
		$this->assertSame( $decision, $this->mirror( $comment )['decision_id'] );
		$this->assertSame( (int) $rows[0]['cost_nanos'], $this->container_get( ShadowBudget::class )->spent(), 'Its cost counts towards the monthly cap.' );
	}

	public function test_a_comment_with_links_and_markup_reads_the_same_once_stored(): void {
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );
		$id       = $this->post_comment( 'See <a href="https://cheap.example/x">this</a> & <b>that</b>: https://other.example/y' );
		$decision = (int) $this->decisions( $id )[0]['id'];

		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.9, array(), self::SHADOW_SNAPSHOT ) );
		do_action( Shadow::HOOK, $decision );

		$this->assertSame( 'spam', $this->shadow_rows( $decision )[0]['label'], 'Core filters on the stored comment do not count as an edit.' );
	}

	public function test_shadow_calls_never_open_nor_close_the_active_model_breaker(): void {
		list( , $decision ) = $this->spam_comment();
		$active             = $this->container_get( CircuitBreaker::class );

		// The active key is refused: the shadow model may still answer, and
		// its success leaves the active model paused.
		$active->trip( CircuitBreaker::KEY_REFUSED_COOL_DOWN, ErrorKind::Authentication, 'OpenRouter' );
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.9, array(), self::SHADOW_SNAPSHOT ) );
		do_action( Shadow::HOOK, $decision );
		$this->assertTrue( $active->is_open() );
		$this->assertSame( 'spam', $this->shadow_rows( $decision )[0]['label'] );

		// A refused shadow key pauses the shadow model alone.
		$active->reset();
		list( , $second ) = $this->spam_comment();
		$this->http->respond( 401, '{"error":{"message":"No auth credentials found","code":401}}' );
		do_action( Shadow::HOOK, $second );
		$this->assertFalse( $active->is_open(), 'The active model keeps classifying.' );
		$this->assertSame( ErrorKind::Authentication->value, $this->shadow_rows( $second )[0]['error_code'] );
		$shadow = $this->container_get( Shadow::class );
		$this->assertTrue( $shadow->breaker()->is_key_refused() );
		$this->assertSame( 'paused', $shadow->state() );

		$requests = count( $this->http->requests );
		do_action( Shadow::HOOK, $second );
		$this->assertCount( $requests, $this->http->requests, 'No call while the shadow breaker is open.' );
		$this->assertSame( Shadow::SKIP_PAUSED, $this->shadow_rows( $second )[1]['error_code'] );
	}

	public function test_content_the_shadow_provider_declines_is_recorded_without_review(): void {
		list( $comment, $decision ) = $this->spam_comment();
		$this->http->respond( 403, '{"error":{"code":403,"message":"Input flagged","metadata":{"reasons":["harassment"],"flagged_input":"x"}}}' );

		do_action( Shadow::HOOK, $decision );

		$this->assertSame( ErrorKind::Blocked->value, $this->shadow_rows( $decision )[0]['error_code'] );
		$this->assertFalse( $this->container_get( Shadow::class )->breaker()->is_open() );
		$this->assertCount( 1, $this->decisions( $comment ) );
	}

	public function test_the_monthly_cap_stops_the_shadow_model_until_next_month(): void {
		$budget = $this->container_get( ShadowBudget::class );
		$budget->add( 1_000_000_000 );

		list( , $decision ) = $this->spam_comment();
		$this->assertFalse( $this->queued( $decision ), 'Nothing is queued past the cap.' );

		do_action( Shadow::HOOK, $decision );
		$this->assertCount( 1, $this->http->requests );
		$this->assertSame( Shadow::SKIP_CAP, $this->shadow_rows( $decision )[0]['error_code'] );
		$this->assertSame( Shadow::SKIP_CAP, $this->container_get( Shadow::class )->state() );

		$this->clock->time += 40 * DAY_IN_SECONDS;
		$this->assertSame( 0, $budget->spent(), 'A new month starts from zero.' );
		$this->assertSame( 'active', $this->container_get( Shadow::class )->state() );
	}

	public function test_an_item_edited_since_or_asked_other_questions_is_skipped(): void {
		list( $comment, $decision ) = $this->spam_comment();
		wp_update_comment(
			array(
				'comment_ID'      => $comment,
				'comment_content' => 'Edited by a moderator.',
			)
		);
		do_action( Shadow::HOOK, $decision );
		$this->assertSame( Shadow::SKIP_CHANGED, $this->shadow_rows( $decision )[0]['error_code'] );

		list( , $second ) = $this->spam_comment();
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'sortcapy_decisions', array( 'prompt_version' => 'older000000' ), array( 'id' => $second ) ); // phpcs:ignore WordPress.DB
		do_action( Shadow::HOOK, $second );
		$this->assertSame( Shadow::SKIP_PROMPT, $this->shadow_rows( $second )[0]['error_code'] );

		wp_delete_comment( $comment, true );
		list( , $third ) = $this->spam_comment();
		$wpdb->update( $wpdb->prefix . 'sortcapy_decisions', array( 'object_id' => $comment ), array( 'id' => $third ) ); // phpcs:ignore WordPress.DB
		do_action( Shadow::HOOK, $third );
		$this->assertSame( Shadow::SKIP_GONE, $this->shadow_rows( $third )[0]['error_code'] );
		$this->assertCount( 3, $this->http->requests, 'None of them reached the shadow model.' );
	}

	public function test_a_comment_classified_again_after_an_outage_is_offered_too(): void {
		$this->http->fail( 'cURL error 28: Operation timed out' )->fail( 'cURL error 28: Operation timed out' );
		$id = $this->post_comment( self::SPAM . ' after an outage' );
		$this->assertIsInt( $id );
		$failed = (int) $this->decisions( $id )[0]['id'];
		$this->assertFalse( $this->queued( $failed ), 'An error has nothing to compare.' );

		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97 ) );
		$this->run_queue( 'comments', $id );

		$rows = $this->decisions( $id );
		$this->assertTrue( $this->queued( (int) $rows[ count( $rows ) - 1 ]['id'] ) );
	}

	public function test_errors_object_zero_and_a_shadow_turned_off_are_never_queued(): void {
		$shadow   = $this->container_get( Shadow::class );
		$answered = new Decision( Decision::AUTO, 'spam', 0.97, 'spam', null, null, 120, 'abc', 'openrouter', 'typesafe/jev-1.14' );

		$this->assertFalse( $shadow->offer( 42, Decision::deferred( 'timeout', 'abc', 'openrouter', 'typesafe/jev-1.14' ), 7 ), 'An error has no category to compare.' );
		$this->assertFalse( $shadow->offer( 42, Decision::blocked( 'abc', 'openrouter', 'typesafe/jev-1.14' ), 7 ) );
		$this->assertFalse( $shadow->offer( 42, $answered, 0 ), 'A form that keeps no entry has nothing to read back.' );
		$this->assertTrue( $shadow->offer( 42, $answered, 7 ) );

		$this->container_get( Settings::class )->update_shadow( array( 'enabled' => false ) );
		$this->assertFalse( $shadow->offer( 43, $answered, 7 ) );
		$this->assertSame( 'off', $shadow->state() );
	}

	public function test_choosing_the_shadow_model_as_the_active_one_pauses_it(): void {
		list( , $decision ) = $this->spam_comment();
		$settings           = $this->container_get( Settings::class );
		$settings->update( null, 'typesafe/jev-1.13' );

		do_action( Shadow::HOOK, $decision );

		$this->assertSame( Shadow::SKIP_SAME, $this->shadow_rows( $decision )[0]['error_code'] );
		$this->assertSame( Shadow::SKIP_SAME, $this->container_get( Shadow::class )->state() );
	}

	public function test_the_switch_swaps_the_two_models_and_keeps_the_share_and_cap(): void {
		$settings = $this->container_get( Settings::class );
		$settings->update_shadow(
			array(
				'sample_rate' => 25,
				'monthly_cap' => 3.5,
			)
		);

		$settings->switch_to_shadow();

		$this->assertSame( 'typesafe/jev-1.13', $settings->model( $settings->provider() ) );
		$shadow = $settings->shadow();
		$this->assertTrue( $shadow->enabled );
		$this->assertSame( 'openrouter', $shadow->provider?->value );
		$this->assertSame( 'typesafe/jev-1.14', $shadow->model );
		$this->assertSame( 25, $shadow->sample_rate );
		$this->assertSame( 3.5, $shadow->monthly_cap );

		$settings->switch_to_shadow();
		$this->assertSame( 'typesafe/jev-1.14', $settings->model( $settings->provider() ), 'Going back is one more switch.' );
	}

	/**
	 * A comment with a shadow answer; returns [comment, decision, e-mail].
	 *
	 * @return array{int, int, string}
	 */
	private function shadowed_comment(): array {
		list( $comment, $decision ) = $this->spam_comment();
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.8, array(), self::SHADOW_SNAPSHOT ) );
		do_action( Shadow::HOOK, $decision );
		$this->assertCount( 1, $this->shadow_rows( $decision ) );
		return array( $comment, $decision, (string) get_comment( $comment )->comment_author_email );
	}

	public function test_the_personal_data_export_shows_the_shadow_answer(): void {
		list( , $decision, $email ) = $this->shadowed_comment();

		$export = $this->container_get( \SortCapy\Privacy\Exporter::class )->export( $email );

		$groups = array_column( $export['data'], 'group_id' );
		$this->assertContains( 'sortcapy-decisions', $groups );
		$this->assertContains( 'sortcapy-shadow', $groups );
		$item   = $export['data'][ array_search( 'sortcapy-shadow', $groups, true ) ];
		$values = array_column( $item['data'], 'value', 'name' );
		$this->assertSame( '#' . $decision, $values['Decision'] );
		$this->assertSame( 'ham', $values['Category'] );
		$this->assertSame( self::SHADOW_SNAPSHOT, $values['Model'] );
	}

	public function test_the_eraser_removes_the_shadow_answers_with_the_decisions(): void {
		list( , $decision, $email ) = $this->shadowed_comment();
		list( , $other )            = $this->shadowed_comment();

		$result = $this->container_get( \SortCapy\Privacy\Eraser::class )->erase( $email );

		$this->assertTrue( $result['items_removed'] );
		$this->assertSame( array(), $this->shadow_rows( $decision ) );
		$this->assertCount( 1, $this->shadow_rows( $other ), 'Another person keeps theirs.' );
	}

	public function test_the_purge_follows_the_retention(): void {
		list( , $decision ) = $this->shadowed_comment();
		global $wpdb;
		$table = $wpdb->prefix . 'sortcapy_shadow';
		$purge = $this->container_get( \SortCapy\Privacy\Purge::class );

		// Older than the raw answers (15 days): the answers go, the row stays.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET created_at = %s WHERE decision_id = %d", gmdate( 'Y-m-d H:i:s', (int) $this->clock->now() - 20 * DAY_IN_SECONDS ), $decision ) ); // phpcs:ignore WordPress.DB
		$purge->purge_once( 100 );
		$rows = $this->shadow_rows( $decision );
		$this->assertCount( 1, $rows );
		$this->assertNull( $rows[0]['answers'] );
		$this->assertSame( 'ham', $rows[0]['label'] );

		// Older than the decisions (90 days): the row goes.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET created_at = %s WHERE decision_id = %d", gmdate( 'Y-m-d H:i:s', (int) $this->clock->now() - 100 * DAY_IN_SECONDS ), $decision ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 1, $purge->dry_run()['shadow'] );
		$counts = $purge->purge_once( 100 );
		$this->assertSame( 1, $counts['shadow'] );
		$this->assertSame( array(), $this->shadow_rows( $decision ) );
	}

	public function test_old_spending_counters_are_forgotten_after_thirteen_months(): void {
		update_option( ShadowBudget::OPTION_PREFIX . '202001', '5', false );
		$budget = $this->container_get( ShadowBudget::class );
		$budget->add( 10 );

		$this->assertSame( 1, $budget->forget_old_months() );
		$this->assertFalse( get_option( ShadowBudget::OPTION_PREFIX . '202001' ) );
		$this->assertSame( 10, $budget->spent() );
	}

	public function test_the_privacy_policy_names_a_shadow_provider_that_is_not_the_active_one(): void {
		$policy = $this->container_get( \SortCapy\Privacy\PolicyText::class );
		$this->assertStringNotContainsString( 'compare two models', $policy->content(), 'Same provider: nothing new to name.' );

		$this->container_get( Settings::class )->update_shadow(
			array(
				'provider' => 'google',
				'model'    => 'gemini-decision-1',
			)
		);
		$text = $policy->content();
		$this->assertStringContainsString( 'compare two models', $text );
		$this->assertStringContainsString( 'Google AI Studio', $text );
	}

	public function test_the_quality_screen_compares_both_models_on_the_same_items(): void {
		list( , $first )  = $this->shadowed_comment();
		list( , $second ) = $this->spam_comment();
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.95, array(), self::SHADOW_SNAPSHOT ) );
		do_action( Shadow::HOOK, $second );
		// A moderator says the first comment was legitimate: the shadow model was right.
		$repo = $this->container_get( \SortCapy\Db\DecisionRepository::class );
		$this->container_get( \SortCapy\Db\FeedbackRepository::class )->record( (array) $repo->find( $first ), 'ham', \SortCapy\Db\FeedbackRepository::CORRECTED, 1 );

		$admin = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		// Other tests remove SortCapy's capabilities from every role.
		$admin->add_cap( \SortCapy\Capabilities::REVIEW );
		wp_set_current_user( $admin->ID );
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		$server         = $wp_rest_server;
		do_action( 'rest_api_init', $server );
		$data = $server->dispatch( new \WP_REST_Request( 'GET', '/sortcapy/v1/shadow-comparison' ) )->get_data();

		$this->assertSame( 'typesafe/jev-1.14', $data['active']['model'] );
		$this->assertCount( 1, $data['comparisons'] );
		$compared = $data['comparisons'][0];
		$this->assertTrue( $compared['current'] );
		$this->assertSame( 'Jev 1.13', $compared['model_label'] );
		$this->assertSame( array( self::SHADOW_SNAPSHOT ), $compared['models'] );
		$this->assertSame( 2, $compared['pairs'] );
		$this->assertSame( 0.5, $compared['agreement'] );
		$this->assertSame(
			array(
				array(
					'active' => 'spam',
					'shadow' => 'ham',
					'count'  => 1,
				),
			),
			$compared['disagreements']
		);
		$this->assertSame( 1, $compared['checked'] );
		$this->assertFalse( $compared['enough_checked'] );
		$this->assertSame( 0.0, $compared['accuracy']['active'] );
		$this->assertSame( 1.0, $compared['accuracy']['shadow'] );
		$this->assertSame( 1.0, $compared['auto_share']['active'] );
		$this->assertSame( 0.5, $compared['auto_share']['shadow'] );
		$this->assertGreaterThan( 0, $compared['cost']['shadow_per_1000'] );
		$this->assertNotNull( $compared['cost']['switch_month'] );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $server->dispatch( new \WP_REST_Request( 'GET', '/sortcapy/v1/shadow-comparison' ) )->get_status() );
		$wp_rest_server = null;
	}

	public function test_the_estimate_follows_the_traffic_share_and_price(): void {
		$this->spam_comment();
		$this->spam_comment();
		$shadow = $this->container_get( Shadow::class );

		// Two decisions of 310 input tokens, half of them, at $0.10 per million.
		$this->assertSame( 31000, $shadow->estimate( 50, 0.1 ) );
	}
}
