<?php
/**
 * Admin menu: names, order and number of items to review.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Admin\Menu;
use SortCapy\Capabilities;
use SortCapy\Db\DecisionRepository;
use SortCapy\Jev\ProviderId;
use SortCapy\Review\Reviewer;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\Settings;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Admin\Menu
 * @covers \SortCapy\Db\DecisionRepository
 */
final class MenuTest extends SourceTestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$this->enable( 'comments' );
		get_role( 'administrator' )->add_cap( Capabilities::REVIEW );
		get_role( 'administrator' )->add_cap( Capabilities::MANAGE );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		unset( $GLOBALS['submenu'] );
		parent::tear_down();
	}

	/**
	 * Sub-pages as WordPress prints them.
	 *
	 * @return list<array{0: string, 2: string}>
	 */
	private function items(): array {
		unset( $GLOBALS['submenu'] );
		$service = $this->container_get( Menu::class );
		$service->register();
		$service->hide_catalog();
		return array_values( $GLOBALS['submenu'][ Menu::SLUG ] );
	}

	/**
	 * Holds a visitor's comment for review and returns its decision.
	 */
	private function hold( string $text ): int {
		wp_set_current_user( 0 );
		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.4 ) );
		$id = $this->post_comment( $text );
		$this->assertIsInt( $id );
		wp_set_current_user( $this->admin );
		return $this->mirror( $id )['decision_id'];
	}

	public function test_the_pages_follow_the_order_of_use_and_the_catalog_has_no_item(): void {
		$items = $this->items();

		$this->assertSame(
			array( 'Overview', 'To review', 'Integrations', 'Existing content', 'Accuracy', 'Settings' ),
			array_column( $items, 0 )
		);
		$this->assertSame(
			array( 'sortcapy', 'sortcapy-review', 'sortcapy-sources', 'sortcapy-bulk', 'sortcapy-quality', 'sortcapy-settings' ),
			array_column( $items, 2 ),
			'The addresses do not change.'
		);
	}

	public function test_the_former_catalog_address_leads_to_integrations(): void {
		$menu = $this->container_get( Menu::class );
		$menu->register();
		$hook = get_plugin_page_hookname( Menu::CATALOG_SLUG, Menu::SLUG );
		$this->assertNotFalse( has_action( 'load-' . $hook, array( $menu, 'redirect_catalog' ) ) );
		$this->assertFalse( $menu->is_sortcapy_screen( $hook ), 'It loads no script: nothing is printed.' );

		// The redirect ends the request: stop it at the address.
		add_filter(
			'wp_redirect',
			static function ( string $location ): string {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Read by the assertion below.
				throw new \RuntimeException( $location );
			}
		);
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( admin_url( 'admin.php?page=sortcapy-sources&add=plugin' ) );
		$menu->redirect_catalog();
	}

	public function test_the_number_to_review_follows_the_queue(): void {
		$first = $this->hold( 'Buy cheap backlinks now, first offer.' );
		$this->assertStringContainsString( '1 item to review', $this->items()[1][0] );

		$this->hold( 'Buy cheap backlinks now, second offer.' );
		$this->assertStringContainsString( '2 items to review', $this->items()[1][0], 'A new decision clears the cached number.' );

		$this->container_get( Reviewer::class )->review( $first, Reviewer::CONFIRM, null, $this->admin );
		$this->assertStringContainsString( '1 item to review', $this->items()[1][0], 'So does a review.' );
	}

	public function test_the_number_is_cached_between_two_pages(): void {
		$this->hold( 'Buy cheap backlinks now, only offer.' );
		$decisions = $this->container_get( DecisionRepository::class );
		$this->assertSame( 1, $decisions->queue_size() );

		$queries = get_num_queries();
		$decisions->queue_size();
		$this->assertSame( $queries, get_num_queries() );
	}

	public function test_demo_mode_shows_no_number(): void {
		$this->hold( 'Buy cheap backlinks now, one more.' );
		$this->container_get( ApiKeyStore::class )->delete( ProviderId::OpenRouter );
		$this->container_get( Settings::class )->update_data( null, true );

		$this->assertSame( 'To review', $this->items()[1][0] );
	}
}
