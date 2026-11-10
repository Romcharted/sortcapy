<?php
/**
 * Custom Sources (lot 18 bis).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Abilities\SubmitItem;
use SortCapy\Capabilities;
use SortCapy\Db\DecisionRepository;
use SortCapy\Db\ItemRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Db\Schema;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Plugin;
use SortCapy\Privacy\Purge;
use SortCapy\Review\Reviewer;
use SortCapy\Sources\Custom\CustomSource;
use SortCapy\Sources\Custom\CustomSources;
use SortCapy\Sources\Custom\DefinitionStore;
use SortCapy\Sources\Forms\Webhook;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceGroup;
use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

require_once __DIR__ . '/Support/SourceTestCase.php';

// phpcs:disable WordPress.DB -- Reading and ageing rows of the plugin's own tables.

/**
 * @covers \SortCapy\Sources\Custom\CustomSource
 * @covers \SortCapy\Sources\Custom\CustomSources
 * @covers \SortCapy\Sources\Custom\Submission
 * @covers \SortCapy\Rest\CustomSourcesController
 * @covers \SortCapy\Abilities\SubmitItem
 */
final class CustomSourcesTest extends SourceTestCase {

	private const ID = 'custom_support_tickets';

	private const TEAM = 'billing-team@example.org';

	private const HOOK_URL = 'https://hooks.example.org/sortcapy';

	private int $admin;

