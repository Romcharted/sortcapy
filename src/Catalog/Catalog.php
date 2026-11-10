<?php
/**
 * The curated list of Source plugins.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Catalog;

/**
 * Reads catalog/sources.json, shipped with the plugin and updated with each
 * release: SortCapy never downloads the list (wordpress.org guidelines 7 and
 * 8, docs/catalog.md). The sortcapy/catalog/entries filter lets a site or an
 * agency add entries; they go through the same checks, so the catalog only
 * ever names wordpress.org slugs.
 */
final class Catalog {

	/**
	 * Filter of the raw entries (decoded JSON objects) before they are checked.
	 */
	public const FILTER = 'sortcapy/catalog/entries';

	/**
	 * Most entries kept, after the filter.
	 */
	public const MAX_ENTRIES = 200;

	/**
	 * Path of the shipped list.
	 *
	 * @var string
	 */
	private string $file;

	/**
	 * Builds the catalog.
	 *
	 * @param string $file Path of the list ('' for catalog/sources.json of the plugin).
	 */
	public function __construct( string $file = '' ) {
		$this->file = '' !== $file ? $file : SORTCAPY_PATH . 'catalog/sources.json';
	}

	/**
	 * The valid entries, shipped ones first, each slug once.
	 *
	 * @return list<Entry>
	 */
	public function entries(): array {
		/**
		 * Filters the entries of SortCapy > Catalog before they are checked.
		 *
		 * Each entry is an array with `slug` (a wordpress.org slug), `name`,
		 * `description`, `author` and optionally `sources`, `integrates_with`
		 * (list of `name` and `slug`), `min_api` and `tags`. An invalid entry
		 * is left out. WordPress installs the plugin from wordpress.org.
		 *
		 * @since 0.1.0
		 *
		 * @param array<int, mixed> $entries Entries of catalog/sources.json.
		 */
		$raw = apply_filters( 'sortcapy/catalog/entries', $this->shipped() );

		$entries = array();
		foreach ( is_array( $raw ) ? $raw : array() as $data ) {
			$entry = Entry::from_array( $data );
			if ( null !== $entry && ! isset( $entries[ $entry->slug ] ) ) {
				$entries[ $entry->slug ] = $entry;
			}
			if ( count( $entries ) >= self::MAX_ENTRIES ) {
				break;
			}
		}
		return array_values( $entries );
	}

	/**
	 * The raw entries of the shipped file (an empty list if it cannot be read).
	 *
	 * @return array<int, mixed>
	 */
	public function shipped(): array {
		if ( ! is_readable( $this->file ) ) {
			return array();
		}
		$data = wp_json_file_decode( $this->file, array( 'associative' => true ) );
		if ( ! is_array( $data ) || ! isset( $data['entries'] ) || ! is_array( $data['entries'] ) ) {
			return array();
		}
		return array_values( $data['entries'] );
	}
}
