<?php
/**
 * Installs SortCapy on the current site.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy;

use SortCapy\Db\Migrator;

/**
 * What a site needs before SortCapy can run on it: the capabilities, the
 * tables and the version option.
 *
 * The activation hook installs the site it runs on, or the first sites of a
 * network (see Multisite\Network). Any other site, a network one past the
 * first batch for instance, is installed by maybe_install() on its first
 * request: a site without any table yet gets its capabilities too.
 */
final class Installer {

	/**
	 * Builds the installer.
	 *
	 * @param Capabilities $capabilities Capabilities.
	 * @param Migrator     $migrator     Schema migrations.
	 */
	public function __construct(
		private Capabilities $capabilities,
		private Migrator $migrator,
	) {
	}

	/**
	 * Installs SortCapy on the current site. Idempotent.
	 */
	public function install(): void {
		$this->capabilities->grant_to_administrators();
		$this->capabilities->add_integration_role();
		$this->migrator->maybe_migrate();
		update_option( Plugin::VERSION_OPTION, SORTCAPY_VERSION, false );
	}

	/**
	 * Brings the schema up to date, and installs a site that never was (no
	 * table yet). One autoloaded option read when nothing is to do.
	 */
	public function maybe_install(): void {
		if ( $this->migrator->installed_version() >= Migrator::VERSION ) {
			return;
		}
		$fresh = 0 === $this->migrator->installed_version();
		if ( ! $this->migrator->maybe_migrate() ) {
			return;
		}
		// A schema change may come with a new capability or role
		// (classify_sortcapy and the integration role, schema 6): an update
		// gets them too.
		$this->capabilities->grant_to_administrators();
		$this->capabilities->add_integration_role();
		if ( $fresh ) {
			update_option( Plugin::VERSION_OPTION, SORTCAPY_VERSION, false );
		}
	}
}
