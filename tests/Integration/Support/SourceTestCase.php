<?php
/**
 * Shared setup for the Source pipeline tests.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration\Support;

use SortCapy\Db\DecisionRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Jev\Clock;
use SortCapy\Jev\ProviderId;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Plugin;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;
use Yoast\WPTestUtils\WPIntegration\TestCase;

require_once __DIR__ . '/FakeHttp.php';
require_once __DIR__ . '/IntegrationClock.php';

/**
 * A fake key, scripted HTTP answers, a clock that never waits, and helpers to
 * post comments as a visitor and to run the background queue by hand.
 */
abstract class SourceTestCase extends TestCase {

	protected const KEY = 'sk-or-v1-integration-test-key-0000000000';

	protected FakeHttp $http;

	protected IntegrationClock $clock;

	protected int $post_id;

	public function set_up(): void {
		parent::set_up();
		$this->http  = ( new FakeHttp() )->install();
		$this->clock = new IntegrationClock();

		$container = Plugin::instance()->container();
		$container->reset_all_resolved();
		$container->replace( Clock::class, $this->clock );

		delete_option( CircuitBreaker::OPTION );
		delete_option( SourceSettingsStore::OPTION );
		update_option( 'comment_moderation', '0' );
		update_option( 'comment_previously_approved', '1' );
		update_option( 'comments_notify', '0' );
		update_option( 'moderation_notify', '0' );

		// Tests post several comments within a second.
		add_filter( 'wp_is_comment_flood', '__return_false', 99 );

		$this->container_get( ApiKeyStore::class )->save( ProviderId::OpenRouter, self::KEY );

		$this->post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Our product is now available in Europe',
				'post_author' => self::factory()->user->create( array( 'role' => 'author' ) ),
			)
		);
		wp_set_current_user( 0 );
	}

	public function tear_down(): void {
		$this->http->uninstall();
		if ( Scheduler::action_scheduler_ready() ) {
			as_unschedule_all_actions( '', array(), Plugin::ACTION_GROUP );
		}
		$container = Plugin::instance()->container();
		$container->reset_replacements();
		$container->reset_all_resolved();
		parent::tear_down();
	}

	/**
	 * A service from the plugin container.
	 *
	 * @template T of object
	 * @param class-string<T> $id Class.
	 * @return T
	 */
	protected function container_get( string $id ): object {
		return Plugin::instance()->container()->get( $id );
	}

	protected function enable( string $source_id, array $changes = array() ): void {
		$source = $this->container_get( Registry::class )->get( $source_id );
		$this->assertNotNull( $source, "Source {$source_id} is registered." );
		$this->container_get( SourceSettingsStore::class )->update( $source, $changes + array( 'enabled' => true ) );
	}

	/**
	 * Posts a comment the way wp-comments-post.php does (slashed data).
	 *
	 * @param array<string, mixed> $data Overrides.
	 * @return int|\WP_Error|false
	 */
	protected function post_comment( string $content, array $data = array() ) {
		static $n = 0;
		++$n;
		return wp_new_comment(
			wp_slash(
				$data + array(
					'comment_post_ID'      => $this->post_id,
					'comment_author'       => 'Visitor ' . $n,
					'comment_author_email' => "visitor{$n}@example.org",
					'comment_author_url'   => 'https://visitor.example.org',
					'comment_content'      => $content,
					'comment_type'         => '',
					'comment_parent'       => 0,
					'user_id'              => get_current_user_id(),
					'comment_author_IP'    => '203.0.113.' . $n,
					'comment_agent'        => 'Mozilla/5.0 (SortCapy integration test)',
				)
			),
			true
		);
	}

	protected function status_of( int $comment_id ): string {
		clean_comment_cache( $comment_id );
		return (string) get_comment( $comment_id )->comment_approved;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	protected function decisions( int $comment_id ): array {
		return $this->container_get( DecisionRepository::class )->for_object( 'comment', $comment_id );
	}

	/**
	 * @return array{status: string, label: string, confidence: float|null, decision_id: int, action: string, pending: int}
	 */
	protected function mirror( int $comment_id ): array {
		return $this->container_get( MetaMirror::class )->read( 'comment', $comment_id );
	}

	protected function is_queued( string $source_id, int $comment_id ): bool {
		return as_has_scheduled_action( Scheduler::CLASSIFY_HOOK, array( $source_id, $comment_id ), Plugin::ACTION_GROUP );
	}

	/**
	 * Runs one queued attempt, as Action Scheduler would once it is due (by
	 * then, the circuit breaker opened by the outage has closed).
	 */
	protected function run_queue( string $source_id, int $comment_id ): void {
		delete_option( CircuitBreaker::OPTION );
		as_unschedule_all_actions( Scheduler::CLASSIFY_HOOK, array( $source_id, $comment_id ), Plugin::ACTION_GROUP );
		do_action( Scheduler::CLASSIFY_HOOK, $source_id, $comment_id );
	}

	/**
	 * State sent in request $index.
	 *
	 * @return array<string, mixed>
	 */
	protected function sent_state( int $index = 0 ): array {
		$body = $this->http->sent_body( $index );
		return is_array( $body['state'] ?? null ) ? $body['state'] : array();
	}
}
