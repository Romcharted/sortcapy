<?php
/**
 * Plugin Name:       Example Source for SortCapy
 * Plugin URI:        https://github.com/Romcharted/sortcapy/tree/main/examples/example-source-for-sortcapy
 * Description:       A small guestbook whose entries SortCapy sorts: the reference to copy when you write a SortCapy Source.
 * Version:           1.0.0
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Requires Plugins:  sortcapy
 * Author:            Romain Sonnet
 * Author URI:        https://github.com/Romcharted
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       example-source-for-sortcapy
 *
 * @package ExampleSourceForSortCapy
 */

declare(strict_types=1);

namespace ExampleSourceForSortCapy;

defined( 'ABSPATH' ) || exit;

/*
 * The guestbook itself works without SortCapy: every entry waits for a
 * moderator. `Requires Plugins: sortcapy` makes WordPress refuse to activate
 * this plugin while SortCapy is inactive, and to deactivate SortCapy while
 * this plugin is active.
 */
require_once __DIR__ . '/includes/class-guestbook.php';

Guestbook::boot();

/*
 * The Source. WordPress loads plugins in alphabetical order, so SortCapy's
 * classes may not exist yet when this file runs: the class that extends
 * SortCapy\Sources\Source is loaded inside the callback, which SortCapy
 * calls once its own Sources are registered (plugins_loaded, priority 20).
 */
add_action(
	'sortcapy/register_sources',
	static function ( \SortCapy\Sources\Registry $registry ): void {
		require_once __DIR__ . '/includes/class-guestbook-source.php';
		$registry->add( new Guestbook_Source() );
	}
);
