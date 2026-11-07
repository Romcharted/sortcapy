<?php
/**
 * Lot 10 E2E fixture: a Forminator form and a Ninja Forms form, each on its
 * own page. Run with `wp eval-file … create` (prints the IDs as JSON) or
 * `wp eval-file … delete <forminator id> <ninja forms id> <page> <page>`.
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

if ( 'delete' === ( $sortcapy_args[0] ?? '' ) ) {
	// A Forminator form is a forminator_forms post (Forminator_API::delete_form()
	// needs admin classes WP-CLI does not load).
	wp_delete_post( (int) ( $sortcapy_args[1] ?? 0 ), true );
	if ( function_exists( 'Ninja_Forms' ) ) {
		Ninja_Forms()->form( (int) ( $sortcapy_args[2] ?? 0 ) )->delete();
		WPN_Helper::delete_nf_cache( (int) ( $sortcapy_args[2] ?? 0 ) );
	}
	wp_delete_post( (int) ( $sortcapy_args[3] ?? 0 ), true );
	wp_delete_post( (int) ( $sortcapy_args[4] ?? 0 ), true );
	return;
}

// Forminator: Forminator adds its admin notification to every new form.
$sortcapy_field      = static fn ( string $id, string $type, string $label ): array => array(
	'wrapper_id' => 'wrapper-' . $id,
	'fields'     => array(
		array(
			'element_id'  => $id,
			'type'        => $type,
			'field_label' => $label,
			'cols'        => '12',
		),
	),
);
$sortcapy_forminator = Forminator_API::add_form(
	'Lot 10 Forminator',
	array(
		$sortcapy_field( 'name-1', 'name', 'Your name' ),
		$sortcapy_field( 'email-1', 'email', 'Email Address' ),
		$sortcapy_field( 'textarea-1', 'textarea', 'Message' ),
	),
	array( 'formName' => 'Lot 10 Forminator' )
);

// Ninja Forms: Store Submission, an e-mail to the site, a success message.
$sortcapy_nf = Ninja_Forms()->form()->get();
$sortcapy_nf->update_setting( 'title', 'Lot 10 Ninja Forms' );
$sortcapy_nf->save();
$sortcapy_nf_id = (int) $sortcapy_nf->get_id();
$sortcapy_order = 0;
foreach ( array(
	'name'    => array( 'textbox', 'Your name' ),
	'email'   => array( 'email', 'Email' ),
	'message' => array( 'textarea', 'Message' ),
	'submit'  => array( 'submit', 'Send' ),
) as $sortcapy_key => $sortcapy_definition ) {
	$sortcapy_nf_field = Ninja_Forms()->form( $sortcapy_nf_id )->field()->get();
	$sortcapy_nf_field->update_settings(
		array(
			'key'              => $sortcapy_key,
			'type'             => $sortcapy_definition[0],
			'label'            => $sortcapy_definition[1],
			'label_pos'        => 'above',
			'order'            => ++$sortcapy_order,
			'required'         => 0,
			'processing_label' => 'Processing',
			'container_class'  => '',
			'element_class'    => '',
			'placeholder'      => '',
			'default'          => '',
			'desc_text'        => '',
		)
	);
	$sortcapy_nf_field->save();
}
foreach ( array(
	array(
		'type'   => 'save',
		'label'  => 'Store Submission',
		'active' => 1,
	),
	array(
		'type'                => 'email',
		'label'               => 'Admin Email',
		'active'              => 1,
		'to'                  => '{wp:admin_email}',
		'email_subject'       => 'New message from Lot 10',
		'email_message'       => '{field:message}',
		'email_message_plain' => '{field:message}',
		'email_format'        => 'plain',
		'from_name'           => 'SortCapy E2E',
		'from_address'        => 'forms@example.org',
		'reply_to'            => '',
		'cc'                  => '',
		'bcc'                 => '',
	),
	array(
		'type'        => 'successmessage',
		'label'       => 'Success Message',
		'active'      => 1,
		'success_msg' => 'Thanks, your message was sent.',
	),
) as $sortcapy_action_settings ) {
	$sortcapy_action = Ninja_Forms()->form( $sortcapy_nf_id )->action()->get();
	$sortcapy_action->update_settings( $sortcapy_action_settings );
	$sortcapy_action->save();
}
WPN_Helper::delete_nf_cache( $sortcapy_nf_id );

$sortcapy_pages = array();
foreach ( array(
	'Lot 10 Forminator'  => '[forminator_form id="' . (int) $sortcapy_forminator . '"]',
	'Lot 10 Ninja Forms' => '[ninja_form id=' . $sortcapy_nf_id . ']',
) as $sortcapy_title => $sortcapy_content ) {
	$sortcapy_pages[] = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => $sortcapy_title,
			'post_content' => $sortcapy_content,
		)
	);
}

echo wp_json_encode(
	array(
		'forminator'      => (int) $sortcapy_forminator,
		'ninja_forms'     => $sortcapy_nf_id,
		'forminator_page' => (int) $sortcapy_pages[0],
		'ninja_page'      => (int) $sortcapy_pages[1],
	)
);
