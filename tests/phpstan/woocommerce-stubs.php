<?php
/**
 * PHPStan stubs: the parts of WooCommerce 11.2.2 the products and orders
 * Sources use, copied from their signatures.
 *
 * Never loaded at runtime (phpstan.neon.dist scanFiles).
 *
 * @package SortCapy
 */

// phpcs:disable -- Third-party signatures, as declared by WooCommerce.

namespace Automattic\WooCommerce\Utilities {
	class OrderUtil {
		/** @return bool */
		public static function custom_orders_table_usage_is_enabled() {}
	}
}

namespace {
	class WooCommerce {}

	class WC_DateTime extends DateTime {
		/** @return string */
		public function date_i18n( $format = 'Y-m-d' ) {}
	}

	class WC_Geolocation {
		/** @return array{country: string, state: string, city: string, postcode: string} */
		public static function geolocate_ip( $ip_address = '', $fallback = false, $api_fallback = true ) {}
	}

	abstract class WC_Data {
		/** @return int */
		public function get_id() {}
		/** @return mixed */
		public function get_meta( $key = '', $single = true, $context = 'view' ) {}
		/** @return void */
		public function update_meta_data( $key, $value, $meta_id = 0 ) {}
		/** @return void */
		public function delete_meta_data( $key ) {}
		/** @return void */
		public function add_meta_data( $key, $value, $unique = false ) {}
		/** @return void */
		public function save_meta_data() {}
		/** @return int */
		public function save() {}
	}

	class WC_Product_Attribute {
		/** @return bool */
		public function is_taxonomy() {}
		/** @return list<WP_Term>|null */
		public function get_terms() {}
		/** @return list<int|string> */
		public function get_options() {}
		/** @return string */
		public function get_name() {}
	}

	class WC_Product extends WC_Data {
		/** @return string */
		public function get_type() {}
		/** @return string */
		public function get_price( $context = 'view' ) {}
		/** @return array<string, WC_Product_Attribute|string> */
		public function get_attributes( $context = 'view' ) {}
		/** @return int */
		public function get_parent_id( $context = 'view' ) {}
	}

	class WC_Order_Item extends WC_Data {
		/** @return string */
		public function get_name( $context = 'view' ) {}
		/** @return int|float */
		public function get_quantity() {}
	}

	class WC_Order_Item_Product extends WC_Order_Item {
		/** @return WC_Product|false|null */
		public function get_product() {}
	}

	abstract class WC_Abstract_Order extends WC_Data {
		/** @return string */
		public function get_currency( $context = 'view' ) {}
		/** @return string */
		public function get_total( $context = 'view' ) {}
		/** @return float */
		public function get_subtotal() {}
		/** @return string */
		public function get_discount_total( $context = 'view' ) {}
		/** @return WC_DateTime|null */
		public function get_date_created( $context = 'view' ) {}
		/** @return array<int, WC_Order_Item> */
		public function get_items( $types = 'line_item' ) {}
		/** @return int */
		public function get_item_count( $item_type = '' ) {}
		/** @return list<string> */
		public function get_coupon_codes() {}
		/** @return string */
		public function get_status( $context = 'view' ) {}
		/** @return bool */
		public function has_status( $status ) {}
		/** @return string */
		public function get_created_via( $context = 'view' ) {}
	}

	class WC_Order extends WC_Abstract_Order {
		/** @return string */
		public function get_billing_country( $context = 'view' ) {}
		/** @return string */
		public function get_shipping_country( $context = 'view' ) {}
		/** @return string */
		public function get_billing_email( $context = 'view' ) {}
		/** @return string */
		public function get_billing_company( $context = 'view' ) {}
		/** @return bool */
		public function has_shipping_address() {}
		/** @return string */
		public function get_payment_method( $context = 'view' ) {}
		/** @return string */
		public function get_payment_method_title( $context = 'view' ) {}
		/** @return string */
		public function get_shipping_method() {}
		/** @return string */
		public function get_customer_ip_address( $context = 'view' ) {}
		/** @return string */
		public function get_customer_note( $context = 'view' ) {}
		/** @return int */
		public function get_customer_id( $context = 'view' ) {}
		/** @return bool */
		public function is_paid() {}
		/** @return bool */
		public function update_status( $new_status, $note = '', $manual = false ) {}
		/** @return int */
		public function add_order_note( $note, $is_customer_note = 0, $added_by_user = false ) {}
		/** @return string */
		public function get_order_number() {}
		/** @return string */
		public function get_edit_order_url() {}
	}

	/** @return WC_Order|WC_Abstract_Order|false */
	function wc_get_order( $the_order = false ) {}
	/** @return array<int, int|WC_Order> */
	function wc_get_orders( $args ) {}
	/** @return WC_Product|null|false */
	function wc_get_product( $the_product = false, $deprecated = array() ) {}
	/** @return array<string, string> */
	function wc_get_product_types() {}
	/** @return string */
	function get_woocommerce_currency() {}
	/** @return string */
	function wc_attribute_label( $name, $product = '' ) {}
	/** @return list<string> */
	function wc_get_is_paid_statuses() {}
	/** @return string */
	function wc_get_order_status_name( $status ) {}
	/** @return string */
	function wc_price( $price, $args = array() ) {}
	/** @return array{country: string, state: string, postcode: string, city: string} */
	function wc_get_base_location() {}
}
