<?php
/**
 * Minimal WP-CLI declarations for PHPStan (only what SortCapy calls). WP-CLI
 * is not a Composer dependency of the plugin: it runs the plugin, not the
 * other way round.
 *
 * @package SortCapy
 */

// phpcs:ignoreFile -- Static analysis stub, never loaded at runtime.

/**
 * WP-CLI entry point.
 */
class WP_CLI {

	/**
	 * @param string          $name     Command name.
	 * @param callable|object|string $callable Command.
	 * @param array<string, mixed> $args Registration arguments.
	 */
	public static function add_command( $name, $callable, $args = array() ): bool {
		return true;
	}

	/**
	 * @param string $message Message.
	 */
	public static function log( $message ): void {
	}

	/**
	 * @param string $message Message.
	 */
	public static function success( $message ): void {
	}

	/**
	 * @param string $message Message.
	 */
	public static function warning( $message ): void {
	}

	/**
	 * @param string    $message Message.
	 * @param bool|int  $exit    Exit code.
	 * @return never
	 */
	public static function error( $message, $exit = true ) {
		exit( 1 );
	}
}
