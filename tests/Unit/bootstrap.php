<?php
/**
 * Unit test bootstrap: Composer autoload only, no WordPress.
 *
 * @package SortCapy
 */

declare(strict_types=1);

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

// Constants WordPress or sortcapy.php define at runtime.
defined( 'SORTCAPY_API_VERSION' ) || define( 'SORTCAPY_API_VERSION', '1.1' );
defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );

require_once __DIR__ . '/Fixtures/WordPressClasses.php';
