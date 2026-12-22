<?php
/**
 * The sortcapy/stats, sortcapy/get-rules and sortcapy/update-rules abilities,
 * and what the four abilities share (registration, permissions, HTTP verbs).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Abilities\Classify;
use SortCapy\Abilities\GetRules;
use SortCapy\Abilities\Registrar;
use SortCapy\Abilities\Stats;
use SortCapy\Abilities\SubmitItem;
use SortCapy\Abilities\UpdateRules;
use SortCapy\Capabilities;
use SortCapy\Db\Schema;
use SortCapy\Review\Stats as Volumes;
use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Tests\Integration\Support\SourceTestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Abilities\Registrar
 * @covers \SortCapy\Abilities\Stats
 * @covers \SortCapy\Abilities\GetRules
 * @covers \SortCapy\Abilities\UpdateRules
 */
final class AbilitiesTest extends SourceTestCase {

	private int $admin;

	private int $moderator;

	private int $subscriber;

	public function set_up(): void {
		parent::set_up();
		get_role( 'administrator' )->add_cap( Capabilities::MANAGE );
		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
		$this->admin      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->moderator  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $this->moderator )->add_cap( Capabilities::REVIEW );
	}

	public function test_the_five_abilities_are_registered_as_documented(): void {
		$expected = array(
			Classify::NAME    => array( false, false, true ),
			Stats::NAME       => array( true, false, true ),
			GetRules::NAME    => array( true, false, true ),
			UpdateRules::NAME => array( false, true, false ),
			SubmitItem::NAME  => array( false, false, false ),
		);
		$this->assertTrue( wp_has_ability_category( Registrar::CATEGORY ) );
		foreach ( $expected as $name => $annotations ) {
			$ability = wp_get_ability( $name );
			$this->assertNotNull( $ability, $name );
			$this->assertSame( Registrar::CATEGORY, $ability->get_category() );
			$meta = $ability->get_meta();
			$this->assertSame( array_combine( array( 'readonly', 'destructive', 'idempotent' ), $annotations ), $meta['annotations'], $name );
			$this->assertTrue( $meta['show_in_rest'], $name );
			$this->assertTrue( $meta['public'], $name );
			$this->assertTrue( $meta['mcp']['public'], $name );
			$this->assertSame( 'object', $ability->get_input_schema()['type'], $name );
			$this->assertSame( 'object', $ability->get_output_schema()['type'], $name );
		}

		wp_set_current_user( $this->admin );
		$listed = $this->rest( 'GET', '/wp-abilities/v1/abilities', array( 'category' => Registrar::CATEGORY ) );
		$this->assertSame( 200, $listed->get_status() );
		$names = array_column( $listed->get_data(), 'name' );
		sort( $names );
		$this->assertSame( array( Classify::NAME, GetRules::NAME, Stats::NAME, SubmitItem::NAME, UpdateRules::NAME ), $names );
	}

	public function test_permissions_follow_the_rest_api(): void {
		$cases = array(
			'subscriber' => array( $this->subscriber, false, false ),
			'moderator'  => array( $this->moderator, true, false ),
			'admin'      => array( $this->admin, true, true ),
		);
		foreach ( $cases as $who => list( $user, $stats, $manage ) ) {
			wp_set_current_user( $user );
			$this->assertSame( $stats, wp_get_ability( Stats::NAME )->check_permissions( array() ), "{$who}: stats" );
			$this->assertSame( $manage, wp_get_ability( GetRules::NAME )->check_permissions( array() ), "{$who}: get-rules" );
			$this->assertSame( $manage, wp_get_ability( UpdateRules::NAME )->check_permissions( array( 'source' => 'comments' ) ), "{$who}: update-rules" );
			$this->assertSame( $manage, wp_get_ability( Classify::NAME )->check_permissions( array( 'text' => 'Hi' ) ), "{$who}: classify" );
		}

		// Over REST: a moderator reads the statistics, nothing else.
		wp_set_current_user( $this->moderator );
		$this->assertSame( 200, $this->run_ability( 'GET', Stats::NAME, array( 'days' => 7 ) )->get_status() );
		$this->assertSame( 403, $this->run_ability( 'GET', GetRules::NAME, array( 'source' => 'comments' ) )->get_status() );
		$this->assertSame(
			403,
			$this->run_ability(
				'POST',
				UpdateRules::NAME,
				array(
					'source'         => 'comments',
					'auto_threshold' => 0.9,
				)
			)->get_status()
		);
		$this->assertSame(
			403,
			$this->run_ability(
				'POST',
				Classify::NAME,
				array(
					'text'   => 'Hi',
					'source' => 'comments',
				)
			)->get_status()
		);
		$this->assertFalse( get_option( SourceSettingsStore::OPTION ) );
		$this->assertCount( 0, $this->http->requests );
	}

	public function test_readonly_abilities_take_get_and_the_others_post(): void {
		wp_set_current_user( $this->admin );
		$this->assertSame( 200, $this->run_ability( 'GET', Stats::NAME, array( 'days' => 7 ) )->get_status() );
		$this->assertSame( 405, $this->run_ability( 'POST', Stats::NAME, array( 'days' => 7 ) )->get_status() );
		$this->assertSame( 200, $this->run_ability( 'GET', GetRules::NAME, array( 'source' => 'comments' ) )->get_status() );
		$this->assertSame( 405, $this->run_ability( 'POST', GetRules::NAME, array( 'source' => 'comments' ) )->get_status() );
		$this->assertSame( 405, $this->run_ability( 'GET', UpdateRules::NAME, array( 'source' => 'comments' ) )->get_status() );
		$this->assertSame( 405, $this->run_ability( 'DELETE', UpdateRules::NAME, array( 'source' => 'comments' ) )->get_status() );
		$this->assertSame( 405, $this->run_ability( 'GET', Classify::NAME, array( 'text' => 'Hi' ) )->get_status() );
	}

	public function test_update_rules_takes_post_never_delete_nor_get(): void {
		wp_set_current_user( $this->admin );
		$input = array(
			'source'         => 'comments',
			'auto_threshold' => 0.9,
		);

		// Destructive and idempotent abilities would require DELETE, with the
		// rules in the URL (WP_REST_Abilities_V1_Run_Controller::validate_request_method()).
		foreach ( array( 'DELETE', 'GET' ) as $method ) {
			$refused = $this->run_ability( $method, UpdateRules::NAME, $input );
			$this->assertSame( 405, $refused->get_status(), $method );
			$this->assertSame( 'rest_ability_invalid_method', $refused->get_data()['code'], $method );
		}
		$this->assertFalse( get_option( SourceSettingsStore::OPTION ), 'Nothing saved by a refused method.' );

		$accepted = $this->run_ability( 'POST', UpdateRules::NAME, $input );
		$this->assertSame( 200, $accepted->get_status() );
		$this->assertSame( 0.9, $accepted->get_data()['rules']['auto_threshold'] );
	}

	public function test_stats_returns_the_volumes_per_source_and_category(): void {
		$this->insert_decision( 'comments', 'spam', 'auto' );
		$this->insert_decision( 'comments', 'spam', 'auto' );
		$this->insert_decision( 'comments', 'spam', 'pending_review' );
		$this->insert_decision( 'comments', 'ham', 'auto' );
		$this->insert_decision( 'comments', null, 'error' );
		$this->insert_decision( 'posts', 'news', 'suggested' );
		$this->insert_decision( 'comments', 'spam', 'auto', 10 * DAY_IN_SECONDS );

		wp_set_current_user( $this->moderator );
		$result = $this->run_ability( 'GET', Stats::NAME, array( 'days' => 7 ) );
		$this->assertSame( 200, $result->get_status() );
		$data = $result->get_data();
		$this->assertSame( 7, $data['period']['days'] );
		$this->assertSame(
			$this->container_get( Volumes::class )->volumes( 7, time() )['sources'],
			$data['sources']
		);

		$comments = $this->by_id( $data['sources'], 'comments' );
		$this->assertSame( 5, $comments['decisions'], 'The decision of 10 days ago is out of the period.' );
		$this->assertSame( 1, $comments['errors'] );
		$spam = $this->by_id( $comments['categories'], 'spam' );
		$this->assertSame(
			array(
				'decisions'      => 3,
				'auto'           => 2,
				'suggested'      => 0,
				'pending_review' => 1,
			),
			array_intersect_key( $spam, array_flip( array( 'decisions', 'auto', 'suggested', 'pending_review' ) ) )
		);

		// One Source; without input, the last 7 days.
		$only = wp_get_ability( Stats::NAME )->execute( array( 'source' => 'posts' ) );
		$this->assertIsArray( $only );
		$this->assertSame( array( 'posts' ), array_column( $only['sources'], 'id' ) );
		$default = wp_get_ability( Stats::NAME )->execute();
		$this->assertIsArray( $default );
		$this->assertSame( Stats::DEFAULT_DAYS, $default['period']['days'] );
	}

	public function test_stats_refuses_an_unknown_source_and_a_period_out_of_bounds(): void {
		wp_set_current_user( $this->admin );
		$unknown = wp_get_ability( Stats::NAME )->execute( array( 'source' => 'nope' ) );
		$this->assertInstanceOf( WP_Error::class, $unknown );
		$this->assertSame( 'sortcapy_source_not_found', $unknown->get_error_code() );
		$this->assertSame( 400, $this->run_ability( 'GET', Stats::NAME, array( 'days' => 0 ) )->get_status() );
		$this->assertSame( 400, $this->run_ability( 'GET', Stats::NAME, array( 'days' => 366 ) )->get_status() );
	}

	public function test_get_rules_describes_the_sources(): void {
		wp_set_current_user( $this->admin );
		$all = wp_get_ability( GetRules::NAME )->execute();
		$this->assertIsArray( $all );
		$this->assertContains( 'comments', array_column( $all['sources'], 'id' ) );

		$result = $this->run_ability( 'GET', GetRules::NAME, array( 'source' => 'comments' ) );
		$this->assertSame( 200, $result->get_status() );
		$comments = $result->get_data()['sources'][0];
		$this->assertSame( 'comments', $comments['id'] );
		$this->assertFalse( $comments['enabled'] );
		$this->assertSame( 0.85, $comments['rules']['auto_threshold'] );
		$this->assertSame( 0.6, $comments['rules']['review_floor'] );
		$this->assertSame( array( 'ham', 'spam', 'toxic' ), array_column( $comments['rules']['categories'], 'id' ) );
		$this->assertContains( 'spam', array_column( $comments['outcomes'], 'id' ) );
		$this->assertTrue( $comments['categories_editable'] );

		$unknown = wp_get_ability( GetRules::NAME )->execute( array( 'source' => 'nope' ) );
		$this->assertInstanceOf( WP_Error::class, $unknown );
		$this->assertSame( 'sortcapy_source_not_found', $unknown->get_error_code() );
	}

	public function test_update_rules_saves_what_the_sources_screen_reads(): void {
		wp_set_current_user( $this->admin );
		$result = $this->run_ability(
			'POST',
			UpdateRules::NAME,
			array(
				'source'              => 'comments',
				'auto_threshold'      => 0.9,
				'review_floor'        => 0.5,
				'category_thresholds' => array( 'spam' => 0.95 ),
			)
		);

		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( 0.9, $result->get_data()['rules']['auto_threshold'] );

		$listed   = $this->rest( 'GET', '/sortcapy/v1/sources' )->get_data()['sources'];
		$comments = $this->by_id( $listed, 'comments' );
		$this->assertSame( 0.9, $comments['settings']['auto_threshold'] );
		$this->assertSame( 0.5, $comments['settings']['review_floor'] );
		$this->assertSame( array( 'spam' => 0.95 ), (array) $comments['settings']['category_thresholds'] );
		$this->assertFalse( $comments['enabled'], 'Changing the rules does not turn the source on.' );
	}

	/**
	 * Same cases as SourcesRouteTest::invalid_bodies().
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function invalid_rules(): array {
		return SourcesRouteTest::invalid_bodies();
	}

	/**
	 * @dataProvider invalid_rules
	 * @param array<string, mixed> $rules Rules.
	 */
	public function test_update_rules_refuses_what_the_rest_api_refuses( array $rules ): void {
		wp_set_current_user( $this->admin );
		$result = $this->run_ability( 'POST', UpdateRules::NAME, array( 'source' => 'comments' ) + $rules );

		$this->assertSame( 400, $result->get_status() );
		$this->assertFalse( get_option( SourceSettingsStore::OPTION ) );
	}

	public function test_update_rules_does_not_turn_a_source_on_or_off(): void {
		wp_set_current_user( $this->admin );
		$result = $this->run_ability(
			'POST',
			UpdateRules::NAME,
			array(
				'source'         => 'comments',
				'enabled'        => true,
				'auto_threshold' => 0.9,
			)
		);

		$this->assertSame( 400, $result->get_status() );
		$this->assertFalse( get_option( SourceSettingsStore::OPTION ) );
		// A plugin may explain a refused input from WordPress 7.1
		// (wp_ability_validate_input); before, the input schema refuses it.
		if ( version_compare( get_bloginfo( 'version' ), '7.1', '<' ) ) {
			$this->assertSame( 'ability_invalid_input', $result->get_data()['code'] );
			return;
		}
		$this->assertSame( 'sortcapy_enabled_not_allowed', $result->get_data()['code'] );
		$this->assertStringContainsString( 'SortCapy > Integrations', $result->get_data()['message'] );
	}

	public function test_update_rules_needs_a_known_source_and_a_rule(): void {
		wp_set_current_user( $this->admin );
		$unknown = wp_get_ability( UpdateRules::NAME )->execute(
			array(
				'source'         => 'nope',
				'auto_threshold' => 0.9,
			)
		);
		$this->assertInstanceOf( WP_Error::class, $unknown );
		$this->assertSame( 'sortcapy_source_not_found', $unknown->get_error_code() );

		$nothing = wp_get_ability( UpdateRules::NAME )->execute( array( 'source' => 'comments' ) );
		$this->assertInstanceOf( WP_Error::class, $nothing );
		$this->assertSame( 'sortcapy_no_rules', $nothing->get_error_code() );

		$this->assertSame( 400, $this->run_ability( 'POST', UpdateRules::NAME, array( 'auto_threshold' => 0.9 ) )->get_status(), 'The source is required.' );
	}

	/**
	 * Runs an ability through `/wp-abilities/v1/abilities/{name}/run`.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $name   Ability name.
	 * @param array<string, mixed> $input  Input.
	 */
	private function run_ability( string $method, string $name, array $input ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/wp-abilities/v1/abilities/' . $name . '/run' );
		if ( 'POST' === $method ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( array( 'input' => $input ) ) );
		} else {
			$request->set_query_params( array( 'input' => $input ) );
		}
		return rest_ensure_response( rest_do_request( $request ) );
	}

	/**
	 * A REST request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $query  Query parameters.
	 */
	private function rest( string $method, string $route, array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_query_params( $query );
		return rest_ensure_response( rest_do_request( $request ) );
	}

	/**
	 * A decision row, an hour ago by default.
	 *
	 * @param string      $source Source.
	 * @param string|null $label  Category.
	 * @param string      $status Status.
	 * @param int         $ago    Seconds before now.
	 */
	private function insert_decision( string $source, ?string $label, string $status, int $ago = HOUR_IN_SECONDS ): void {
		global $wpdb;
		static $object = 1000;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			Schema::decisions_table(),
			array(
				'source'         => $source,
				'object_type'    => 'comments' === $source ? 'comment' : 'post',
				'object_id'      => ++$object,
				'context'        => 'realtime',
				'prompt_version' => 'pv-a',
				'label'          => $label,
				'confidence'     => null === $label ? null : 0.9,
				'provider'       => 'openrouter',
				'model'          => 'm1',
				'cost_nanos'     => 1000,
				'latency_ms'     => 100,
				'status'         => $status,
				'error_code'     => null === $label ? 'network' : null,
				'created_at'     => gmdate( 'Y-m-d H:i:s', time() - $ago ),
			)
		);
	}

	/**
	 * The item of a list with this identifier.
	 *
	 * @param list<array<string, mixed>> $items Items.
	 * @param string                     $id    Identifier.
	 * @return array<string, mixed>
	 */
	private function by_id( array $items, string $id ): array {
		foreach ( $items as $item ) {
			if ( $id === $item['id'] ) {
				return $item;
			}
		}
		$this->fail( "No item {$id}." );
	}
}
