<?php
/**
 * Where an API key comes from.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Settings;

/**
 * A wp-config.php constant wins over the encrypted database value.
 */
enum KeySource: string {

	case Constant = 'constant';
	case Database = 'database';
	case None     = 'none';
}
