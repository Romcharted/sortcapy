<?php
/**
 * Deletes the guestbook entries when the plugin is deleted.
 *
 * SortCapy keeps or deletes its own decisions about them with its own
 * uninstall choice: a Source plugin removes only its own data.
 *
 * @package ExampleSourceForSortCapy
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

do {
	$example_source_for_sortcapy_ids = get_posts(
		array(
			'post_type'      => 'example_guestbook',
			'post_status'    => 'any',
			'posts_per_page' => 100,
			'fields'         => 'ids',
		)
	);
	foreach ( $example_source_for_sortcapy_ids as $example_source_for_sortcapy_id ) {
		wp_delete_post( (int) $example_source_for_sortcapy_id, true );
	}
} while ( array() !== $example_source_for_sortcapy_ids );
