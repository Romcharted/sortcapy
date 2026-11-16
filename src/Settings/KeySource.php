<?php
/**
 * Where an API key comes from.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Settings;

/**
 * A wp-config.php constant wins over the key the site stored, which wins
 * over the key stored for the network.
 */
enum KeySource: string {

	case Constant = 'constant';
	case Database = 'database';
	case Network  = 'network';
	case None     = 'none';
}
