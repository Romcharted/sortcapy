<?php
/**
 * WooCommerce products Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Field;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Posts\PostsSource;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Sources\WooCommerce\ProductsSource;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Sources\WooCommerce\ProductsSource
 * @covers \SortCapy\Sources\Posts\TermsSource
 */
final class ProductsSourceTest extends SourceTestCase {

	private int $shoes;

	private int $running;

	private int $bags;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed on the test site.' );
		}
		$this->shoes   = (int) self::factory()->term->create(
			array(
				'taxonomy'    => 'product_cat',
				'name'        => 'Shoes',
				'description' => 'Footwear for every day and for sport.',
			)
		);
		$this->running = (int) self::factory()->term->create(
			array(
				'taxonomy' => 'product_cat',
				'name'     => 'Running',
				'parent'   => $this->shoes,
			)
		);
		$this->bags    = (int) self::factory()->term->create(
			array(
				'taxonomy' => 'product_cat',
				'name'     => 'Bags',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
	}

	public function test_the_posts_source_no_longer_offers_products(): void {
		$posts = $this->container_get( Registry::class )->get( 'posts' );
		$this->assertInstanceOf( PostsSource::class, $posts );
		$types = array();
		foreach ( $posts->settings_fields() as $field ) {
			if ( 'post_type' === $field->id ) {
				$types = array_column( $field->choices, 'value' );
			}
		}
		$this->assertContains( 'post', $types );
		$this->assertNotContains( 'product', $types, 'Products are filed by the Products Source.' );
	}

	public function test_the_settings_offer_product_taxonomies_but_not_attributes(): void {
		$this->attribute();
		$fields = array();
		foreach ( $this->source()->settings_fields() as $field ) {
			$fields[ $field->id ] = $field;
		}
		$this->assertSame( array( 'taxonomies', 'term_choice', 'meta_fields', 'mode', Field::TEXT_LENGTH ), array_keys( $fields ) );
		$taxonomies = array_column( $fields['taxonomies']->choices, 'value' );
		$this->assertContains( 'product_cat', $taxonomies );
		$this->assertContains( 'product_tag', $taxonomies );
		$this->assertNotContains( 'pa_color', $taxonomies, 'Attribute terms are not offered.' );
		$this->assertNotContains( 'product_shipping_class', $taxonomies );
		$this->assertNotContains( 'product_type', $taxonomies );
		$this->assertSame( array( 'product_cat' ), $this->source()->default_settings()->option_list( 'taxonomies' ) );
	}

	public function test_uncategorized_is_never_offered(): void {
		$settings = $this->container_get( SourceSettingsStore::class )->get( $this->source() );
		$ids      = array_map( static fn ( $category ): string => $category->id, $settings->categories );
		$this->assertContains( 't' . $this->shoes, $ids );
		$this->assertNotContains( 't' . (int) get_option( 'default_product_cat' ), $ids );
		$this->assertSame( 'none', end( $ids ) );
	}

	public function test_a_new_product_is_classified_30_seconds_later_with_its_attributes_and_price(): void {
		$this->enable( 'products', array( 'options' => array( 'mode' => 'assign' ) + $this->source()->default_settings()->options ) );

		$id = $this->publish();

		$this->assertCount( 0, $this->http->requests, 'Nothing is sent before WooCommerce saved the product data.' );
		$this->assertTrue( $this->is_queued( 'products', $id ) );
		$this->assertGreaterThan( 0, $this->container_get( MetaMirror::class )->read( 'post', $id )['pending'] );

		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->running, 0.94 ) );
		$this->run_queue( 'products', $id );

		$state = $this->sent_state();
		$this->assertSame( 'product', $state['post_type'] );
		$this->assertSame( 'Trail runner 3', $state['title'] );
		$this->assertStringContainsString( 'Light shoes for trails.', $state['text'] );
		$this->assertSame( 'Simple product', $state['fields']['Product type'] );
		$this->assertSame( '89.90 ' . get_woocommerce_currency(), $state['fields']['Price'] );
		$this->assertEqualsCanonicalizing( array( 'Red', 'Blue' ), explode( ', ', (string) ( $state['fields'][ wc_attribute_label( 'pa_color' ) ] ?? '' ) ), 'Under the label WooCommerce gives the attribute.' );
		$this->assertSame( 'Mesh', $state['fields']['Material'] );
		$this->assertStringContainsString( 'product sold in an online store', $this->http->sent_body()['questions']['category']['instructions'] ?? '' );

		$names = wp_get_object_terms( $id, 'product_cat', array( 'fields' => 'names' ) );
		$this->assertContains( 'Running', $names, 'Added in Add mode.' );
		$this->assertSame( Decision::CONTEXT_RECHECK, $this->container_get( \SortCapy\Db\DecisionRepository::class )->for_object( 'post', $id )[0]['context'] );
	}

	public function test_bulk_counts_published_products(): void {
		$this->enable( 'products' );
		$this->publish();
		$this->publish( 'draft' );
		$this->assertSame( 1, $this->source()->bulk_count( new BulkSelection( 'publish', '', '', true ) ) );
		$this->assertSame( 2, $this->source()->bulk_count( new BulkSelection( 'all', '', '', true ) ) );
	}

	/**
	 * A product with attributes, a price and the default category, saved like
	 * WooCommerce's own screens do.
	 *
	 * @param string $status Status.
	 */
	private function publish( string $status = 'publish' ): int {
		$color = $this->attribute();
		$terms = array();
		foreach ( array( 'Red', 'Blue' ) as $name ) {
			$term    = wp_insert_term( $name, 'pa_color' );
			$terms[] = is_array( $term ) ? (int) $term['term_id'] : (int) get_term_by( 'name', $name, 'pa_color' )->term_id;
		}
		$taxonomy = new \WC_Product_Attribute();
		$taxonomy->set_id( $color );
		$taxonomy->set_name( 'pa_color' );
		$taxonomy->set_options( $terms );
		$taxonomy->set_visible( true );
		$custom = new \WC_Product_Attribute();
		$custom->set_name( 'Material' );
		$custom->set_options( array( 'Mesh' ) );
		$custom->set_visible( true );

		$product = new \WC_Product_Simple();
		$product->set_name( 'Trail runner 3' );
		$product->set_short_description( 'Light shoes for trails.' );
		$product->set_description( 'A grippy sole and a breathable upper.' );
		$product->set_regular_price( '89.90' );
		$product->set_attributes( array( $taxonomy, $custom ) );
		$product->set_status( $status );
		return $product->save();
	}

	/**
	 * The global "Color" attribute (pa_color).
	 */
	private function attribute(): int {
		// WooCommerce caches the attribute taxonomies and their labels.
		delete_transient( 'wc_attribute_taxonomies' );
		\WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
		$id = wc_attribute_taxonomy_id_by_name( 'color' );
		if ( $id <= 0 ) {
			// Registered by an earlier test whose attribute row was rolled back.
			unregister_taxonomy( 'pa_color' );
			$created = wc_create_attribute(
				array(
					'name' => 'Color',
					'slug' => 'color',
				)
			);
			$this->assertIsInt( $created );
			$id = $created;
		}
		delete_transient( 'wc_attribute_taxonomies' );
		\WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
		// WooCommerce registers attribute taxonomies on init.
		if ( ! taxonomy_exists( 'pa_color' ) ) {
			register_taxonomy( 'pa_color', array( 'product' ), array( 'show_ui' => true ) );
		}
		return $id;
	}

	private function source(): ProductsSource {
		$source = $this->container_get( Registry::class )->get( 'products' );
		$this->assertInstanceOf( ProductsSource::class, $source );
		return $source;
	}
}
