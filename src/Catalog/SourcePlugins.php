<?php
/**
 * Source plugins installed on the site, and the install state of the
 * catalog entries.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Catalog;

use ReflectionClass;
use SortCapy\Sources\Custom\CustomSource;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Requirement;
use SortCapy\Sources\Source;

/**
 * What SortCapy > Catalog shows besides the list itself: whether each entry
 * is installed and active, and the installed plugins that add Sources (they
 * declare `Requires Plugins: sortcapy`, or registered a Source) with their
 * Sources, the requirements those miss, the Sources SortCapy refused and the
 * plugins they require that are missing.
 *
 * A Source is tied to its plugin by the file of its class: the plugin is the
 * folder of wp-content/plugins it lives in. Nothing is downloaded: the state
 * comes from get_plugins() and the Registry of the request.
 */
final class SourcePlugins {

	public const NOT_INSTALLED = 'not_installed';
	public const INACTIVE      = 'inactive';
	public const ACTIVE        = 'active';

	/**
	 * Builds the service.
	 *
	 * @param Registry $registry Sources of the request.
	 * @param Catalog  $catalog  Curated entries.
	 */
	public function __construct( private Registry $registry, private Catalog $catalog ) {
	}

	/**
	 * The entries with their install state.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function entries(): array {
		$plugins = $this->plugins();
		$rows    = array();
		foreach ( $this->catalog->entries() as $entry ) {
			$file         = self::find( $entry->slug, $plugins );
			$integrations = array();
			foreach ( $entry->integrates_with as $integration ) {
				$integrations[] = array(
					'name'  => $integration['name'],
					'slug'  => $integration['slug'],
					'state' => '' === $integration['slug'] ? '' : $this->state( self::find( $integration['slug'], $plugins ) ),
				);
			}
			$rows[] = array_merge(
				$entry->to_array(),
				array(
					'integrates_with' => $integrations,
					'url'             => 'https://wordpress.org/plugins/' . $entry->slug . '/',
					'state'           => $this->state( $file ),
					'plugin'          => '' === $file ? '' : self::rest_id( $file ),
					'api_ok'          => version_compare( $entry->min_api, SORTCAPY_API_VERSION, '<=' ),
				)
			);
		}//end foreach
		return $rows;
	}

	/**
	 * The installed plugins that add Sources, SortCapy itself left out.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function installed(): array {
		$plugins = $this->plugins();
		$self    = plugin_basename( SORTCAPY_FILE );
		$files   = array_keys( $plugins );
		$dir     = (string) WP_PLUGIN_DIR;
		$listed  = array_map( static fn ( Entry $entry ): string => $entry->slug, $this->catalog->entries() );

		$sources = array();
		foreach ( $this->registry->all() as $source ) {
			$owner = self::owner( self::class_file( get_class( $source ) ), $dir, $files );
			if ( '' !== $owner && $self !== $owner && ! $source instanceof CustomSource ) {
				$sources[ $owner ][] = $this->describe( $source );
			}
		}

		$rejected = array();
		foreach ( $this->registry->rejected() as $key => $reason ) {
			$owner = self::owner( self::class_file( $this->registry->rejected_class( (string) $key ) ), $dir, $files );
			if ( '' !== $owner && $self !== $owner ) {
				$rejected[ $owner ][] = array(
					'id'     => (string) $key,
					'reason' => $reason,
				);
			}
		}

		$rows = array();
		foreach ( $plugins as $file => $data ) {
			$requires = self::requires_slugs( (string) ( $data['RequiresPlugins'] ?? '' ) );
			if ( $self === $file || ( ! in_array( 'sortcapy', $requires, true ) && ! isset( $sources[ $file ] ) && ! isset( $rejected[ $file ] ) ) ) {
				continue;
			}

			$dependencies = array();
			foreach ( $requires as $slug ) {
				if ( 'sortcapy' === $slug ) {
					continue;
				}
				$found          = self::find( $slug, $plugins );
				$dependencies[] = array(
					'slug'  => $slug,
					'name'  => '' === $found ? $slug : (string) ( $plugins[ $found ]['Name'] ?? $slug ),
					'state' => $this->state( $found ),
				);
			}

			$rows[] = array(
				'plugin'       => self::rest_id( $file ),
				'name'         => (string) ( $data['Name'] ?? $file ),
				'version'      => (string) ( $data['Version'] ?? '' ),
				'author'       => wp_strip_all_tags( (string) ( $data['Author'] ?? '' ) ),
				'state'        => $this->state( $file ),
				'listed'       => in_array( self::slug_of( $file ), $listed, true ),
				'sources'      => $sources[ $file ] ?? array(),
				'rejected'     => $rejected[ $file ] ?? array(),
				'dependencies' => $dependencies,
			);
		}//end foreach
		return $rows;
	}

	/**
	 * Number of SortCapy's own Sources (custom Sources left out).
	 */
	public function built_in(): int {
		$path  = wp_normalize_path( SORTCAPY_PATH );
		$count = 0;
		foreach ( $this->registry->all() as $source ) {
			if ( ! $source instanceof CustomSource && str_starts_with( wp_normalize_path( self::class_file( get_class( $source ) ) ), $path ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * The plugin a file belongs to: its folder in the plugins directory (or
	 * the file itself for a single-file plugin), '' when it belongs to none
	 * (a must-use plugin, a theme).
	 *
	 * @param string   $file       Absolute path of a PHP file.
	 * @param string   $plugin_dir Plugins directory (WP_PLUGIN_DIR).
	 * @param string[] $plugins    Plugin files, relative to it (keys of get_plugins()).
	 *
	 * @phpstan-param list<string> $plugins
	 */
	public static function owner( string $file, string $plugin_dir, array $plugins ): string {
		$file       = str_replace( '\\', '/', $file );
		$plugin_dir = rtrim( str_replace( '\\', '/', $plugin_dir ), '/' ) . '/';
		if ( '' === $file || ! str_starts_with( $file, $plugin_dir ) ) {
			return '';
		}
		$relative = substr( $file, strlen( $plugin_dir ) );
		$slash    = strpos( $relative, '/' );
		if ( false === $slash ) {
			return in_array( $relative, $plugins, true ) ? $relative : '';
		}
		$folder = substr( $relative, 0, $slash + 1 );
		foreach ( $plugins as $plugin ) {
			if ( str_starts_with( $plugin, $folder ) ) {
				return $plugin;
			}
		}
		return '';
	}

	/**
	 * The plugin file of a wordpress.org slug, '' when it is not installed.
	 *
	 * @param string               $slug    Slug.
	 * @param array<string, mixed> $plugins get_plugins().
	 */
	public static function find( string $slug, array $plugins ): string {
		foreach ( array_keys( $plugins ) as $file ) {
			if ( self::slug_of( (string) $file ) === $slug ) {
				return (string) $file;
			}
		}
		return '';
	}

	/**
	 * The slug of a plugin file: its folder, or its name for a single file.
	 *
	 * @param string $file Plugin file (hello-dolly/hello.php, hello.php).
	 */
	public static function slug_of( string $file ): string {
		$slash = strpos( $file, '/' );
		return false === $slash ? (string) preg_replace( '/\.php$/', '', $file ) : substr( $file, 0, $slash );
	}

	/**
	 * The identifier of core's /wp/v2/plugins routes: the file without ".php".
	 *
	 * @param string $file Plugin file.
	 */
	public static function rest_id( string $file ): string {
		return (string) preg_replace( '/\.php$/', '', $file );
	}

	/**
	 * The slugs of a `Requires Plugins` header.
	 *
	 * @param string $header Comma-separated slugs.
	 * @return list<string>
	 */
	public static function requires_slugs( string $header ): array {
		$slugs = array();
		foreach ( explode( ',', strtolower( $header ) ) as $slug ) {
			$slug = trim( $slug );
			if ( '' !== $slug && Entry::is_slug( $slug ) ) {
				$slugs[ $slug ] = $slug;
			}
		}
		return array_values( $slugs );
	}

	/**
	 * Install state of a plugin file ('' = not installed).
	 *
	 * @param string $file Plugin file.
	 */
	private function state( string $file ): string {
		if ( '' === $file ) {
			return self::NOT_INSTALLED;
		}
		return is_plugin_active( $file ) || ( is_multisite() && is_plugin_active_for_network( $file ) ) ? self::ACTIVE : self::INACTIVE;
	}

	/**
	 * One Source of a plugin.
	 *
	 * @param Source $source Source.
	 * @return array<string, mixed>
	 */
	private function describe( Source $source ): array {
		return array(
			'id'        => $source->id(),
			'label'     => $source->label(),
			'available' => $this->registry->is_available( $source ),
			'missing'   => array_map(
				static fn ( Requirement $requirement ): array => array(
					'plugin'  => $requirement->label,
					'message' => $requirement->message(),
				),
				$this->registry->missing( $source )
			),
		);
	}

	/**
	 * The file a class is declared in ('' for an unknown or internal class).
	 *
	 * @param string $class_name Class name.
	 */
	private static function class_file( string $class_name ): string {
		if ( '' === $class_name || ! class_exists( $class_name, false ) ) {
			return '';
		}
		$file = ( new ReflectionClass( $class_name ) )->getFileName();
		return false === $file ? '' : $file;
	}

	/**
	 * Installed plugins (get_plugins(), loaded in REST requests too).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once wp_normalize_path( ABSPATH . 'wp-admin/includes/plugin.php' );
		}
		return get_plugins();
	}
}
