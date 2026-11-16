<?php
/**
 * E2E fixture of the WooCommerce Sources, run with `wp eval-file`:
 *
 * - `form` creates a Formidable form (with a site notification and a copy to
 *   the visitor) on its own page and prints {form, page};
 * - `paid-order <email> [note]` creates an order as the checkout does (with
 *   the customer's note, if given), pays it
 *   online and prints {order};
 * - `product <category id>` publishes a product with attributes as
 *   WooCommerce's own screens do and prints {product};
 * - `delete-form <form> <page>` removes the form and its page.
 *
 * No strict_types declaration: `wp eval-file` runs this file through
 * eval(), where a declare() statement is a fatal error.
 *
 * @package SortCapy
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) ) {
	exit;
}

$sortcapy_args = (array) ( $args ?? array() );
$sortcapy_task = (string) ( $sortcapy_args[0] ?? '' );

if ( 'form' === $sortcapy_task ) {
	$sortcapy_form   = (int) FrmForm::create(
		array(
			'name'        => 'Contact (E2E)',
			'description' => '',
			'form_key'    => 'sortcapy_e2e_' . wp_rand(),
			'status'      => 'published',
			'is_template' => 0,
		)
	);
	$sortcapy_fields = array();
	foreach ( array(
		'name'    => array( 'text', 'Your name' ),
		'email'   => array( 'email', 'Email' ),
		'message' => array( 'textarea', 'Message' ),
	) as $sortcapy_key => $sortcapy_field ) {
		$sortcapy_fields[ $sortcapy_key ] = (int) FrmField::create(
			array(
				'form_id'     => $sortcapy_form,
				'type'        => $sortcapy_field[0],
				'name'        => $sortcapy_field[1],
				'field_key'   => $sortcapy_key . $sortcapy_form,
				'field_order' => count( $sortcapy_fields ) + 1,
				'required'    => 0,
			)
		);
	}
	foreach ( array(
		array( '[admin_email]', 'New message from [sitename]' ),
		array( '[' . $sortcapy_fields['email'] . ']', 'We received your message' ),
	) as $sortcapy_action ) {
		wp_insert_post(
			array(
				'post_type'    => 'frm_form_actions',
				'post_excerpt' => 'email',
				'post_status'  => 'publish',
				'menu_order'   => $sortcapy_form,
				'post_title'   => 'Email',
				'post_content' => wp_slash(
					(string) wp_json_encode(
						array(
							'email_to'      => $sortcapy_action[0],
							'from'          => 'Forms <forms@example.org>',
							'email_subject' => $sortcapy_action[1],
							'email_message' => '[default-message]',
							'event'         => array( 'create' ),
						)
					)
				),
			)
		);
	}
	$sortcapy_page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Contact (Formidable)',
			'post_content' => '[formidable id=' . $sortcapy_form . ']',
		)
	);
	echo wp_json_encode(
		array(
			'form' => $sortcapy_form,
			'page' => $sortcapy_page,
		)
	);
	return;
}

if ( 'paid-order' === $sortcapy_task ) {
	$sortcapy_product = wc_get_product(
		(int) wc_get_products(
			array(
				'name'   => 'Gift card (E2E)',
				'limit'  => 1,
				'return' => 'ids',
			)
		)[0] ?? 0
	);
	if ( ! $sortcapy_product ) {
		$sortcapy_product = new WC_Product_Simple();
		$sortcapy_product->set_name( 'Gift card (E2E)' );
		$sortcapy_product->set_regular_price( '100' );
		// Virtual: the Store API checkout needs no shipping method.
		$sortcapy_product->set_virtual( true );
		$sortcapy_product->save();
	}
	$sortcapy_order = wc_create_order( array( 'created_via' => 'checkout' ) );
	$sortcapy_order->add_product( $sortcapy_product, 4 );
	$sortcapy_order->set_billing_first_name( 'Jeanne' );
	$sortcapy_order->set_billing_last_name( 'Martin' );
	$sortcapy_order->set_billing_email( (string) ( $sortcapy_args[1] ?? 'jeanne@mailinator.com' ) );
	$sortcapy_order->set_billing_address_1( '12 rue des Lilas' );
	$sortcapy_order->set_billing_city( 'Lyon' );
	$sortcapy_order->set_billing_postcode( '69001' );
	$sortcapy_order->set_billing_country( 'FR' );
	$sortcapy_order->set_shipping_first_name( 'Paul' );
	$sortcapy_order->set_shipping_address_1( '5 Allen Avenue' );
	$sortcapy_order->set_shipping_city( 'Lagos' );
	$sortcapy_order->set_shipping_country( 'NG' );
	$sortcapy_order->set_payment_method( 'stripe' );
	$sortcapy_order->set_payment_method_title( 'Credit card (Stripe)' );
	$sortcapy_order->set_customer_note( (string) ( $sortcapy_args[2] ?? '' ) );
	$sortcapy_order->calculate_totals();
	$sortcapy_order->save();
	do_action( 'woocommerce_checkout_order_processed', $sortcapy_order->get_id(), array(), $sortcapy_order );
	$sortcapy_order->payment_complete( 'e2e_' . $sortcapy_order->get_id() );
	echo wp_json_encode(
		array(
			'order'   => $sortcapy_order->get_id(),
			'product' => $sortcapy_product->get_id(),
			// Read now: the queued classification may run in a cron request
			// before the test reads the order again.
			'status'  => $sortcapy_order->get_status(),
		)
	);
	return;
}

if ( 'product' === $sortcapy_task ) {
	// The product categories the model chooses from (the mock picks the one
	// whose name is in the text).
	foreach ( array( 'Running', 'Bags', 'Gift cards' ) as $sortcapy_name ) {
		if ( ! term_exists( $sortcapy_name, 'product_cat' ) ) {
			wp_insert_term( $sortcapy_name, 'product_cat', array( 'description' => $sortcapy_name . ' of the shop.' ) );
		}
	}
	$sortcapy_custom = new WC_Product_Attribute();
	$sortcapy_custom->set_name( 'Material' );
	$sortcapy_custom->set_options( array( 'Mesh' ) );
	$sortcapy_custom->set_visible( true );
	$sortcapy_product = new WC_Product_Simple();
	$sortcapy_product->set_name( 'Trail runner 3' );
	$sortcapy_product->set_short_description( 'Light running shoes for trails.' );
	$sortcapy_product->set_regular_price( '89.90' );
	$sortcapy_product->set_attributes( array( $sortcapy_custom ) );
	$sortcapy_product->set_status( 'publish' );
	echo wp_json_encode( array( 'product' => $sortcapy_product->save() ) );
	return;
}

if ( 'delete-form' === $sortcapy_task ) {
	FrmForm::destroy( (int) ( $sortcapy_args[1] ?? 0 ) );
	wp_delete_post( (int) ( $sortcapy_args[2] ?? 0 ), true );
}
