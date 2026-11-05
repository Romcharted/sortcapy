<?php
/**
 * Plugin entry point.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy;

use SortCapy\Admin\Assets;
use SortCapy\Admin\Menu;
use SortCapy\Admin\Notices;
use SortCapy\Cli\KeyCommand;
use SortCapy\Rest\HealthController;
use SortCapy\Rest\SettingsController;

/**
 * Wires SortCapy into WordPress. Holds the container; everything else is a
 * service resolved lazily from it inside hook callbacks.
 */
final class Plugin {

	/**
	 * Option storing the installed plugin version.
	 */
	public const VERSION_OPTION = 'sortcapy_version';

	/**
	 * Action Scheduler group for every action the plugin schedules.
	 */
	public const ACTION_GROUP = 'sortcapy';

	/**
	 * The single instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Builds the plugin around a container.
	 *
	 * @param Container $container Service container.
	 */
	private function __construct( private Container $container ) {
	}

	/**
	 * Returns the plugin instance.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self( new Container() );
		}
		return self::$instance;
	}

	/**
	 * The service container.
	 */
	public function container(): Container {
		return $this->container;
	}

	/**
	 * Registers the plugin's hooks. Safe to call more than once.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		add_action(
			'rest_api_init',
			function (): void {
				$this->container->get( HealthController::class )->register_routes();
				$this->container->get( SettingsController::class )->register_routes();
			}
		);

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'sortcapy key', $this->container->get( KeyCommand::class ) );
		}

		if ( is_admin() ) {
			add_action(
				'admin_menu',
				function (): void {
					$this->container->get( Menu::class )->register();
				}
			);
			add_action(
				'admin_enqueue_scripts',
				function ( string $hook_suffix ): void {
					$this->container->get( Assets::class )->enqueue( $hook_suffix );
				}
			);
			add_action(
				'admin_notices',
				function (): void {
					$this->container->get( Notices::class )->undecryptable_key();
				}
			);
		}
	}

	/**
	 * Activation: grants the capabilities and records the version.
	 */
	public function activate(): void {
		$this->container->get( Capabilities::class )->grant_to_administrators();
		update_option( self::VERSION_OPTION, SORTCAPY_VERSION, false );
	}

	/**
	 * Deactivation: cancels pending background actions. Data and capabilities
	 * are kept; uninstall.php removes them.
	 */
	public function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) && did_action( 'action_scheduler_init' ) > 0 ) {
			as_unschedule_all_actions( '', array(), self::ACTION_GROUP );
		}
	}
}
