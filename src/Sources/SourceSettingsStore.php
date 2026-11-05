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
 * pipeline.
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
		$stored   = $this->stored()[ $source->id() ] ?? null;
		if ( ! is_array( $stored ) ) {
			return $defaults;
		}
		try {
			return SourceSettings::from_array( $stored, $defaults, $source->outcomes() );
		} catch ( InvalidArgumentException ) {
			return $defaults;
		}
	}

	/**
	 * Applies a partial update after validating it.
	 *
	 * @param Source       $source Source.
	 * @param array<mixed> $data   Changes.
	 * @throws InvalidArgumentException With a translated message when invalid.
	 */
	public function update( Source $source, array $data ): SourceSettings {
		$settings = SourceSettings::from_array( $data, $this->get( $source ), $source->outcomes() );
		$this->save( $source, $settings );
		return $settings;
	}

	/**
	 * Restores the defaults, keeping the enabled flag.
	 *
	 * @param Source $source Source.
	 */
	public function reset( Source $source ): SourceSettings {
		$settings = $source->default_settings()->with_enabled( $this->get( $source )->enabled );
		$this->save( $source, $settings );
		return $settings;
	}

	/**
	 * Writes the settings of a Source.
	 *
	 * @param Source         $source   Source.
	 * @param SourceSettings $settings Settings.
	 */
	private function save( Source $source, SourceSettings $settings ): void {
		$stored                  = $this->stored();
		$stored[ $source->id() ] = $settings->to_array();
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
