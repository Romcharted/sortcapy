<?php
/**
 * WooCommerce products Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\WooCommerce;

use SortCapy\Sources\Field;
use SortCapy\Sources\Posts\TermsSource;
use SortCapy\Sources\Requirement;
use SortCapy\Sources\SourceSettings;
use WC_Product;
use WC_Product_Attribute;

/**
 * Files new WooCommerce products in product categories, tags or brands
 * (checked in WooCommerce 11.2.2). It works like the Posts Source, which it
 * shares TermsSource with: one list of terms or "Parent, then child", custom
 * fields, Suggest or Add, review and bulk.
 *
 * What differs:
 *
 * - The post type is always `product`; the taxonomies offered are the
 *   product's own ones shown in wp-admin, except the attribute taxonomies
 *   (`pa_*`: adding such a term does not add the attribute to the product)
 *   and the shipping classes. "Uncategorized" (`default_product_cat`) is
 *   never offered.
 * - The first publication is always classified DEFER_DELAY seconds later:
 *   WooCommerce saves the price, the attributes and the categories after
 *   `wp_insert_post_data` (on `save_post` in wp-admin through
 *   `woocommerce_process_product_meta`, after the insert in its REST API).
 * - The state gets the product type, the price and the attributes as
 *   `fields`, sharing the text length with the description.
 * - No "Hold for review": the shop's staff publishes products.
 */
final class ProductsSource extends TermsSource {

	/**
	 * Most attributes sent.
	 */
	public const MAX_ATTRIBUTES = 10;

	/**
	 * Taxonomies of products that are never offered.
	 */
	private const EXCLUDED_TAXONOMIES = array( 'product_type', 'product_visibility', 'product_shipping_class' );

	/**
	 * Identifier.
	 */
	public function id(): string {
		return 'products';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'WooCommerce products', 'sortcapy' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Files new products in your product categories, tags or brands, from their description, attributes and price: SortCapy suggests the best term, or adds it.', 'sortcapy' );
	}

	/**
	 * WooCommerce.
	 *
	 * @return list<Requirement>
	 */
	public function requires(): array {
		return array( new Requirement( 'class', 'WooCommerce', 'WooCommerce' ) );
	}

	/**
	 * Products.
	 *
	 * @param SourceSettings $settings Settings.
	 */
	public function post_type( SourceSettings $settings ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Always products.
		return 'product';
	}

	/**
	 * What the questions are about.
	 */
	protected function subject(): string {
		return 'product sold in an online store';
	}

	/**
	 * "Uncategorized".
	 *
	 * @return list<int>
	 */
	protected function default_terms(): array {
		return array( (int) get_option( 'default_product_cat' ) );
	}

	/**
	 * Always deferred: the product data is saved after the post.
	 *
	 * @param SourceSettings $settings Settings.
	 */
	protected function defers( SourceSettings $settings ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Always deferred.
		return true;
	}

	/**
	 * Defaults: disabled, products filed in product categories, suggestions
	 * only.
	 */
	public function default_settings(): SourceSettings {
		return new SourceSettings(
			false,
			SourceSettings::DEFAULT_AUTO_THRESHOLD,
			SourceSettings::DEFAULT_REVIEW_FLOOR,
			array(),
			array(
				'taxonomies'  => array( 'product_cat' ),
				'term_choice' => self::FLAT,
				'meta_fields' => array(),
				'mode'        => 'suggest',
			)
		);
	}

	/**
	 * Taxonomies, term choice, custom fields, mode and the text length.
	 *
	 * @return list<Field>
	 */
	public function settings_fields(): array {
		$taxonomies = array();
		foreach ( self::taxonomies() as $taxonomy ) {
			$taxonomies[] = array(
				'value' => $taxonomy->name,
				'label' => self::text( (string) $taxonomy->labels->name ) . ' (' . $taxonomy->name . ')',
			);
		}

		return array(
			new Field( 'taxonomies', Field::MULTISELECT, __( 'Taxonomies', 'sortcapy' ), __( 'Their terms are the options the model chooses from (the 19 most used). "Uncategorized" is never offered.', 'sortcapy' ), array( 'product_cat' ), $taxonomies ),
			self::term_choice_field(),
			new Field(
				'meta_fields',
				Field::MULTISELECT,
				__( 'Custom fields', 'sortcapy' ),
				__( 'Sent to the model with the title, the description, the product type, the price and the attributes, within the maximum text length. Nothing is sent unless you check it, and fields that look personal are not offered.', 'sortcapy' ),
				array(),
				$this->fields->choices( array( 'product' ) ),
				null,
				0
			),
			self::mode_field(),
			Field::text_length( self::TEXT_MAX ),
		);
	}

	/**
	 * Taxonomies of products that can be chosen.
	 *
	 * @return list<\WP_Taxonomy>
	 */
	private static function taxonomies(): array {
		$taxonomies = array();
		foreach ( get_object_taxonomies( 'product', 'objects' ) as $taxonomy ) {
			if ( $taxonomy->show_ui && ! str_starts_with( $taxonomy->name, 'pa_' ) && ! in_array( $taxonomy->name, self::EXCLUDED_TAXONOMIES, true ) ) {
				$taxonomies[] = $taxonomy;
			}
		}
		return $taxonomies;
	}

	/**
	 * The product type, the price and the attributes.
	 *
	 * @param int $post_id Product identifier.
	 * @return array<string, string>
	 */
	protected function extra_fields( int $post_id ): array {
		$product = $post_id > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
		if ( ! $product instanceof WC_Product ) {
			return array();
		}

		$types  = function_exists( 'wc_get_product_types' ) ? wc_get_product_types() : array();
		$type   = $product->get_type();
		$fields = array( 'Product type' => self::text( (string) ( $types[ $type ] ?? $type ) ) );

		$price = (string) $product->get_price();
		if ( '' !== $price ) {
			$fields['Price'] = $price . ' ' . get_woocommerce_currency();
		}

		foreach ( array_slice( $product->get_attributes(), 0, self::MAX_ATTRIBUTES ) as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute ) {
				continue;
			}
			$values = $attribute->is_taxonomy()
				? array_map( static fn ( $term ): string => $term instanceof \WP_Term ? $term->name : '', $attribute->get_terms() ?? array() )
				: array_map( 'strval', $attribute->get_options() );
			$value  = self::text( implode( ', ', array_filter( $values ) ) );
			if ( '' !== $value ) {
				$fields[ self::text( wc_attribute_label( $attribute->get_name(), $product ) ) ] = $value;
			}
		}
		return $fields;
	}
}
