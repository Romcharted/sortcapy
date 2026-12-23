<?php
/**
 * Plugin entry point.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy;

use SortCapy\Abilities\Registrar;
use SortCapy\Abilities\UpdateRules;
use SortCapy\Admin\Assets;
use SortCapy\Admin\EditorAssets;
use SortCapy\Admin\Menu;
use SortCapy\Admin\Notices;
use SortCapy\Admin\SiteHealth;
use SortCapy\Cli\BulkCommand;
use SortCapy\Cli\ClassifyCommand;
use SortCapy\Cli\DecisionsCommand;
use SortCapy\Cli\DigestCommand;
use SortCapy\Cli\KeyCommand;
use SortCapy\Cli\ProviderCommand;
use SortCapy\Cli\ShadowCommand;
use SortCapy\Cli\ExportCommand;
use SortCapy\Cli\PurgeCommand;
use SortCapy\Cli\StatsCommand;
use SortCapy\Cli\WebhookCommand;
use SortCapy\Db\ItemRepository;
use SortCapy\Digest\DigestScheduler;
use SortCapy\Digest\DigestStore;
use SortCapy\Digest\Unsubscribe;
use SortCapy\Digest\WeeklySummary;
use SortCapy\Db\Schema;
use SortCapy\Export\LabelledExport;
use SortCapy\Jev\CircuitBreaker;
use SortCapy\Jobs\BulkScheduler;
use SortCapy\Multisite\Network;
use SortCapy\Multisite\SiteRun;
use SortCapy\Pipeline\ImagePass;
use SortCapy\Pipeline\Pipeline;
use SortCapy\Providers\WpAiClientProvider;
use SortCapy\Pipeline\Reclassifier;
use SortCapy\Pipeline\Shadow;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Privacy\Eraser;
use SortCapy\Privacy\Exporter;
use SortCapy\Privacy\PolicyText;
use SortCapy\Privacy\Purge;
use SortCapy\Rest\CatalogController;
use SortCapy\Rest\CustomSourcesController;
use SortCapy\Rest\DigestController;
use SortCapy\Rest\EditorController;
use SortCapy\Rest\HealthController;
use SortCapy\Rest\JobsController;
use SortCapy\Rest\NetworkBulkController;
use SortCapy\Rest\NetworkController;
use SortCapy\Rest\NetworkSettingsController;
use SortCapy\Rest\OnboardingController;
use SortCapy\Rest\QualityController;
use SortCapy\Rest\ReviewController;
use SortCapy\Rest\SettingsController;
use SortCapy\Rest\SourcesController;
use SortCapy\Rest\StatsController;
use SortCapy\Rest\UsageController;
use SortCapy\Review\ActivityListTable;
use SortCapy\Review\CommentsListTable;
use SortCapy\Review\ForumsListTable;
use SortCapy\Review\OrdersListTable;
use SortCapy\Review\PostsListTable;
use SortCapy\Review\ReviewGuard;
use SortCapy\Review\ReviewLinks;
use SortCapy\Review\SignupsListTable;
use SortCapy\Review\UsersListTable;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\Settings;
use SortCapy\Sources\Comments\CommentFeedback;
use SortCapy\Sources\Comments\CommentNotifications;
use SortCapy\Sources\Comments\CommentsSource;
use SortCapy\Sources\Comments\ReviewsSource;
use SortCapy\Sources\Community\ActivityFeedback;
use SortCapy\Sources\Community\ActivitySource;
use SortCapy\Sources\Community\ForumFeedback;
use SortCapy\Sources\Community\ForumsSource;
use SortCapy\Sources\Community\SignupsSource;
use SortCapy\Sources\Custom\CustomSource;
use SortCapy\Sources\Custom\DefinitionStore;
use SortCapy\Sources\Forms\ContactForm7Source;
use SortCapy\Sources\Forms\FluentFormsSource;
use SortCapy\Sources\Forms\FormidableSource;
use SortCapy\Sources\Forms\ForminatorSource;
use SortCapy\Sources\Forms\NinjaFormsSource;
use SortCapy\Sources\Forms\Webhook;
use SortCapy\Sources\Forms\WpFormsSource;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Posts\PostFeedback;
use SortCapy\Sources\Posts\PostsSource;
use SortCapy\Sources\Registrations\AccountGate;
use SortCapy\Sources\Registrations\RegistrationsSource;
use SortCapy\Sources\Registrations\UserFeedback;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Sources\WooCommerce\OrdersSource;
use SortCapy\Sources\WooCommerce\ProductsSource;
use SortCapy\Stats\DailyRollup;
use SortCapy\Stats\ModelHistory;
use SortCapy\Usage\UsageSender;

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

		// The meta table of custom Source items, for the current
		// site and whichever site a request switches to.
		Schema::register_meta_table();
		add_action( 'switch_blog', array( Schema::class, 'register_meta_table' ) );

		// Whether the WordPress AI connector can be used is cached:
		// a key in Settings > Connectors or a provider plugin that changes
		// is seen at once.
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
			add_action( $hook, array( WpAiClientProvider::class, 'forget_if_connector_option' ) );
		}
		add_action( 'activated_plugin', array( WpAiClientProvider::class, 'forget' ) );
		add_action( 'deactivated_plugin', array( WpAiClientProvider::class, 'forget' ) );

		// The activation hook does not run on updates, nor on the sites of a
		// network past the first batch: check the schema early.
		add_action(
			'plugins_loaded',
			function (): void {
				$this->container->get( Installer::class )->maybe_install();
			},
			5
		);

		if ( is_multisite() ) {
			// After core created the site's own tables (priority 10 and 100).
			add_action(
				'wp_initialize_site',
				function ( $site = null ): void {
					$this->container->get( Network::class )->on_initialize_site( $site );
				},
				200
			);
			add_filter(
				'wpmu_drop_tables',
				fn ( $tables = array(), $site_id = 0 ) => $this->container->get( Network::class )->drop_tables( $tables, $site_id ),
				10,
				2
			);
		}

		// Ninja Forms builds its action types on plugins_loaded priority 10,
		// before the Sources are registered: declare the SortCapy one now. It
		// only runs on the forms the Ninja Forms Source watches.
		add_filter( 'ninja_forms_register_actions', array( NinjaFormsSource::class, 'register_action' ) );

		// After most plugins have defined their classes, as the Source
		// requirements are evaluated against them.
		add_action(
			'plugins_loaded',
			function (): void {
				$this->register_sources();
			},
			20
		);

		add_action(
			Scheduler::CLASSIFY_HOOK,
			function ( $source_id = null, $object_id = null ): void {
				$this->container->get( Reclassifier::class )->run( $source_id, $object_id );
			},
			10,
			2
		);
		add_action(
			Shadow::HOOK,
			function ( $decision_id = null ): void {
				$this->container->get( Shadow::class )->run( $decision_id );
			}
		);
		add_action(
			ImagePass::HOOK,
			function ( $decision_id = null ): void {
				$this->container->get( ImagePass::class )->run( $decision_id );
			}
		);
		add_action(
			Scheduler::SWEEP_HOOK,
			function (): void {
				$this->container->get( Reclassifier::class )->sweep();
			}
		);
		add_action(
			'action_scheduler_init',
			function (): void {
				$this->container->get( Scheduler::class )->ensure_sweep();
				$this->container->get( BulkScheduler::class )->ensure_watchdog();
				$this->container->get( Purge::class )->ensure_scheduled();
				$this->container->get( DailyRollup::class )->ensure_scheduled();
				$this->container->get( DigestScheduler::class )->ensure_scheduled();
				$this->container->get( UsageSender::class )->ensure_scheduled();
			}
		);
		// Without Action Scheduler, the daily purge falls back to WP-Cron.
		add_action(
			'init',
			function (): void {
				if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
					$this->container->get( Purge::class )->ensure_scheduled();
					$this->container->get( DailyRollup::class )->ensure_scheduled();
					$this->container->get( DigestScheduler::class )->ensure_scheduled();
					$this->container->get( UsageSender::class )->ensure_scheduled();
				}
			}
		);
		$this->boot_digest();
		// Anonymous usage statistics, only with the consent of the site.
		add_action(
			UsageSender::HOOK,
			function (): void {
				$this->container->get( UsageSender::class )->run();
			}
		);
		foreach ( array( DailyRollup::HOOK, DailyRollup::CONTINUE_HOOK ) as $rollup_hook ) {
			add_action(
				$rollup_hook,
				function (): void {
					$this->container->get( DailyRollup::class )->run();
				}
			);
		}
		foreach ( array( Purge::HOOK, Purge::CONTINUE_HOOK ) as $purge_hook ) {
			add_action(
				$purge_hook,
				function (): void {
					$this->container->get( Purge::class )->run();
				}
			);
		}

		// Labelled dataset download (SortCapy > Accuracy).
		add_action(
			'admin_post_' . LabelledExport::ACTION,
			function (): void {
				$this->container->get( LabelledExport::class )->download();
			}
		);

		// Model history: every change of the selected provider or model.
		add_action(
			'update_option_' . Settings::OPTION,
			function ( $old_value = null, $value = null ): void {
				$this->container->get( ModelHistory::class )->on_change( $old_value, $value );
			},
			10,
			2
		);
		add_action(
			'add_option_' . Settings::OPTION,
			function ( $option = '', $value = null ): void {
				$this->container->get( ModelHistory::class )->on_change( array(), $value );
			},
			10,
			2
		);

		// A refused key paused the calls: any change of provider,
		// model, privacy option or key deserves a try at once.
		foreach ( array( Settings::OPTION, ApiKeyStore::OPTION ) as $option ) {
			foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $hook ) {
				add_action(
					$hook . $option,
					function (): void {
						$this->container->get( CircuitBreaker::class )->reset_key_refusal();
					}
				);
			}
		}

		// Privacy: personal data tools, policy text, Site Health.
		add_filter(
			'wp_privacy_personal_data_exporters',
			fn ( $exporters = array() ) => $this->container->get( Exporter::class )->register( $exporters )
		);
		// Last to register, to be the first to run (see Eraser::register()).
		add_filter(
			'wp_privacy_personal_data_erasers',
			fn ( $erasers = array() ) => $this->container->get( Eraser::class )->register( $erasers ),
			PHP_INT_MAX
		);
		add_filter(
			'site_status_tests',
			fn ( $tests = array() ) => $this->container->get( SiteHealth::class )->tests( $tests )
		);
		add_filter(
			'debug_information',
			fn ( $info = array() ) => $this->container->get( SiteHealth::class )->info( $info )
		);
		add_action(
			BulkScheduler::HOOK,
			function ( $job_id = null ): void {
				$this->container->get( BulkScheduler::class )->run_batch( $job_id );
			}
		);
		add_action(
			BulkScheduler::WATCHDOG_HOOK,
			function (): void {
				$this->container->get( BulkScheduler::class )->watchdog();
			}
		);
		// A network bulk run, estimated and started in each site's own queue.
		add_action(
			SiteRun::ESTIMATE_HOOK,
			function ( $run_id = null ): void {
				$this->container->get( SiteRun::class )->estimate( $run_id );
			}
		);
		add_action(
			SiteRun::START_HOOK,
			function ( $run_id = null ): void {
				$this->container->get( SiteRun::class )->start( $run_id );
			}
		);
		add_action(
			Webhook::HOOK,
			function ( $job = null ): void {
				$this->container->get( Webhook::class )->run( $job );
			}
		);
		add_action(
			'transition_comment_status',
			function ( $new_status = null, $old_status = null, $comment = null ): void {
				$this->container->get( CommentFeedback::class )->on_transition( $new_status, $old_status, $comment );
			},
			10,
			3
		);

		add_action(
			'set_object_terms',
			function ( $object_id = 0, $terms = array(), $tt_ids = array(), $taxonomy = '', $append = false, $old_tt_ids = array() ): void {
				$this->container->get( PostFeedback::class )->on_set_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids );
			},
			10,
			6
		);
		add_action(
			'set_user_role',
			function ( $user_id = 0, $role = '', $old_roles = array() ): void {
				$this->container->get( UserFeedback::class )->on_set_role( $user_id, $role, $old_roles );
			},
			10,
			3
		);

		// Accounts held for approval or blocked cannot log in.
		add_filter(
			'wp_authenticate_user',
			fn ( $user = null ) => $this->container->get( AccountGate::class )->authenticate( $user ),
			30
		);
		add_filter(
			'woocommerce_registration_auth_new_customer',
			fn ( $authenticate = true, $customer_id = 0 ) => $this->container->get( AccountGate::class )->wc_auth_new_customer( $authenticate, $customer_id ),
			10,
			2
		);

		add_action(
			'rest_api_init',
			function (): void {
				$this->container->get( HealthController::class )->register_routes();
				$this->container->get( SettingsController::class )->register_routes();
				$this->container->get( SourcesController::class )->register_routes();
				$this->container->get( ReviewController::class )->register_routes();
				$this->container->get( StatsController::class )->register_routes();
				$this->container->get( JobsController::class )->register_routes();
				$this->container->get( OnboardingController::class )->register_routes();
				$this->container->get( QualityController::class )->register_routes();
				$this->container->get( NetworkController::class )->register_routes();
				$this->container->get( NetworkSettingsController::class )->register_routes();
				$this->container->get( NetworkBulkController::class )->register_routes();
				$this->container->get( CustomSourcesController::class )->register_routes();
				$this->container->get( CatalogController::class )->register_routes();
				$this->container->get( EditorController::class )->register_routes();
				$this->container->get( DigestController::class )->register_routes();
				$this->container->get( UsageController::class )->register_routes();
			}
		);

		// Abilities API (WordPress 6.9+): REST, PHP and AI agents through MCP.
		add_action(
			'wp_abilities_api_categories_init',
			function (): void {
				$this->container->get( Registrar::class )->register_category();
			}
		);
		add_action(
			'wp_abilities_api_init',
			function (): void {
				$this->container->get( Registrar::class )->register();
			}
		);
		add_filter(
			'wp_ability_validate_input',
			fn ( $is_valid = true, $input = null, $name = '' ) => UpdateRules::explain_enabled( $is_valid, $input, (string) $name ),
			10,
			3
		);

		// Moderation e-mails are held back while a comment waits for a recheck.
		add_filter(
			'notify_moderator',
			fn ( $maybe_notify = false, $comment_id = 0 ) => $this->container->get( CommentNotifications::class )->hold_back( $maybe_notify, $comment_id ),
			20,
			2
		);
		add_action(
			Reclassifier::RESOLVED_ACTION,
			function ( $source_id = null, $object_id = null ): void {
				$this->container->get( CommentNotifications::class )->release( $source_id, $object_id );
			},
			10,
			2
		);

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'sortcapy key', $this->container->get( KeyCommand::class ) );
			\WP_CLI::add_command( 'sortcapy provider', $this->container->get( ProviderCommand::class ) );
			\WP_CLI::add_command( 'sortcapy shadow', $this->container->get( ShadowCommand::class ) );
			\WP_CLI::add_command( 'sortcapy classify', $this->container->get( ClassifyCommand::class ) );
			\WP_CLI::add_command( 'sortcapy decisions', $this->container->get( DecisionsCommand::class ) );
			\WP_CLI::add_command( 'sortcapy bulk', $this->container->get( BulkCommand::class ) );
			\WP_CLI::add_command( 'sortcapy webhook', $this->container->get( WebhookCommand::class ) );
			\WP_CLI::add_command( 'sortcapy purge', $this->container->get( PurgeCommand::class ) );
			\WP_CLI::add_command( 'sortcapy stats', $this->container->get( StatsCommand::class ) );
			\WP_CLI::add_command( 'sortcapy export', $this->container->get( ExportCommand::class ) );
			\WP_CLI::add_command( 'sortcapy digest', $this->container->get( DigestCommand::class ) );
		}

		if ( is_admin() ) {
			add_action(
				'admin_menu',
				function (): void {
					$this->container->get( Menu::class )->register();
				}
			);
			add_action(
				'network_admin_menu',
				function (): void {
					$this->container->get( Menu::class )->register_network();
				}
			);
			add_action(
				'admin_enqueue_scripts',
				function ( string $hook_suffix ): void {
					$this->container->get( Assets::class )->enqueue( $hook_suffix );
				}
			);
			// The panel of the block editor, for the posts Source's type only.
			add_action(
				'enqueue_block_editor_assets',
				function (): void {
					$this->container->get( EditorAssets::class )->enqueue();
				}
			);
			add_action(
				'admin_notices',
				function (): void {
					$this->container->get( Notices::class )->undecryptable_key();
					$this->container->get( Notices::class )->key_refused();
					$this->container->get( Notices::class )->setup();
					$this->container->get( ReviewLinks::class )->notice();
				}
			);
			add_action(
				'admin_init',
				function (): void {
					$this->container->get( PolicyText::class )->register();
				}
			);
			add_action(
				'admin_post_' . Notices::DISMISS_ACTION,
				function (): void {
					$this->container->get( Notices::class )->dismiss_setup();
				}
			);
			add_action(
				'admin_post_' . ReviewLinks::ADMIN_POST_ACTION,
				function (): void {
					$this->container->get( ReviewLinks::class )->handle();
				}
			);
			add_filter(
				'removable_query_args',
				fn ( $args = array() ) => $this->container->get( ReviewLinks::class )->removable_args( $args )
			);
			// The Comments, posts and Users screens: column, filters and bulk actions.
			add_action(
				'load-edit-comments.php',
				function (): void {
					$this->container->get( CommentsListTable::class )->register();
					self::list_table_styles();
				}
			);
			add_action(
				'load-edit.php',
				function (): void {
					global $typenow;
					$table  = $this->container->get( PostsListTable::class );
					$forums = $this->container->get( ForumsListTable::class );
					if ( is_string( $typenow ) && $table->handles( $typenow ) ) {
						$table->register();
						self::list_table_styles();
					} elseif ( is_string( $typenow ) && $forums->handles( $typenow ) ) {
						// bbPress topics and replies.
						$forums->register();
						self::list_table_styles();
					} elseif ( 'shop_order' === $typenow ) {
						// WooCommerce orders stored as posts.
						$this->container->get( OrdersListTable::class )->register();
						self::list_table_styles();
					}
				}
			);
			// WooCommerce orders in the HPOS tables.
			add_action(
				'load-woocommerce_page_wc-orders',
				function (): void {
					$this->container->get( OrdersListTable::class )->register();
					self::list_table_styles();
				}
			);
			add_action(
				'load-users.php',
				function (): void {
					$this->container->get( UsersListTable::class )->register();
					self::list_table_styles();
				}
			);
			// BuddyPress: the Activity and Pending accounts screens.
			add_action(
				'load-toplevel_page_bp-activity',
				function (): void {
					if ( $this->source_available( 'activity' ) ) {
						$this->container->get( ActivityListTable::class )->register();
						self::list_table_styles();
					}
				}
			);
			add_action(
				'load-users_page_bp-signups',
				function (): void {
					if ( $this->source_available( 'bp_signups' ) ) {
						$this->container->get( SignupsListTable::class )->register();
						self::list_table_styles();
					}
				}
			);
		}//end if
	}

	/**
	 * The few styles of the SortCapy column, inline, on a list table screen.
	 */
	private static function list_table_styles(): void {
		add_action(
			'admin_enqueue_scripts',
			static function (): void {
				wp_register_style( 'sortcapy-list-table', false, array(), SORTCAPY_VERSION );
				wp_enqueue_style( 'sortcapy-list-table' );
				wp_add_inline_style( 'sortcapy-list-table', ReviewLinks::inline_styles() );
			}
		);
	}

	/**
	 * Whether a Source is registered and its plugin is active.
	 *
	 * @param string $id Source identifier.
	 */
	private function source_available( string $id ): bool {
		$registry = $this->container->get( Registry::class );
		$source   = $registry->get( $id );
		return null !== $source && $registry->is_available( $source );
	}

	/**
	 * Registers the built-in Sources, then lets other plugins add theirs,
	 * then adds the hooks of the available ones. Runs once.
	 */
	public function register_sources(): void {
		if ( did_action( Registry::REGISTER_ACTION ) > 0 ) {
			return;
		}
		$registry = $this->container->get( Registry::class );
		$this->container->bind( Registry::class, $registry );
		// The Sources keep the guard they were built with: share that one.
		$this->container->bind( ReviewGuard::class, $this->container->get( ReviewGuard::class ) );
		// The order of every list of Sources in the admin: forms, then
		// comments and reviews, registrations and communities, then the rest.
		$registry->add( $this->container->get( ContactForm7Source::class ) );
		$registry->add( $this->container->get( WpFormsSource::class ) );
		$registry->add( $this->container->get( FluentFormsSource::class ) );
		$registry->add( $this->container->get( ForminatorSource::class ) );
		$registry->add( $this->container->get( NinjaFormsSource::class ) );
		$registry->add( $this->container->get( FormidableSource::class ) );
		$registry->add( $this->container->get( CommentsSource::class ) );
		$registry->add( $this->container->get( ReviewsSource::class ) );
		$registry->add( $this->container->get( RegistrationsSource::class ) );
		$registry->add( $this->container->get( ForumsSource::class ) );
		$registry->add( $this->container->get( ActivitySource::class ) );
		$registry->add( $this->container->get( SignupsSource::class ) );
		$registry->add( $this->container->get( PostsSource::class ) );
		$registry->add( $this->container->get( ProductsSource::class ) );
		$registry->add( $this->container->get( OrdersSource::class ) );

		/**
		 * Fires once so that other plugins can add their Sources.
		 *
		 * @param Registry $registry Call $registry->add( new My_Source() ).
		 */
		do_action( 'sortcapy/register_sources', $registry );

		// Custom Sources come last: a Source of a plugin keeps
		// its identifier, and the Integrations screen says why a custom one was
		// refused (their custom_ prefix makes that unlikely).
		foreach ( $this->container->get( DefinitionStore::class )->all() as $definition ) {
			$registry->add(
				new CustomSource(
					$definition,
					$this->container->get( SourceSettingsStore::class ),
					$this->container->get( ItemRepository::class ),
					$this->container->get( Webhook::class )
				)
			);
		}

		foreach ( $registry->all() as $source ) {
			if ( $registry->is_available( $source ) ) {
				$this->add_source_hooks( $source );
				$source->boot();
				// Implicit feedback of the community plugins' moderation.
				if ( $source instanceof ForumsSource ) {
					$this->container->get( ForumFeedback::class )->register();
				} elseif ( $source instanceof ActivitySource ) {
					$this->container->get( ActivityFeedback::class )->register();
				}
			}
		}
	}

	/**
	 * Adds the hooks a Source declares. The pipeline is resolved when the hook
	 * runs, like every other service.
	 *
	 * @param Source $source Source.
	 */
	private function add_source_hooks( Source $source ): void {
		foreach ( $source->hooks() as $hook ) {
			if ( Hook::PRE === $hook->stage ) {
				add_filter(
					$hook->name,
					fn ( ...$args ) => $this->container->get( Pipeline::class )->pre( $source, $args ),
					$hook->priority,
					$hook->accepted_args
				);
				continue;
			}
			add_action(
				$hook->name,
				function ( ...$args ) use ( $source ): void {
					$this->container->get( Pipeline::class )->post( $source, $args );
				},
				$hook->priority,
				$hook->accepted_args
			);
		}
	}

	/**
	 * Activation: grants the capabilities, creates the tables and records the
	 * version, on the current site or on the first sites of the network.
	 *
	 * @param bool $network_wide Whether the plugin is activated for the whole network.
	 */
	public function activate( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			$this->container->get( Network::class )->activate();
			return;
		}
		$this->container->get( Installer::class )->install();
	}

	/**
	 * Deactivation: cancels pending background actions, on the current site
	 * or on the first sites of the network. Data and capabilities are kept;
	 * uninstall.php removes them.
	 *
	 * @param bool $network_wide Whether the plugin is deactivated for the whole network.
	 */
	public function deactivate( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			$this->container->get( Network::class )->each_site( fn () => $this->clear_schedules() );
			return;
		}
		$this->clear_schedules();
	}

	/**
	 * Cancels the background actions of the current site.
	 */
	private function clear_schedules(): void {
		$this->container->get( Scheduler::class )->clear();
		$this->container->get( BulkScheduler::class )->clear();
		Purge::unschedule();
		DailyRollup::unschedule();
		DigestScheduler::unschedule();
		UsageSender::unschedule();
	}

	/**
	 * The weekly summary e-mail: its background send, the dates
	 * that follow the setting and the time zone, and the unsubscribe link.
	 */
	private function boot_digest(): void {
		add_action(
			DigestScheduler::HOOK,
			function (): void {
				$this->container->get( WeeklySummary::class )->run();
			}
		);
		add_action(
			'update_option_' . DigestStore::OPTION,
			function ( $old_value = null, $value = null ): void {
				$this->container->get( DigestScheduler::class )->on_change( $old_value, $value );
			},
			10,
			2
		);
		add_action(
			'add_option_' . DigestStore::OPTION,
			function ( $option = '', $value = null ): void {
				$this->container->get( DigestScheduler::class )->on_change( array(), $value );
			},
			10,
			2
		);
		foreach ( array( 'timezone_string', 'gmt_offset' ) as $option ) {
			add_action(
				'update_option_' . $option,
				function (): void {
					$this->container->get( DigestScheduler::class )->reschedule();
				}
			);
		}
		foreach ( array( 'admin_post_', 'admin_post_nopriv_' ) as $hook ) {
			add_action(
				$hook . Unsubscribe::ACTION,
				function (): void {
					$this->container->get( Unsubscribe::class )->handle();
				}
			);
		}
	}
}
