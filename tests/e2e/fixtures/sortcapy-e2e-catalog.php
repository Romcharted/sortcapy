<?php
/**
 * Plugin Name: SortCapy E2E catalog
 * Description: Test environment only (mapped by .wp-env.test.json). The sortcapy_e2e_catalog cookie adds three entries to SortCapy > Catalog through the public sortcapy/catalog/entries filter: the example Source plugin (installed, inactive), a fictional plugin that is not installed and one that needs a newer Source API. With the value "readonly", plugin installation is also turned off as DISALLOW_FILE_MODS would.
 * License: GPL-2.0-or-later
 *
 * @package SortCapy
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only test switch, compared with fixed values.
$sortcapy_e2e_catalog = isset( $_COOKIE['sortcapy_e2e_catalog'] ) ? sanitize_key( wp_unslash( $_COOKIE['sortcapy_e2e_catalog'] ) ) : '';

if ( '' !== $sortcapy_e2e_catalog ) {
	add_filter(
		'sortcapy/catalog/entries',
		static fn ( $entries ): array => array_merge(
			is_array( $entries ) ? $entries : array(),
			array(
				array(
					'slug'        => 'example-source-for-sortcapy',
					'name'        => 'Example Source for SortCapy',
					'description' => 'A small guestbook whose entries SortCapy sorts: the reference to copy when you write a Source.',
					'author'      => 'Romain Sonnet',
					'sources'     => array( 'example_guestbook' ),
					'tags'        => array( 'guestbook', 'example' ),
				),
				array(
					'slug'            => 'acme-forms-for-sortcapy',
					'name'            => 'Acme Forms for SortCapy (test entry)',
					'description'     => 'A fictional plugin of the test catalog: sorts the entries of the fictional Acme Forms.',
					'author'          => 'Acme',
					'sources'         => array( 'acme_forms' ),
					'integrates_with' => array(
						array(
							'name' => 'Acme Forms',
							'slug' => 'acme-forms',
						),
					),
					'tags'            => array( 'forms', 'contact-form' ),
				),
				array(
					'slug'        => 'future-reviews-for-sortcapy',
					'name'        => 'Future Reviews for SortCapy (test entry)',
					'description' => 'A fictional plugin of the test catalog that needs a Source API this site does not have yet.',
					'author'      => 'Acme',
					'min_api'     => '9.0',
					'tags'        => array( 'reviews' ),
				),
			)
		)
	);
}

if ( 'readonly' === $sortcapy_e2e_catalog ) {
	add_filter( 'file_mod_allowed', '__return_false' );
}
