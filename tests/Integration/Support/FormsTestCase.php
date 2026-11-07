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
