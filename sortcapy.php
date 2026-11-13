<?php
/**
 * Plugin Name:       SortCapy – Smart Anti-Spam & Form Sorting
 * Plugin URI:        https://github.com/Romcharted/sortcapy
 * Description:       Smart anti-spam for contact forms and comments that also sorts each message and routes it to the right person.
 * Version:           0.1.0
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Author:            Romain Sonnet
 * Author URI:        https://github.com/Romcharted
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sortcapy
 * Domain Path:       /languages
 *
 * @package SortCapy
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

define( 'SORTCAPY_VERSION', '0.1.0' );
define( 'SORTCAPY_API_VERSION', '1.10' );
define( 'SORTCAPY_FILE', __FILE__ );
define( 'SORTCAPY_PATH', plugin_dir_path( __FILE__ ) );
define( 'SORTCAPY_URL', plugin_dir_url( __FILE__ ) );

if ( ! is_readable( SORTCAPY_PATH . 'vendor/autoload.php' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				wp_kses(
					sprintf(
						/* translators: %s: the command to run, wrapped in <code> tags. */
						__( 'SortCapy is not fully installed: its PHP dependencies are missing. Run %s in the plugin folder, or install a release zip.', 'sortcapy' ),
						'<code>composer install</code>'
					),
					array( 'code' => array() )
				)
			);
		}
	);
	return;
}

// Action Scheduler must be loaded before plugins_loaded and never prefixed:
// every bundled copy registers itself and only the newest one is initialised.
require_once SORTCAPY_PATH . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
require_once SORTCAPY_PATH . 'vendor/autoload.php';
// Not a Composer "files" entry: it exits outside WordPress, and the unit
// tests load the autoloader without WordPress.
require_once SORTCAPY_PATH . 'src/functions.php';

register_activation_hook(
	__FILE__,
	static function ( $network_wide = false ): void {
		\SortCapy\Plugin::instance()->activate( (bool) $network_wide );
	}
);
register_deactivation_hook(
	__FILE__,
	static function ( $network_wide = false ): void {
		\SortCapy\Plugin::instance()->deactivate( (bool) $network_wide );
	}
);

\SortCapy\Plugin::instance()->boot();
