<?php
/**
 * Stored settings of every Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

use InvalidArgumentException;

/**
 * One autoloaded option, keyed by Source identifier. Stored values are
 * validated again on read: an invalid entry (edited by hand, or written by an
 * older version) falls back to the Source's defaults instead of breaking the
 * pipeline. A stored field value that no longer applies (an unregistered
 * taxonomy) falls back to its default alone.
 *
 * Derived categories (Source API 1.2) are computed on every read and never
 * stored.
 */
final class SourceSettingsStore {

	public const OPTION = 'sortcapy_sources';

	/**
	 * Settings of a Source.
	 *
	 * @param Source $source Source.
	 */
	public function get( Source $source ): SourceSettings {
		$defaults = $source->default_settings();
		$fields   = $source->all_settings_fields();
		$stored   = $this->stored()[ $source->id() ] ?? null;
		$stored   = is_array( $stored ) ? $stored : array();

		// Stored field values are a base, not an input: an outdated one falls
		// back to its default instead of discarding every setting.
		$options = self::raw_options( $stored['options'] ?? null );
		unset( $stored['options'] );
		if ( null !== $source->derived_categories( $defaults ) ) {
			unset( $stored['categories'] );
		}
		$base = new SourceSettings( $defaults->enabled, $defaults->auto_threshold, $defaults->review_floor, $defaults->categories, $options );

		try {
			$settings = SourceSettings::from_array( $stored, $base, $source->outcomes(), $fields, $source->category_fields(), $source->flag_actions(), $source->flag_fields() );
		} catch ( InvalidArgumentException ) {
			$settings = SourceSettings::from_array( array(), $base, $source->outcomes(), $fields, $source->category_fields(), $source->flag_actions(), $source->flag_fields() );
		}
		return $this->derive( $source, $settings );
	}

	/**
	 * Applies a partial update after validating it.
	 *
	 * @param Source       $source Source.
	 * @param array<mixed> $data   Changes.
	 * @throws InvalidArgumentException With a translated message when invalid.
	 */
	public function update( Source $source, array $data ): SourceSettings {
		$current = $this->get( $source );
		if ( null !== $source->derived_categories( $current ) ) {
			unset( $data['categories'] );
		}
		$settings = SourceSettings::from_array( $data, $current, $source->outcomes(), $source->all_settings_fields(), $source->category_fields(), $source->flag_actions(), $source->flag_fields() );
		$this->save( $source, $settings );
		return $this->derive( $source, $settings );
	}

	/**
	 * Restores the defaults, keeping the enabled flag.
	 *
	 * @param Source $source Source.
	 */
	public function reset( Source $source ): SourceSettings {
		$defaults = $source->default_settings()->with_enabled( $this->get( $source )->enabled );
		$settings = SourceSettings::from_array( array(), $defaults, $source->outcomes(), $source->all_settings_fields(), $source->category_fields(), $source->flag_actions(), $source->flag_fields() );
		$this->save( $source, $settings );
		return $this->derive( $source, $settings );
	}

	/**
	 * Forgets the settings of a Source (a deleted custom Source).
	 *
	 * @param string $id Source identifier.
	 */
	public function forget( string $id ): void {
		$stored = $this->stored();
		if ( array_key_exists( $id, $stored ) ) {
			unset( $stored[ $id ] );
			update_option( self::OPTION, $stored, true );
		}
	}

	/**
	 * Stored field values with the expected shape (they are validated again
	 * against the fields by SourceSettings::from_array()).
	 *
	 * @param mixed $value Stored value.
	 * @return array<string, bool|int|string|list<string>>
	 */
	private static function raw_options( mixed $value ): array {
		$options = array();
		foreach ( is_array( $value ) ? $value : array() as $key => $item ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			if ( is_bool( $item ) || is_int( $item ) || is_string( $item ) ) {
				$options[ $key ] = $item;
			} elseif ( is_array( $item ) ) {
				$options[ $key ] = array_values( array_filter( $item, 'is_string' ) );
			}
		}
		return $options;
	}

	/**
	 * Replaces the categories with the derived ones, if the Source has any.
	 *
	 * @param Source         $source   Source.
	 * @param SourceSettings $settings Settings.
	 */
	private function derive( Source $source, SourceSettings $settings ): SourceSettings {
		$derived = $source->derived_categories( $settings );
		return null === $derived ? $settings : $settings->with_categories( $derived );
	}

	/**
	 * Writes the settings of a Source.
	 *
	 * @param Source         $source   Source.
	 * @param SourceSettings $settings Settings.
	 */
	private function save( Source $source, SourceSettings $settings ): void {
		$stored = $this->stored();
		$data   = $settings->to_array();
		if ( null !== $source->derived_categories( $settings ) ) {
			unset( $data['categories'] );
		}
		$stored[ $source->id() ] = $data;
		update_option( self::OPTION, $stored, true );
	}

	/**
	 * Raw option.
	 *
	 * @return array<mixed>
	 */
	private function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}
}
