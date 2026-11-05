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
 * Adds the SortCapy menu and renders the React mount point of each screen.
 */
final class Menu {

	public const SLUG = 'sortcapy';

	public const SETTINGS_SLUG = 'sortcapy-settings';

	public const SOURCES_SLUG = 'sortcapy-sources';

	/**
	 * Hook suffix WordPress gives the top-level page.
	 */
	public const HOOK_SUFFIX = 'toplevel_page_sortcapy';

	/**
	 * Hook suffixes returned by WordPress, keyed by screen name. The settings
	 * suffix depends on the translated menu title, so it is read from
	 * add_submenu_page() rather than hard-coded.
	 *
	 * @var array<string, string>
	 */
	private array $hook_suffixes = array();

	/**
	 * Registers the top-level page and its sub-pages.
	 */
	public function register(): void {
		$home = add_menu_page(
			__( 'SortCapy', 'sortcapy' ),
			__( 'SortCapy', 'sortcapy' ),
			Capabilities::MANAGE,
			self::SLUG,
			fn () => $this->render( 'home' ),
			'dashicons-filter',
			80
		);

		// Renames the automatic first sub-item, which repeats "SortCapy". No
		// callback: the top-level page already renders it, and a second one
		// would print the page twice.
		add_submenu_page(
			self::SLUG,
			__( 'SortCapy', 'sortcapy' ),
			__( 'Dashboard', 'sortcapy' ),
			Capabilities::MANAGE,
			self::SLUG
		);

		$sources = add_submenu_page(
			self::SLUG,
			__( 'SortCapy sources', 'sortcapy' ),
			__( 'Sources', 'sortcapy' ),
			Capabilities::MANAGE,
			self::SOURCES_SLUG,
			fn () => $this->render( 'sources' )
		);

		$settings = add_submenu_page(
			self::SLUG,
			__( 'SortCapy settings', 'sortcapy' ),
			__( 'Settings', 'sortcapy' ),
			Capabilities::MANAGE,
			self::SETTINGS_SLUG,
			fn () => $this->render( 'settings' )
		);

		$this->hook_suffixes = array_filter(
			array(
				'home'     => is_string( $home ) ? $home : self::HOOK_SUFFIX,
				'sources'  => is_string( $sources ) ? $sources : '',
				'settings' => is_string( $settings ) ? $settings : '',
			)
		);
	}

	/**
	 * Whether a hook suffix (or screen id) belongs to a SortCapy screen.
	 *
	 * @param string $hook_suffix Hook suffix.
	 */
	public function is_sortcapy_screen( string $hook_suffix ): bool {
		return '' !== $hook_suffix && in_array( $hook_suffix, $this->hook_suffixes, true );
	}

	/**
	 * Whether a hook suffix (or screen id) is the settings screen.
	 *
	 * @param string $hook_suffix Hook suffix.
	 */
	public function is_settings_screen( string $hook_suffix ): bool {
		return isset( $this->hook_suffixes['settings'] ) && $hook_suffix === $this->hook_suffixes['settings'];
	}

	/**
	 * Prints the page shell. The `wp-header-end` marker makes WordPress place
	 * admin notices before the React root, so they keep wp-admin's styles.
	 *
	 * @param string $screen Screen rendered by the React app.
	 */
	public function render( string $screen ): void {
		?>
		<div class="wrap sortcapy-wrap">
			<hr class="wp-header-end" />
			<div id="sortcapy-root" data-screen="<?php echo esc_attr( $screen ); ?>">
				<p class="sortcapy-loading"><?php esc_html_e( 'Loading SortCapy…', 'sortcapy' ); ?></p>
				<noscript><?php esc_html_e( 'SortCapy needs JavaScript to display this page.', 'sortcapy' ); ?></noscript>
			</div>
		</div>
		<?php
	}
}
