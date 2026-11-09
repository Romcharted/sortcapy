<?php
/**
 * Base class of the form Sources tests.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration\Support;

use SortCapy\Db\DecisionRepository;
use SortCapy\Plugin;
use SortCapy\Sources\Forms\Webhook;

require_once __DIR__ . '/SourceTestCase.php';

/**
 * Captured e-mails (the WordPress test suite's MockPHPMailer), decision rows
 * and queued webhooks.
 */
abstract class FormsTestCase extends SourceTestCase {

	protected const SALES = 'sales@example.org';

	protected const HOOK_URL = 'https://hooks.example.com/sortcapy';

	protected const BOSS = 'boss@example.org';

	/**
	 * Adds the label "Urgent" (lot 17): its addresses are the boss's and
	 * the sales address again (to check that nobody gets the message twice),
	 * and it calls its own webhook.
	 *
	 * @param string $source_id Source identifier.
	 */
	protected function enable_urgent( string $source_id ): void {
		$this->enable(
			$source_id,
			array(
				'flags' => array(
					array(
						'id'          => 'urgent',
						'label'       => 'Urgent',
						'description' => 'The sender says the matter is urgent.',
						'threshold'   => 0.85,
						'actions'     => array( 'email', 'webhook' ),
						'options'     => array(
							'notify_to' => self::BOSS . ', ' . strtoupper( self::SALES ),
							'webhook'   => self::HOOK_URL . '/urgent',
						),
					),
				),
			)
		);
	}

	/**
	 * A model answer with the category and the "Urgent" label.
	 *
	 * @param string $category   Category.
	 * @param float  $confidence Confidence of the category.
	 * @param float  $urgent     Probability of "yes" for Urgent.
	 */
	protected static function labelled_body( string $category, float $confidence, float $urgent ): string {
		$body                           = json_decode( FakeHttp::choice_body( $category, $confidence ), true );
		$body['answers']['flag_urgent'] = array(
			'type' => 'noul',
			'noul' => $urgent,
		);
		return (string) wp_json_encode( $body );
	}

	public function set_up(): void {
		parent::set_up();
		reset_phpmailer_instance();
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (SortCapy integration test)';
		$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
	}

	public function tear_down(): void {
		$_POST = array();
		reset_phpmailer_instance();
		parent::tear_down();
	}

	/**
	 * Settings that route quote requests and call a webhook for them.
	 *
	 * @param string $source_id Source identifier.
	 */
	protected function enable_routing( string $source_id ): void {
		$source     = $this->container_get( \SortCapy\Sources\Registry::class )->get( $source_id );
		$categories = array();
		foreach ( $source->default_settings()->categories as $category ) {
			$data = $category->to_array();
			if ( 'quote' === $category->id ) {
				$data['options'] = array(
					'route_to' => self::SALES,
					'webhook'  => self::HOOK_URL,
				);
			}
			$categories[] = $data;
		}
		$this->enable( $source_id, array( 'categories' => $categories ) );
	}

	/**
	 * E-mails sent: to (addresses), subject, body.
	 *
	 * @return list<array{to: list<string>, subject: string, body: string}>
	 */
	protected function mails(): array {
		$mails = array();
		foreach ( tests_retrieve_phpmailer_instance()->mock_sent as $sent ) {
			$mails[] = array(
				'to'      => array_map( static fn ( array $to ): string => (string) $to[0], $sent['to'] ),
				'subject' => (string) $sent['subject'],
				'body'    => (string) $sent['body'],
			);
		}
		return $mails;
	}

	/**
	 * Decision rows of a Source, oldest first.
	 *
	 * @param string $source_id Source identifier.
	 * @return list<array<string, mixed>>
	 */
	protected function rows_of( string $source_id ): array {
		$result = $this->container_get( DecisionRepository::class )->search( new \SortCapy\Db\DecisionQuery( source: $source_id, per_page: 100, order: \SortCapy\Db\DecisionQuery::OLDEST_FIRST ) );
		return $result['rows'];
	}

	/**
	 * Webhook jobs waiting in Action Scheduler.
	 *
	 * @return list<array<string, mixed>>
	 */
	protected function webhook_jobs(): array {
		$jobs    = array();
		$actions = as_get_scheduled_actions(
			array(
				'hook'     => Webhook::HOOK,
				'group'    => Plugin::ACTION_GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 20,
			)
		);
		foreach ( $actions as $action ) {
			$jobs[] = $action->get_args()[0];
		}
		return $jobs;
	}

	/**
	 * Runs an AJAX handler that answers with wp_send_json() / wp_die(), and
	 * returns the JSON it printed.
	 *
	 * @param callable $handler Handler.
	 * @return array<mixed>
	 */
	protected function ajax( callable $handler ): array {
		$die = static function (): callable {
			return static function ( $message = '' ): void {
				throw new \WPDieException( is_scalar( $message ) ? (string) $message : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double of wp_die(), never rendered.
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die, 99 );
		add_filter( 'wp_die_handler', $die, 99 );
		ob_start();
		try {
			$handler();
		} catch ( \WPDieException ) {
			// The handler answered.
			unset( $handler );
		} finally {
			$output = (string) ob_get_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $die, 99 );
			remove_filter( 'wp_die_handler', $die, 99 );
		}
		// Some plugins print notices before their JSON: read from its start.
		$start = strpos( $output, '{"' );
		$json  = json_decode( false === $start ? $output : substr( $output, $start ), true );
		return is_array( $json ) ? $json : array( 'raw' => $output );
	}

	/**
	 * The fields sent to the model in a request.
	 *
	 * @param int $index Request index.
	 * @return array<string, string>
	 */
	protected function sent_fields( int $index = 0 ): array {
		$state = $this->sent_state( $index );
		return is_array( $state['fields'] ?? null ) ? $state['fields'] : array();
	}
}
