<?php
/**
 * Admin menu.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Admin;

use SortCapy\Capabilities;
use SortCapy\Db\DecisionRepository;
use SortCapy\Export\LabelledExport;
use SortCapy\Jev\ProviderId;
use SortCapy\Providers\WpAiClientProvider;
use SortCapy\Settings\Settings;

/**
 * Adds the SortCapy menu and renders the React mount point of each screen.
 *
 * Overview (statistics), To review and Accuracy need review_sortcapy;
 * Integrations, its Catalog, Existing content and Settings need
 * manage_sortcapy. The slugs keep the first names of the pages, so saved
 * links still work. A user with neither sees no menu, and
 * WordPress refuses the pages ("Sorry, you are not allowed to access this
 * page").
 */
final class Menu {

	public const SLUG = 'sortcapy';

	public const REVIEW_SLUG = 'sortcapy-review';

	public const SETTINGS_SLUG = 'sortcapy-settings';

	public const SOURCES_SLUG = 'sortcapy-sources';

	public const CATALOG_SLUG = 'sortcapy-catalog';

	public const BULK_SLUG = 'sortcapy-bulk';

	public const QUALITY_SLUG = 'sortcapy-quality';

	/**
	 * Slug of the read-only page of the Network Admin (multisite).
	 */
	public const NETWORK_SLUG = 'sortcapy-network';

	/**
	 * Menu icon: Capy's head above two waves, a one-colour 20 x 20 SVG that
	 * WordPress recolours itself (it rewrites every fill). Built from
	 * assets/brand/menu-icon.svg by `npm run brand:export`; a unit test keeps
	 * the two in step.
	 */
	public const ICON = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyMCAyMCI+PHRpdGxlPlNvcnRDYXB5PC90aXRsZT48cGF0aCBmaWxsPSJibGFjayIgdHJhbnNmb3JtPSJ0cmFuc2xhdGUoLTEuNyAtMi42KSBzY2FsZSgxLjE3KSIgZD0iTTIgMTJ2LTJjMC0zLjUgMi40LTUuNSA1LjUtNS43IDEuNS0uMSAyLjUuNSAzLjUgMSAuNy40IDEuNC42IDIuMi42SDE2YzEuNCAwIDIuNCAxLjEgMi40IDIuNVYxMmMtMS40LjgtMi44LjgtNC4xIDBzLTIuOC0uOC00LjEgMC0yLjguOC00LjEgMC0yLjgtLjgtNC4xIDB6TTkuMSA4LjJINi41YTEuMyAxLjMgMCAwIDAgMi42IDB6TTEuOSA0LjlhMiAyIDAgMSAxIDQgMCAyIDIgMCAxIDEtNCAweiIvPjxwYXRoIGZpbGw9ImJsYWNrIiBkPSJNMSAxNC4yYzEuNS0uOSAzLS45IDQuNSAwczMgLjkgNC41IDAgMy0uOSA0LjUgMCAzIC45IDQuNSAwdjEuNmMtMS41LjktMyAuOS00LjUgMHMtMy0uOS00LjUgMC0zIC45LTQuNSAwLTMtLjktNC41IDB6TTMgMTcuNmMxLjE3LS43NSAyLjMzLS43NSAzLjUgMHMyLjMzLjc1IDMuNSAwIDIuMzMtLjc1IDMuNSAwIDIuMzMuNzUgMy41IDB2MS41Yy0xLjE3Ljc1LTIuMzMuNzUtMy41IDBzLTIuMzMtLjc1LTMuNSAwLTIuMzMuNzUtMy41IDAtMi4zMy0uNzUtMy41IDB6Ii8+PC9zdmc+Cg==';

	/**
	 * Hook suffix WordPress gives the top-level page.
	 */
	public const HOOK_SUFFIX = 'toplevel_page_sortcapy';

	/**
	 * Hook suffixes returned by WordPress, keyed by screen name. Sub-page
	 * suffixes depend on the translated menu title, so they are read from
	 * add_submenu_page() rather than hard-coded.
	 *
	 * @var array<string, string>
	 */
	private array $hook_suffixes = array();

	/**
	 * Builds the menu.
	 *
	 * @param Settings           $settings   Settings (demo mode, given to the app).
	 * @param Onboarding         $onboarding Setup assistant state.
	 * @param WpAiClientProvider $connector  The WordPress AI connector (who bills its requests).
	 * @param DecisionRepository $decisions  Items waiting for a person.
	 */
	public function __construct( private Settings $settings, private Onboarding $onboarding, private WpAiClientProvider $connector, private DecisionRepository $decisions ) {
	}

