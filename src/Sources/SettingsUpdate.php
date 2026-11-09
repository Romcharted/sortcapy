<?php
/**
 * Applies a partial update of a Source's settings.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

use InvalidArgumentException;
use WP_Error;

/**
 * The rules `POST /sortcapy/v1/sources/{id}` and the `sortcapy/update-rules`
 * ability share: a Source whose plugin is missing cannot be turned on, and the
 * values are checked by SourceSettings::from_array() with the Source's own
 * outcomes and fields before they are saved.
 */
final class SettingsUpdate {

	/**
	 * Builds the service.
	 *
	 * @param Registry            $registry Sources.
	 * @param SourceSettingsStore $settings Source settings.
	 */
	public function __construct(
		private Registry $registry,
		private SourceSettingsStore $settings,
	) {
	}

	/**
	 * Saves the given values; the others keep their current value.
	 *
	 * @param Source               $source  Source.
	 * @param array<string, mixed> $changes Values by setting name (SettingsSchema::update()).
	 * @return SourceSettings|WP_Error The saved settings, or why nothing was saved (status 400 or 409).
	 */
	public function apply( Source $source, array $changes ): SourceSettings|WP_Error {
		if ( true === ( $changes['enabled'] ?? null ) && ! $this->registry->is_available( $source ) ) {
			$missing = array_map( static fn ( Requirement $requirement ): string => $requirement->message(), $this->registry->missing( $source ) );
			return new WP_Error( 'sortcapy_source_unavailable', implode( ' ', $missing ), array( 'status' => 409 ) );
		}

		try {
			return $this->settings->update( $source, $changes );
		} catch ( InvalidArgumentException $error ) {
			return new WP_Error( 'sortcapy_invalid_source_settings', $error->getMessage(), array( 'status' => 400 ) );
		}
	}
}
