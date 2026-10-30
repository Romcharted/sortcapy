<?php
/**
 * Admin menu.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Admin;

use SortCapy\Capabilities;

/**
 * Adds the SortCapy menu and renders the React mount point.
 */
final class Menu {

	public const SLUG = 'sortcapy';

	/**
	 * Hook suffix WordPress gives the top-level page.
	 */
	public const HOOK_SUFFIX = 'toplevel_page_sortcapy';

	/**
	 * Registers the top-level menu page.
	 */
	public function register(): void {
		add_menu_page(
			__( 'SortCapy', 'sortcapy' ),
			__( 'SortCapy', 'sortcapy' ),
			Capabilities::MANAGE,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-filter',
			80
		);
	}

	/**
	 * Prints the page shell. The `wp-header-end` marker makes WordPress place
	 * admin notices before the React root, so they keep wp-admin's styles.
	 */
	public function render(): void {
		?>
		<div class="wrap sortcapy-wrap">
			<hr class="wp-header-end" />
			<div id="sortcapy-root">
				<p class="sortcapy-loading"><?php esc_html_e( 'Loading SortCapy…', 'sortcapy' ); ?></p>
				<noscript><?php esc_html_e( 'SortCapy needs JavaScript to display this page.', 'sortcapy' ); ?></noscript>
			</div>
		</div>
		<?php
	}
}