	/**
	 * Registers the top-level page and its sub-pages.
	 */
	public function register(): void {
		$home = add_menu_page(
			self::page_title( __( 'Overview', 'sortcapy' ) ),
			__( 'SortCapy', 'sortcapy' ),
			Capabilities::REVIEW,
			self::SLUG,
			fn () => $this->render( 'home' ),
			self::ICON,
			80
		);

		// Renames the automatic first sub-item, which repeats "SortCapy". No
		// callback: the top-level page already renders it, and a second one
		// would print the page twice.
		add_submenu_page(
			self::SLUG,
			self::page_title( __( 'Overview', 'sortcapy' ) ),
			__( 'Overview', 'sortcapy' ),
			Capabilities::REVIEW,
			self::SLUG
		);

		$review = add_submenu_page(
			self::SLUG,
			self::page_title( __( 'To review', 'sortcapy' ) ),
			__( 'To review', 'sortcapy' ) . $this->review_badge(),
			Capabilities::REVIEW,
			self::REVIEW_SLUG,
			fn () => $this->render( 'review' )
		);

		$sources = add_submenu_page(
			self::SLUG,
			self::page_title( __( 'Integrations', 'sortcapy' ) ),
			__( 'Integrations', 'sortcapy' ),
			Capabilities::MANAGE,
			self::SOURCES_SLUG,
			fn () => $this->render( 'sources' )
		);

		// Source plugins of other developers, from wordpress.org: opened from
		// Integrations, so it has no menu item (hide_catalog()). Viewing needs
		// manage_sortcapy; installing is core's install_plugins.
		$catalog = add_submenu_page(
			self::SLUG,
			self::page_title( __( 'Catalog', 'sortcapy' ) ),
			__( 'Catalog', 'sortcapy' ),
			Capabilities::MANAGE,
			self::CATALOG_SLUG,
			fn () => $this->render( 'catalog' )
		);

		$bulk = add_submenu_page(
			self::SLUG,
			self::page_title( __( 'Existing content', 'sortcapy' ) ),
			__( 'Existing content', 'sortcapy' ),
			Capabilities::MANAGE,
			self::BULK_SLUG,
			fn () => $this->render( 'bulk' )
		);

		$quality = add_submenu_page(
			self::SLUG,
			self::page_title( __( 'Accuracy', 'sortcapy' ) ),
			__( 'Accuracy', 'sortcapy' ),
			Capabilities::REVIEW,
			self::QUALITY_SLUG,
			fn () => $this->render( 'quality' )
		);

		$settings = add_submenu_page(
			self::SLUG,
			self::page_title( __( 'Settings', 'sortcapy' ) ),
			__( 'Settings', 'sortcapy' ),
			Capabilities::MANAGE,
			self::SETTINGS_SLUG,
			fn () => $this->render( 'settings' )
		);

		add_action( 'admin_head', array( $this, 'hide_catalog' ) );
		add_filter( 'submenu_file', array( $this, 'highlight_integrations' ) );

		$this->hook_suffixes = array_filter(
			array(
				'home'     => is_string( $home ) ? $home : self::HOOK_SUFFIX,
				'review'   => is_string( $review ) ? $review : '',
				'quality'  => is_string( $quality ) ? $quality : '',
				'sources'  => is_string( $sources ) ? $sources : '',
				'catalog'  => is_string( $catalog ) ? $catalog : '',
				'bulk'     => is_string( $bulk ) ? $bulk : '',
				'settings' => is_string( $settings ) ? $settings : '',
			)
		);
	}

	/**
	 * Title of a page in the browser tab.
	 *
	 * @param string $name Name of the page, as in the menu.
	 */
	private static function page_title( string $name ): string {
		/* translators: %s: name of a SortCapy page, such as Settings. */
		return sprintf( __( '%s - SortCapy', 'sortcapy' ), $name );
	}

	/**
	 * The number of items waiting for a person, as WordPress shows it next to
	 * Comments. Empty when nothing waits, and in demo mode, where the page
	 * shows sample items. The app keeps the number current (lib/menuBadge.ts).
	 */
	private function review_badge(): string {
		$count = ! $this->settings->demo() && current_user_can( Capabilities::REVIEW ) ? $this->decisions->queue_size() : 0;
		if ( 0 === $count ) {
			return '';
		}
		return sprintf( ' <span class="awaiting-mod sortcapy-review-count"><span aria-hidden="true">%1$s</span><span class="screen-reader-text">%2$s</span></span>', esc_html( number_format_i18n( $count ) ), esc_html( self::review_text( $count ) ) );
	}