	public function set_up(): void {
		parent::set_up();
		// The test site's default sender (wordpress@localhost) is not a valid address.
		add_filter( 'wp_mail_from', static fn (): string => 'site-robot@example.org' );
		reset_phpmailer_instance();
		foreach ( Capabilities::all() as $capability ) {
			get_role( 'administrator' )->add_cap( $capability );
		}
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	public function tear_down(): void {
		$custom = $this->container_get( CustomSources::class );
		foreach ( array_keys( $this->container_get( DefinitionStore::class )->all() ) as $id ) {
			$custom->delete( $id );
		}
		parent::tear_down();
	}

	/**
	 * A request to the SortCapy namespace.
	 *
	 * @param array<string, mixed> $body JSON body.
	 */
	private function request( string $method, string $path, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/sortcapy/v1' . $path );
		if ( array() !== $body ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	/**
	 * Creates the Source as the admin, then enables it with two categories
	 * (billing with an address, spam rejected), a webhook and a label.
	 */
	private function create_source( array $changes = array() ): CustomSource {
		wp_set_current_user( $this->admin );
		$response = $this->request(
			'POST',
			'/custom-sources',
			array(
				'name'         => 'Support tickets',
				'description'  => 'Tickets from the help desk.',
				'instructions' => 'Sort this support ticket.',
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->enable(
			self::ID,
			$changes + array(
				'categories' => array(
					array(
						'id'          => 'billing',
						'label'       => 'Billing',
						'description' => 'A question about an invoice or a payment.',
						'action'      => 'accept',
						'options'     => array( 'notify_to' => self::TEAM ),
					),
					array(
						'id'          => 'spam',
						'label'       => 'Spam',
						'description' => 'Advertising or a scam.',
						'action'      => 'reject',
						'options'     => array( 'notify_to' => self::TEAM ),
					),
				),
				'options'    => array( 'webhook' => self::HOOK_URL ),
				'flags'      => array(
					array(
						'id'          => 'urgent',
						'label'       => 'Urgent',
						'description' => 'The text says the matter is urgent.',
						'threshold'   => 0.8,
						'actions'     => array( 'email' ),
						'options'     => array( 'notify_to' => 'boss@example.org' ),
					),
				),
			)
		);
		wp_set_current_user( 0 );
		$source = $this->container_get( Registry::class )->get( self::ID );
		$this->assertInstanceOf( CustomSource::class, $source );
		return $source;
	}

	/**
	 * A model answer with the "urgent" label.
	 */
	private static function body( string $category, float $confidence, float $urgent = 0.05 ): string {
		$body                           = json_decode( FakeHttp::choice_body( $category, $confidence ), true );
		$body['answers']['flag_urgent'] = array(
			'type' => 'noul',
			'noul' => $urgent,
		);
		return (string) wp_json_encode( $body );
	}

	/**
	 * Subjects of the mails sent to an address.
	 *
	 * @return list<string>
	 */
	private static function mails_to( string $address ): array {
		$subjects = array();
		foreach ( tests_retrieve_phpmailer_instance()->mock_sent as $sent ) {
			foreach ( $sent['to'] as $to ) {
				if ( $address === $to[0] ) {
					$subjects[] = (string) $sent['subject'];
				}
			}
		}
		return $subjects;
	}

	/**
	 * Queued webhooks.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function webhooks(): array {
		$jobs = array();
		foreach ( as_get_scheduled_actions(
			array(
				'hook'     => Webhook::HOOK,
				'group'    => Plugin::ACTION_GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 50,
				'orderby'  => 'action_id',
				'order'    => 'ASC',
			)
		) as $action ) {
			$jobs[] = $action->get_args()[0];
		}
		return $jobs;
	}

	public function test_an_admin_creates_a_disabled_custom_source(): void {
		$this->create_source( array( 'enabled' => false ) );

		wp_set_current_user( $this->admin );
		$data   = $this->request( 'GET', '/sources' )->get_data();
		$source = current( array_filter( $data['sources'], static fn ( array $s ): bool => self::ID === $s['id'] ) );
		$this->assertIsArray( $source );
		$this->assertSame( 'Support tickets', $source['label'] );
		$this->assertSame( SourceGroup::CUSTOM, $source['group'] );
		$this->assertTrue( $source['available'] );
		$this->assertFalse( $source['enabled'] );
		$this->assertSame( 'Sort this support ticket.', $source['custom']['instructions'] );
		$this->assertSame( SubmitItem::NAME, $source['custom']['ability'] );
		$this->assertStringEndsWith( '/sortcapy/v1/sources/' . self::ID . '/items', $source['custom']['items_url'] );
		$this->assertSame( array( 'accept', 'reject', 'review' ), array_column( $source['outcomes'], 'id' ) );
		$this->assertSame( array( 'notify_to' ), array_column( $source['category_fields'], 'id' ) );
		$this->assertSame( array( 'webhook', 'text_max', 'hourly_cap' ), array_column( $source['fields'], 'id' ) );

		$stored = get_option( DefinitionStore::OPTION );
		$this->assertSame( self::ID, $stored[0]['id'], 'Definitions are an option of the site, prefixed sortcapy_.' );

		// The same name again gets a free identifier.
		$again = $this->request(
			'POST',
			'/custom-sources',
			array(
				'name'         => 'Support tickets',
				'instructions' => 'Sort this ticket.',
			)
		);
		$this->assertSame( self::ID . '_2', $again->get_data()['id'] );
	}

	public function test_only_owners_create_change_or_delete_custom_sources(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$response = $this->request(
			'POST',
			'/custom-sources',
			array(
				'name'         => 'X',
				'instructions' => 'Y',
			)
		);
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( array(), $this->container_get( DefinitionStore::class )->all() );

		wp_set_current_user( $this->admin );
		$bad = $this->request(
			'POST',
			'/custom-sources',
			array(
				'name'         => 'Comments',
				'new_id'       => 'comments',
				'instructions' => 'Y',
			)
		);
		$this->assertSame( 400, $bad->get_status(), 'An identifier without the custom_ prefix is refused.' );
	}

	public function test_an_item_is_masked_classified_recorded_and_acted_on(): void {
		$this->create_source();
		$this->http->respond( 200, self::body( 'billing', 0.93, 0.91 ) );

		$result = sortcapy_classify(
			self::ID,
			'Hello, I was charged twice! Write to jeanne.martin@example.com or call +33 6 12 34 56 78.',
			array(
				'channel' => 'chat',
				'email'   => 'jeanne.martin@example.com',
				'plan'    => 'Pro',
			),
			array( 'reference' => 'ticket-1234' )
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'auto', $result['status'] );
		$this->assertFalse( $result['queued'] );
		$this->assertSame( 'ticket-1234', $result['reference'] );
		$this->assertSame(
			array(
				'id'    => 'billing',
				'label' => 'Billing',
			),
			$result['category']
		);
		$this->assertSame( 0.93, $result['confidence'] );
		$this->assertSame( 'accept', $result['action'] );
		$this->assertSame( array( 'urgent' ), array_column( $result['labels'], 'id' ) );
		$this->assertSame(
			array(
				'emails'  => 1,
				'webhook' => true,
				'review'  => false,
			),
			$result['done']
		);
		$this->assertSame( 'typesafe/jev-1.14-20261014', $result['model'] );

		// Masked before it is sent and stored.
		$state = $this->sent_state();
		$this->assertSame( 'custom item', $state['type'] );
		$this->assertSame( 'Support tickets', $state['source'] );
		$this->assertStringNotContainsString( 'jeanne', $state['text'] );
		$this->assertStringNotContainsString( '12 34 56', $state['text'] );
		$this->assertStringContainsString( '[provided]', $state['text'] );
		$this->assertSame(
			array(
				'channel' => 'chat',
				'email'   => '[provided]',
				'plan'    => 'Pro',
			),
			$state['fields']
		);
		$this->assertSame( array( 'category', 'flag_urgent' ), array_keys( $this->http->sent_body()['questions'] ) );
		$row = $this->container_get( ItemRepository::class )->get( $result['item_id'] );
		$this->assertStringNotContainsString( 'jeanne', (string) $row['text'] . wp_json_encode( $row['context'] ) );

		// Recorded like any decision.
		$decisions = $this->container_get( DecisionRepository::class )->for_object( Schema::ITEM_TYPE, $result['item_id'] );
		$this->assertCount( 1, $decisions );
		$this->assertSame( self::ID, $decisions[0]['source'] );
		$this->assertSame( 'accept', $decisions[0]['applied_action'] );

		// E-mails: the category's address once, the label's address once.
		$this->assertSame( array( '[Billing] New item in Support tickets on Test Blog' ), self::mails_to( self::TEAM ) );
		$this->assertSame( array( '[Urgent] New item in Support tickets on Test Blog' ), self::mails_to( 'boss@example.org' ) );
		$body = (string) tests_retrieve_phpmailer_instance()->mock_sent[0]['body'];
		$this->assertStringContainsString( 'ticket-1234', $body );
		$this->assertStringNotContainsString( 'jeanne', $body );

		// The webhook: the decision, never the text.
		$hooks = self::webhooks();
		$this->assertCount( 1, $hooks );
		$this->assertSame( self::HOOK_URL, $hooks[0]['url'] );
		$payload = $hooks[0]['payload'];
		$this->assertSame( Webhook::ITEM_EVENT, $payload['event'] );
		$this->assertSame( 'ticket-1234', $payload['item']['reference'] );
		$this->assertSame( 'billing', $payload['category']['id'] );
		$this->assertSame( 'accept', $payload['action'] );
		$this->assertStringNotContainsString( 'charged', (string) wp_json_encode( $payload ) );
	}

	public function test_a_rejected_item_sends_no_mail_and_a_doubt_asks_a_human(): void {
		$this->create_source();
		$this->http->respond( 200, self::body( 'spam', 0.97, 0.95 ) );
		$spam = sortcapy_classify( self::ID, 'Cheap watches, click here now!' );
		$this->assertSame( 'reject', $spam['action'] );
		$this->assertSame( 0, $spam['done']['emails'] );
		$this->assertSame( array(), self::mails_to( self::TEAM ) );
		$this->assertSame( array(), self::mails_to( 'boss@example.org' ), 'A rejected item runs no label action.' );

		$this->http->respond( 200, self::body( 'spam', 0.7 ) );
		$maybe = sortcapy_classify( self::ID, 'Is this offer still valid?' );
		$this->assertSame( 'suggested', $maybe['status'] );
		$this->assertSame( 'review', $maybe['action'], 'A suggestion to reject asks a human.' );
		$this->assertTrue( $maybe['done']['review'] );

		$this->http->respond( 200, self::body( 'billing', 0.4 ) );
		$doubt = sortcapy_classify( self::ID, 'Hmm.' );
		$this->assertSame( 'pending_review', $doubt['status'] );
		$this->assertSame( 'review', $doubt['action'] );
		$this->assertSame( array(), self::mails_to( self::TEAM ), 'Nothing is sent before a human decides.' );

		// The reviewer chooses Billing: the address hears of it then, once.
		wp_set_current_user( $this->admin );
		$review = $this->container_get( Reviewer::class )->review( (int) $doubt['decision_id'], Reviewer::CONFIRM, null, $this->admin );
		$this->assertIsArray( $review );
		$this->assertSame( 'accept', $review['applied'] );
		$this->assertSame( array( '[Billing] New item in Support tickets on Test Blog' ), self::mails_to( self::TEAM ) );
		$reviewed = array_values( array_filter( self::webhooks(), static fn ( array $job ): bool => Webhook::ITEM_REVIEWED_EVENT === $job['payload']['event'] ) );
		$this->assertCount( 1, $reviewed );
		$after = $this->container_get( \SortCapy\Sources\Custom\Submission::class )->result( $this->container_get( Registry::class )->get( self::ID ), $doubt['item_id'] );
		$this->assertSame( 'reviewed', $after['status'] );
		$this->assertSame( 'accept', $after['action'] );
	}

	public function test_an_outage_queues_the_item_and_the_queue_decides_later(): void {
		$this->create_source();
		$this->http->respond( 503, 'Service unavailable' );
		$result = sortcapy_classify( self::ID, 'Where is my refund?' );
		$this->assertSame( 'error', $result['status'] );
		$this->assertTrue( $result['queued'] );
		$this->assertNull( $result['action'], 'No action without a decision.' );
		$this->assertTrue( $this->is_queued( self::ID, $result['item_id'] ) );

		$this->http->respond( 200, self::body( 'billing', 0.95 ) );
		$this->run_queue( self::ID, $result['item_id'] );
		$after = $this->container_get( \SortCapy\Sources\Custom\Submission::class )->result( $this->container_get( Registry::class )->get( self::ID ), $result['item_id'] );
		$this->assertSame( 'auto', $after['status'] );
		$this->assertFalse( $after['queued'] );
		$this->assertSame( 'accept', $after['action'] );
		$this->assertCount( 1, self::mails_to( self::TEAM ) );
	}

	public function test_the_rest_route_needs_the_classify_capability_and_answers_async_with_202(): void {
		$this->create_source();

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->request( 'POST', '/sources/' . self::ID . '/items', array( 'text' => 'Hi' ) )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->request( 'POST', '/sources/' . self::ID . '/items', array( 'text' => 'Hi' ) )->get_status() );

		// A robot user with classify_sortcapy only, as for Zapier.
		$robot = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		( new \WP_User( $robot ) )->add_cap( Capabilities::CLASSIFY );
		wp_set_current_user( $robot );
		$this->assertSame(
			403,
			$this->request(
				'POST',
				'/custom-sources',
				array(
					'name'         => 'X',
					'instructions' => 'Y',
				)
			)->get_status()
		);

		$response = $this->request(
			'POST',
			'/sources/' . self::ID . '/items',
			array(
				'text'      => 'My invoice is wrong.',
				'reference' => 'zap-7',
				'mode'      => 'async',
			)
		);
		$this->assertSame( 202, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'queued', $data['status'] );
		$this->assertCount( 0, $this->http->requests, 'Nothing is sent before the queue runs.' );

		$this->http->respond( 200, self::body( 'billing', 0.9 ) );
		$this->run_queue( self::ID, $data['item_id'] );
		$get = $this->request( 'GET', '/sources/' . self::ID . '/items/' . $data['item_id'] );
		$this->assertSame( 200, $get->get_status() );
		$this->assertSame( 'auto', $get->get_data()['status'] );
		$this->assertSame( 'zap-7', $get->get_data()['reference'] );
		$this->assertSame( 404, $this->request( 'GET', '/sources/' . self::ID . '/items/999999' )->get_status() );

		// Sync through REST.
		$this->http->respond( 200, self::body( 'spam', 0.99 ) );
		$sync = $this->request( 'POST', '/sources/' . self::ID . '/items', array( 'text' => 'Buy followers now' ) );
		$this->assertSame( 200, $sync->get_status() );
		$this->assertSame( 'reject', $sync->get_data()['action'] );
	}

	public function test_a_user_who_may_only_send_items_reads_only_its_own(): void {
		$this->create_source();
		$robots = array();
		foreach ( array( 'zapier', 'make' ) as $name ) {
			$robots[ $name ] = self::factory()->user->create( array( 'role' => 'subscriber' ) );
			( new \WP_User( $robots[ $name ] ) )->add_cap( Capabilities::CLASSIFY );
		}
		$send        = function ( int $user ): int {
			wp_set_current_user( $user );
			$response = $this->request(
				'POST',
				'/sources/' . self::ID . '/items',
				array(
					'text' => 'My invoice is wrong.',
					'mode' => 'async',
				)
			);
			$this->assertSame( 202, $response->get_status() );
			return (int) $response->get_data()['item_id'];
		};
		$zapier_item = $send( $robots['zapier'] );
		$make_item   = $send( $robots['make'] );
		$this->assertSame( (string) $robots['zapier'], $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT submitted_by FROM %i WHERE id = %d', Schema::items_table(), $zapier_item ) ) );

		$status = function ( int $user, int $item ): int {
			wp_set_current_user( $user );
			return $this->request( 'GET', '/sources/' . self::ID . '/items/' . $item )->get_status();
		};
		$this->assertSame( 200, $status( $robots['zapier'], $zapier_item ) );
		$this->assertSame( 404, $status( $robots['zapier'], $make_item ), "Another automation's item answers like a missing one." );
		$this->assertSame( 200, $status( $robots['make'], $make_item ) );

		// Sent by the site's code as the admin: not the robots'.
		wp_set_current_user( $this->admin );
		$this->http->respond( 200, self::body( 'billing', 0.9 ) );
		$php_item = sortcapy_classify( self::ID, 'Where is my refund?' );
		$this->assertIsArray( $php_item );
		$this->assertSame( 404, $status( $robots['zapier'], (int) $php_item['item_id'] ) );

		// Those who review or manage SortCapy read every item.
		$reviewer = self::factory()->user->create( array( 'role' => 'editor' ) );
		( new \WP_User( $reviewer ) )->add_cap( Capabilities::REVIEW );
		( new \WP_User( $reviewer ) )->add_cap( Capabilities::CLASSIFY );
		foreach ( array( $reviewer, $this->admin ) as $user ) {
			$this->assertSame( 200, $status( $user, $zapier_item ) );
			$this->assertSame( 200, $status( $user, $make_item ) );
		}
	}

	public function test_a_filter_masks_names_and_e_mails_are_masked_in_the_reference(): void {
		$this->create_source();
		add_filter(
			'sortcapy/custom/masked_text',
			static function ( string $masked, string $text, string $source_id ): string {
				return self::ID === $source_id && str_contains( $text, 'Jeanne' ) ? str_replace( 'Jeanne Martin', '[customer]', $masked ) : $masked;
			},
			10,
			3
		);
		$this->http->respond( 200, self::body( 'billing', 0.93 ) );

		$result = sortcapy_classify( self::ID, 'Jeanne Martin says she was charged twice.', array(), array( 'reference' => 'jeanne.martin@example.com' ) );

		$this->assertIsArray( $result );
		$this->assertSame( '[provided]', $result['reference'] );
		$this->assertSame( '[customer] says she was charged twice.', $this->sent_state()['text'] );
		$stored = $this->container_get( ItemRepository::class )->get( (int) $result['item_id'] );
		$this->assertNotNull( $stored );
		$this->assertSame( '[customer] says she was charged twice.', $stored['text'] );
		$this->assertSame( '[provided]', $stored['reference'] );

		// A filter that leaves nothing to sort refuses the item before any call.
		add_filter( 'sortcapy/custom/masked_text', '__return_empty_string', 20 );
		$requests = count( $this->http->requests );
		$empty    = sortcapy_classify( self::ID, 'Jeanne Martin again.' );
		$this->assertInstanceOf( WP_Error::class, $empty );
		$this->assertSame( 'sortcapy_empty_text', $empty->get_error_code() );
		$this->assertCount( $requests, $this->http->requests );
	}

	public function test_invalid_items_and_the_hourly_cap_are_refused_before_any_call(): void {
		$this->create_source( array( 'options' => array( 'hourly_cap' => 2 ) ) );
		$this->http->respond( 200, self::body( 'billing', 0.9 ) );

		$this->assertSame( 'sortcapy_empty_text', sortcapy_classify( self::ID, '   ' )->get_error_code() );
		$this->assertSame( 'sortcapy_text_too_long', sortcapy_classify( self::ID, str_repeat( 'a', 70000 ) )->get_error_code() );
		$this->assertSame( 'sortcapy_invalid_context', sortcapy_classify( self::ID, 'Hi', array( 'nested' => array( 'no' ) ) )->get_error_code() );
		$this->assertSame( 'sortcapy_invalid_context', sortcapy_classify( self::ID, 'Hi', array( 'k' => str_repeat( 'v', 1001 ) ) )->get_error_code() );
		$this->assertSame( 'sortcapy_invalid_mode', sortcapy_classify( self::ID, 'Hi', array(), array( 'mode' => 'later' ) )->get_error_code() );
		$this->assertSame( 'sortcapy_invalid_reference', sortcapy_classify( self::ID, 'Hi', array(), array( 'reference' => str_repeat( 'r', 192 ) ) )->get_error_code() );
		$this->assertSame( 'sortcapy_source_not_found', sortcapy_classify( 'comments', 'Hi' )->get_error_code(), 'Only custom Sources take items.' );
		$this->assertCount( 0, $this->http->requests );

		$this->http->respond( 200, self::body( 'billing', 0.9 ) );
		$this->assertIsArray( sortcapy_classify( self::ID, 'One' ) );
		$this->assertIsArray( sortcapy_classify( self::ID, 'Two' ) );
		$capped = sortcapy_classify( self::ID, 'Three' );
		$this->assertInstanceOf( WP_Error::class, $capped );
		$this->assertSame( 'sortcapy_rate_limited', $capped->get_error_code() );
		$this->assertSame( 429, $capped->get_error_data()['status'] );
		$this->assertCount( 2, $this->http->requests );

		$this->enable( self::ID, array( 'enabled' => false ) );
		$this->assertSame( 'sortcapy_source_disabled', sortcapy_classify( self::ID, 'Four' )->get_error_code() );
	}

	public function test_the_submit_ability_sends_an_item(): void {
		$this->create_source();
		$this->assertTrue( wp_has_ability( SubmitItem::NAME ) );
		$ability = wp_get_ability( SubmitItem::NAME );
		$this->assertFalse( $ability->get_meta()['annotations']['readonly'] );
		$this->assertFalse( $ability->get_meta()['annotations']['idempotent'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse(
			$ability->check_permissions(
				array(
					'source' => self::ID,
					'text'   => 'Hi',
				)
			)
		);

		wp_set_current_user( $this->admin );
		$this->http->respond( 200, self::body( 'billing', 0.92 ) );
		$result = $ability->execute(
			array(
				'source'  => self::ID,
				'text'    => 'Please resend my invoice.',
				'context' => array( 'channel' => 'n8n' ),
			)
		);
		$this->assertIsArray( $result );
		$this->assertSame( 'billing', $result['category']['id'] );
		$this->assertSame( 'accept', $result['action'] );
	}

	public function test_a_source_is_renamed_then_deleted_with_its_items(): void {
		$this->create_source();
		$this->http->respond( 200, self::body( 'billing', 0.92 ) );
		$item = sortcapy_classify( self::ID, 'Invoice question' );

		wp_set_current_user( $this->admin );
		$renamed = $this->request( 'POST', '/custom-sources/' . self::ID, array( 'name' => 'Help desk' ) );
		$this->assertSame( 200, $renamed->get_status() );
		$this->assertSame( 'Help desk', $renamed->get_data()['label'] );
		$this->assertSame( self::ID, $renamed->get_data()['id'], 'The identifier never changes.' );
		$this->assertTrue( $renamed->get_data()['enabled'], 'Renaming keeps the settings.' );

		$deleted = $this->request( 'DELETE', '/custom-sources/' . self::ID );
		$this->assertSame( 200, $deleted->get_status() );
		$this->assertNull( $this->container_get( Registry::class )->get( self::ID ) );
		$this->assertArrayNotHasKey( self::ID, (array) get_option( SourceSettingsStore::OPTION, array() ) );
		$this->assertNull( $this->container_get( ItemRepository::class )->get( $item['item_id'] ) );
		$this->assertCount( 1, $this->container_get( DecisionRepository::class )->for_object( Schema::ITEM_TYPE, $item['item_id'] ), 'Decisions stay for the statistics.' );
		$this->assertSame( 404, $this->request( 'DELETE', '/custom-sources/' . self::ID )->get_status() );
	}

	public function test_texts_go_with_the_raw_answers_and_items_with_the_decisions(): void {
		global $wpdb;
		$this->create_source();
		$this->http->respond( 200, self::body( 'billing', 0.95 ) );
		$old = sortcapy_classify( self::ID, 'An old ticket' );
		$this->http->respond( 200, self::body( 'billing', 0.3 ) );
		$doubt = sortcapy_classify( self::ID, 'An old doubt' );

		$table = Schema::items_table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET created_at = %s", gmdate( 'Y-m-d H:i:s', time() - 20 * DAY_IN_SECONDS ) ) );
		$this->container_get( Purge::class )->purge_once( Purge::BATCH );

		$items = $this->container_get( ItemRepository::class );
		$this->assertNull( $items->get( $old['item_id'] )['text'], 'The text is emptied after 15 days.' );
		$this->assertSame( 'An old doubt', $items->get( $doubt['item_id'] )['text'], 'An item waiting for a human keeps its text.' );
		$this->assertNull( $this->container_get( Registry::class )->get( self::ID )->load( $old['item_id'] ) );

		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET created_at = %s", gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS ) ) );
		$this->container_get( Purge::class )->purge_once( Purge::BATCH );
		$this->assertNull( $items->get( $old['item_id'] ), 'The item is deleted after 90 days.' );
		$this->assertNotNull( $items->get( $doubt['item_id'] ) );
		$this->assertSame( '', $this->container_get( MetaMirror::class )->read( Schema::ITEM_TYPE, $old['item_id'] )['status'], 'Its meta went with it.' );
	}

	public function test_without_a_key_or_in_demo_mode_nothing_is_sent(): void {
		$this->create_source();
		$this->container_get( \SortCapy\Settings\ApiKeyStore::class )->delete( \SortCapy\Jev\ProviderId::OpenRouter );
		$this->assertSame( 'sortcapy_not_configured', sortcapy_classify( self::ID, 'Hi' )->get_error_code() );
		update_option( 'sortcapy_settings', array( 'demo' => true ) + (array) get_option( 'sortcapy_settings', array() ) );
		$this->assertSame( 'sortcapy_demo_mode', sortcapy_classify( self::ID, 'Hi' )->get_error_code() );
		$this->assertCount( 0, $this->http->requests );
	}

	public function test_items_are_scheduled_like_any_source(): void {
		$this->create_source();
		$result = sortcapy_classify( self::ID, 'Later please', array(), array( 'mode' => 'async' ) );
		$this->assertTrue( as_has_scheduled_action( Scheduler::CLASSIFY_HOOK, array( self::ID, $result['item_id'] ), Plugin::ACTION_GROUP ) );
		$this->assertGreaterThan( 0, $this->container_get( MetaMirror::class )->read( Schema::ITEM_TYPE, $result['item_id'] )['pending'] );
	}
}
