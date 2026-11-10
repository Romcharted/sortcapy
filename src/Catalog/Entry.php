<?php
/**
 * One plugin of the Source catalog.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Catalog;

/**
 * A wordpress.org plugin that adds one or more Sources, as listed in
 * catalog/sources.json or added with the sortcapy/catalog/entries filter.
 *
 * Only a slug identifies the plugin: WordPress installs it from
 * wordpress.org (core's POST /wp/v2/plugins), never from a URL or a file
 * of the list. An entry with any invalid field is left out whole: the list
 * is curated, and a unit test keeps the shipped file valid.
 */
final class Entry {

	public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

	public const SOURCE_PATTERN = '/^[a-z0-9_]{1,32}$/';

	public const TAG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

	public const API_PATTERN = '/^\d{1,3}(?:\.\d{1,3})?$/';

	public const MAX_SLUG = 100;

	public const MAX_NAME = 100;

	public const MAX_DESCRIPTION = 300;

	public const MAX_ITEMS = 10;

	public const MAX_TAG = 30;

	/**
	 * Builds an entry; use from_array() to read one from data.
	 *
	 * @param string   $slug            wordpress.org slug.
	 * @param string   $name            Plugin name.
	 * @param string   $description     One or two sentences, in English.
	 * @param string   $author          Author or company.
	 * @param string[] $sources         Identifiers of the Sources it adds.
	 * @param array[]  $integrates_with Plugins it works with (name, and slug: '' when not on wordpress.org).
	 * @param string   $min_api         Lowest Source API version it needs.
	 * @param string[] $tags            Search words.
	 *
	 * @phpstan-param list<string> $sources
	 * @phpstan-param list<array{name: string, slug: string}> $integrates_with
	 * @phpstan-param list<string> $tags
	 */
	public function __construct(
		public readonly string $slug,
		public readonly string $name,
		public readonly string $description,
		public readonly string $author,
		public readonly array $sources = array(),
		public readonly array $integrates_with = array(),
		public readonly string $min_api = '1',
		public readonly array $tags = array(),
	) {
	}

	/**
	 * Reads an entry, or null when a field is missing or invalid.
	 *
	 * @param mixed $data Decoded JSON object (an associative array).
	 */
	public static function from_array( mixed $data ): ?self {
		if ( ! is_array( $data ) ) {
			return null;
		}

		$slug = $data['slug'] ?? null;
		if ( ! is_string( $slug ) || ! self::is_slug( $slug ) || 'sortcapy' === $slug ) {
			return null;
		}

		$name        = self::text( $data['name'] ?? null, self::MAX_NAME );
		$description = self::text( $data['description'] ?? null, self::MAX_DESCRIPTION );
		$author      = self::text( $data['author'] ?? null, self::MAX_NAME );
		if ( null === $name || null === $description || null === $author ) {
			return null;
		}

		$sources = self::strings( $data['sources'] ?? array(), self::SOURCE_PATTERN, 32 );
		$tags    = self::strings( $data['tags'] ?? array(), self::TAG_PATTERN, self::MAX_TAG );
		if ( null === $sources || null === $tags ) {
			return null;
		}

		$integrates_with = self::integrations( $data['integrates_with'] ?? array() );
		if ( null === $integrates_with ) {
			return null;
		}

		$min_api = $data['min_api'] ?? '1';
		if ( ! is_string( $min_api ) || 1 !== preg_match( self::API_PATTERN, $min_api ) ) {
			return null;
		}

		return new self( $slug, $name, $description, $author, $sources, $integrates_with, $min_api, $tags );
	}

	/**
	 * Whether a string is a wordpress.org slug.
	 *
	 * @param string $slug Slug.
	 */
	public static function is_slug( string $slug ): bool {
		return strlen( $slug ) <= self::MAX_SLUG && 1 === preg_match( self::SLUG_PATTERN, $slug );
	}

	/**
	 * The entry as data (REST), without the install state.
	 *
	 * @return array{slug: string, name: string, description: string, author: string, sources: list<string>, integrates_with: list<array{name: string, slug: string}>, min_api: string, tags: list<string>}
	 */
	public function to_array(): array {
		return array(
			'slug'            => $this->slug,
			'name'            => $this->name,
			'description'     => $this->description,
			'author'          => $this->author,
			'sources'         => $this->sources,
			'integrates_with' => $this->integrates_with,
			'min_api'         => $this->min_api,
			'tags'            => $this->tags,
		);
	}

	/**
	 * A plain, single-line text of 1 to $max characters, or null.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Maximum length.
	 */
	private static function text( mixed $value, int $max ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$clean = sanitize_text_field( $value );
		if ( trim( $value ) !== $clean || '' === $clean || mb_strlen( $clean ) > $max ) {
			return null;
		}
		return $clean;
	}

	/**
	 * A list of at most MAX_ITEMS strings that all match a pattern, without
	 * duplicates, or null.
	 *
	 * @param mixed  $value      Value.
	 * @param string $pattern    Pattern of one string.
	 * @param int    $max_length Maximum length of one string.
	 * @return list<string>|null
	 */
	private static function strings( mixed $value, string $pattern, int $max_length ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > self::MAX_ITEMS ) {
			return null;
		}
		$strings = array();
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) || strlen( $item ) > $max_length || 1 !== preg_match( $pattern, $item ) ) {
				return null;
			}
			$strings[ $item ] = $item;
		}
		return array_values( $strings );
	}

	/**
	 * The plugins an entry works with, or null.
	 *
	 * @param mixed $value Value.
	 * @return list<array{name: string, slug: string}>|null
	 */
	private static function integrations( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > self::MAX_ITEMS ) {
			return null;
		}
		$integrations = array();
		foreach ( $value as $item ) {
			if ( ! is_array( $item ) ) {
				return null;
			}
			$name = self::text( $item['name'] ?? null, self::MAX_NAME );
			$slug = $item['slug'] ?? '';
			if ( null === $name || ! is_string( $slug ) || ( '' !== $slug && ! self::is_slug( $slug ) ) ) {
				return null;
			}
			$integrations[] = array(
				'name' => $name,
				'slug' => $slug,
			);
		}
		return $integrations;
	}
}
