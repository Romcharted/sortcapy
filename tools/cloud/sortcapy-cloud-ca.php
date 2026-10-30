<?php
/**
 * Plugin Name: SortCapy cloud CA (development only)
 * Description: Makes the WordPress HTTP API trust the system CA bundle, which includes the Claude Code sandbox proxy certificate. Mapped by tools/cloud/setup.sh in cloud sessions only; never shipped.
 * License: GPL-2.0-or-later
 *
 * @package SortCapy
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

add_filter(
	'http_request_args',
	static function ( array $args ): array {
		$bundle = '/etc/ssl/certs/ca-certificates.crt';
		if ( is_readable( $bundle ) ) {
			$args['sslcertificates'] = $bundle;
		}
		return $args;
	}
);