	/**
	 * What the number next to "To review" means, for screen readers.
	 *
	 * @param int $count Items waiting.
	 */
	private static function review_text( int $count ): string {
		/* translators: %s: number of items. */
		return sprintf( _n( '%s item to review', '%s items to review', $count, 'sortcapy' ), number_format_i18n( $count ) );
	}

	/**
	 * Takes the Catalog out of the menu once WordPress has checked who may
	 * open it: its address keeps working.
	 */
	public function hide_catalog(): void {
		remove_submenu_page( self::SLUG, self::CATALOG_SLUG );
	}

	/**
	 * Marks Integrations as the current item while the Catalog is open.
	 *
	 * @param mixed $file Current sub-menu item.
	 */
	public function highlight_integrations( mixed $file ): mixed {
		global $plugin_page;
		return self::CATALOG_SLUG === $plugin_page ? self::SOURCES_SLUG : $file;
	}

	/**
	 * Who bills the requests while the WordPress AI connector is in use (its
	 * provider's name), '' with a SortCapy key: the app then shows "Billed
	 * by OpenAI" instead of a cost it does not know.
	 */
	private function billed_by(): string {
		if ( ProviderId::WpAiClient !== $this->settings->provider() ) {
			return '';
		}
		$names = $this->connector->providers();
		return array() === $names ? WpAiClientProvider::LABEL : implode( ', ', $names );
	}

	/**
	 * Network Admin > SortCapy: a read-only overview of the sites, for super
	 * admins (multisite only).
	 */
	public function register_network(): void {
		$network = add_menu_page(
			self::page_title( __( 'Network', 'sortcapy' ) ),
			__( 'SortCapy', 'sortcapy' ),
			'manage_network_options',
			self::NETWORK_SLUG,
			fn () => $this->render_network(),
			self::ICON,
			80
		);
		if ( is_string( $network ) && '' !== $network ) {
			$this->hook_suffixes['network'] = $network;
		}
	}

	/**
	 * Prints the shell of the network page: no site setting applies there.
	 */
	public function render_network(): void {
		?>
		<div class="wrap sortcapy-wrap">
			<hr class="wp-header-end" />
			<div id="sortcapy-root" data-screen="network" data-can-manage="0" data-demo="0" data-onboarding="0" data-week-start="<?php echo esc_attr( (string) get_option( 'start_of_week', 1 ) ); ?>">
				<p class="sortcapy-loading"><?php esc_html_e( 'Loading SortCapy…', 'sortcapy' ); ?></p>
				<noscript><?php esc_html_e( 'SortCapy needs JavaScript to display this page.', 'sortcapy' ); ?></noscript>
			</div>
		</div>
		<?php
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
	 * `data-can-manage` only decides what the app offers (links to Settings,
	 * system status); the REST routes check the capabilities themselves. The
	 * Accuracy screen also gets the export link (admin-post.php, with its
	 * nonce) for users who manage SortCapy.
	 *
	 * @param string $screen Screen rendered by the React app.
	 */
	public function render( string $screen ): void {
		?>
		<div class="wrap sortcapy-wrap">
			<hr class="wp-header-end" />
			<div id="sortcapy-root" data-screen="<?php echo esc_attr( $screen ); ?>" data-week-start="<?php echo esc_attr( (string) get_option( 'start_of_week', 1 ) ); ?>" data-can-manage="<?php echo current_user_can( Capabilities::MANAGE ) ? '1' : '0'; ?>" data-demo="<?php echo $this->settings->demo() ? '1' : '0'; ?>" data-onboarding="<?php echo $this->onboarding->needed() && current_user_can( Capabilities::MANAGE ) ? '1' : '0'; ?>"<?php echo 'quality' === $screen && current_user_can( Capabilities::MANAGE ) ? ' data-export-url="' . esc_url( LabelledExport::url() ) . '"' : ''; ?> data-billed-by="<?php echo esc_attr( $this->billed_by() ); ?>">
				<p class="sortcapy-loading"><?php esc_html_e( 'Loading SortCapy…', 'sortcapy' ); ?></p>
				<noscript><?php esc_html_e( 'SortCapy needs JavaScript to display this page.', 'sortcapy' ); ?></noscript>
			</div>
		</div>
		<?php
	}
}
