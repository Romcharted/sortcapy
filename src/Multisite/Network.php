<?php
/**
 * WordPress Multisite: network activation, new and deleted sites.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Multisite;

use SortCapy\Db\Schema;
use SortCapy\Installer;
use WP_Site;

/**
 * Everything SortCapy stores lives in the tables and options of each site
 * ($wpdb->prefix, get_option()): a network only needs each site installed,
 * and its tables dropped with it.
 *
 * - Network activation installs the first BATCH sites at once; the others
 *   install themselves on their first request (Installer::maybe_install()),
 *   so that activating on a large network never times out.
 * - A site created while SortCapy is network-active is installed at once.
 * - A deleted site loses its SortCapy tables with its own.
 * - Network deactivation cancels the background work of the first BATCH
 *   sites; on the others, the actions left run no callback.
 */
final class Network {

	/**
	 * Sites handled in the activation request.
	 */
	public const BATCH = 100;

	/**
	 * Builds the network helper.
	 *
	 * @param Installer $installer Site installer.
	 */
	public function __construct( private Installer $installer ) {
	}

	/**
	 * Whether SortCapy is active on the whole network.
	 */
	public static function is_network_active(): bool {
		if ( ! is_multisite() ) {
			return false;
		}
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once wp_normalize_path( ABSPATH . 'wp-admin/includes/plugin.php' );
		}
		return is_plugin_active_for_network( plugin_basename( SORTCAPY_FILE ) );
	}

	/**
	 * Runs a callback on each of the first BATCH sites of the network.
	 *
	 * @param callable(): void $callback Work to do on the current site.
	 * @return int Number of sites handled.
	 */
	public function each_site( callable $callback ): int {
		$ids   = get_sites(
			array(
				'fields'     => 'ids',
				'number'     => self::BATCH,
				'network_id' => get_current_network_id(),
				'orderby'    => 'id',
			)
		);
		$count = 0;
		foreach ( $ids as $id ) {
			switch_to_blog( (int) $id );
			try {
				$callback();
			} finally {
				restore_current_blog();
			}
			++$count;
		}
		return $count;
	}

	/**
	 * Network activation: installs the first sites.
	 */
	public function activate(): int {
		return $this->each_site( fn () => $this->installer->install() );
	}

	/**
	 * A new site, while SortCapy is network-active: installs it.
	 *
	 * @param mixed $site The new site (wp_initialize_site).
	 */
	public function on_initialize_site( $site ): void {
		if ( ! $site instanceof WP_Site || ! self::is_network_active() ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		try {
			$this->installer->install();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * A deleted site: its SortCapy tables go with it.
	 *
	 * @param mixed $tables  Tables core drops (wpmu_drop_tables).
	 * @param mixed $site_id Site identifier.
	 * @return mixed
	 */
	public function drop_tables( $tables, $site_id = 0 ) {
		if ( ! is_array( $tables ) ) {
			return $tables;
		}
		global $wpdb;
		$prefix = $wpdb->get_blog_prefix( (int) $site_id );
		foreach ( Schema::TABLES as $table ) {
			$tables[] = $prefix . $table;
		}
		return array_values( array_unique( $tables ) );
	}
}
