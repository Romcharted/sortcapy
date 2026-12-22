<?php
/**
 * Integration test bootstrap: loads the WordPress test suite shipped by wp-env
 * (WP_TESTS_DIR) through yoast/wp-test-utils, with SortCapy loaded as a
 * must-use plugin so that every test starts from a known state.
 *
 * Run with `npm run test:integration` (inside the wp-env test environment).
 *
 * @package SortCapy
 */

declare(strict_types=1);

use Yoast\WPTestUtils\WPIntegration;

$sortcapy_root = dirname( __DIR__, 2 );

require_once $sortcapy_root . '/vendor/yoast/wp-test-utils/src/WPIntegration/bootstrap-functions.php';

$sortcapy_tests_dir = WPIntegration\get_path_to_wp_test_dir();
if ( false === $sortcapy_tests_dir ) {
	echo 'WP_TESTS_DIR is not set: run the integration tests with `npm run test:integration`.' . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output.
	exit( 1 );
}

require_once $sortcapy_tests_dir . 'includes/functions.php';

// WooCommerce, when the test site has it (wp-env installs it), so that the
// product reviews Source is tested against the real WC_Comments hooks.
$sortcapy_woocommerce = getenv( 'SORTCAPY_TESTS_WITHOUT_WOOCOMMERCE' ) ? '' : dirname( $sortcapy_root ) . '/woocommerce/woocommerce.php';

// The form plugins (Formidable Forms too) and Advanced Custom Fields that wp-env installs at pinned
// versions (.wp-env.test.json), so that the form Sources and the custom
// fields of the Posts Source are tested against the real plugins.
$sortcapy_form_plugins = array(
	'contact-form-7/wp-contact-form-7.php',
	'flamingo/flamingo.php',
	'wpforms-lite/wpforms.php',
	'fluentform/fluentform.php',
	'forminator/forminator.php',
	'ninja-forms/ninja-forms.php',
	'advanced-custom-fields/acf.php',
	'formidable/formidable.php',
	// The community Sources.
	'bbpress/bbpress.php',
	'buddypress/bp-loader.php',
);

// BuddyPress reads its components from an option the test site does not
// have: the ones wp-env turns on (tools/wp-env/after-start.php).
tests_add_filter(
	'pre_option_bp-active-components',
	static fn (): array => array_fill_keys( array( 'members', 'xprofile', 'settings', 'activity', 'notifications', 'groups' ), '1' )
);

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $sortcapy_root, $sortcapy_woocommerce, $sortcapy_form_plugins ): void {
		if ( '' !== $sortcapy_woocommerce && is_readable( $sortcapy_woocommerce ) ) {
			require $sortcapy_woocommerce;
		}
		foreach ( $sortcapy_form_plugins as $sortcapy_form_plugin ) {
			$sortcapy_form_file = dirname( $sortcapy_root ) . '/' . $sortcapy_form_plugin;
			if ( is_readable( $sortcapy_form_file ) ) {
				require $sortcapy_form_file;
			}
		}
		require $sortcapy_root . '/sortcapy.php';
	}
);

tests_add_filter(
	'setup_theme',
	static function (): void {
		if ( class_exists( 'WC_Install' ) ) {
			WC_Install::install();
			// The HPOS order tables, created here rather than by the first
			// test that switches the order storage: creating a table there
			// would commit that test's transaction and leave its rows behind.
			$sortcapy_sync = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class );
			if ( ! $sortcapy_sync->check_orders_table_exists() ) {
				$sortcapy_sync->create_database_tables();
			}
		}
		// Fluent Forms creates its tables on activation, which the test
		// site (wptests_ tables) never runs.
		if ( class_exists( '\FluentForm\Database\DBMigrator' ) ) {
			\FluentForm\Database\DBMigrator::run();
		}
		if ( class_exists( 'Forminator_Database_Tables' ) ) {
			Forminator_Database_Tables::install_database_tables();
		}
		if ( class_exists( 'FrmMigrate' ) ) {
			// On a fresh database Formidable imports its sample form, which
			// would define WP_IMPORTING as true for the whole run: Formidable
			// and bbPress then send no e-mail.
			if ( ! defined( 'WP_IMPORTING' ) ) {
				define( 'WP_IMPORTING', false );
			}
			( new FrmMigrate() )->upgrade();
		}
		if ( class_exists( 'NF_Database_Migrations' ) ) {
			( new NF_Database_Migrations() )->migrate();
		}
	}
);

// BuddyPress' tables (activity, signups, groups, opt-outs…), which its
// updater would create on the first wp-admin page. Their names are set on
// bp_init (bp_setup_globals): after init.
tests_add_filter(
	'init',
	static function (): void {
		if ( function_exists( 'buddypress' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			require_once buddypress()->plugin_dir . 'bp-core/admin/bp-core-admin-schema.php';
			bp_core_install( bp_get_option( 'bp-active-components' ) );
			bp_core_install_signups();
		}
	},
	99
);

WPIntegration\bootstrap_it();
