<?php
/**
 * The sortcapy/get-rules ability.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Abilities;

use SortCapy\Capabilities;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Requirement;
use SortCapy\Sources\SettingsPresenter;
use SortCapy\Sources\SettingsSchema;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use SortCapy\Sources\SourceSettingsStore;
use WP_Error;

/**
 * The rules of the Sources: thresholds, categories and the action each one
 * routes to, labels and the Source's own settings, plus the actions a Source
 * offers, so an agent can prepare a valid sortcapy/update-rules call.
 *
 * Readonly (GET), `manage_sortcapy` like SortCapy > Integrations.
 */
final class GetRules implements Ability {

	public const NAME = 'sortcapy/get-rules';

	/**
	 * Builds the ability.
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
	 * Name of the ability.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Arguments of wp_register_ability().
	 *
	 * @return array<string, mixed>
	 */
	public function args(): array {
		return array(
			'label'               => __( 'Read the rules of the sources', 'sortcapy' ),
			'description'         => __( 'Lists the SortCapy sources (comments, posts, registrations, forms, orders…) with their rules: whether they are on, the categories and the action each one applies, the automatic threshold (confidence from which the action is applied), the review threshold (below it, items wait for a human), the thresholds per category, the labels and the source settings. Also lists the actions each source offers.', 'sortcapy' ),
			'input_schema'        => self::input_schema(),
			'output_schema'       => self::output_schema(),
			'execute_callback'    => array( $this, 'execute' ),
			'permission_callback' => array( $this, 'can_execute' ),
			'meta'                => Registrar::meta( read_only: true, destructive: false, idempotent: true ),
		);
	}

	/**
	 * Permission: users who manage SortCapy.
	 *
	 * @param mixed $input Input (unused).
	 */
	public function can_execute( mixed $input = null ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Abilities API signature.
		return current_user_can( Capabilities::MANAGE );
	}

	/**
	 * The rules of one Source, or of all.
	 *
	 * @param mixed $input Input matching input_schema().
	 * @return array{sources: list<array<string, mixed>>}|WP_Error
	 */
	public function execute( mixed $input = null ) {
		$input = is_array( $input ) ? $input : array();
		if ( is_string( $input['source'] ?? null ) && '' !== $input['source'] ) {
			$source = $this->registry->get( $input['source'] );
			if ( null === $source ) {
				return self::not_found();
			}
			return array( 'sources' => array( $this->describe( $source ) ) );
		}

		return array( 'sources' => array_values( array_map( fn ( Source $source ): array => $this->describe( $source ), $this->registry->all() ) ) );
	}

	/**
	 * One Source and its rules (items of output_schema()).
	 *
	 * @param Source $source Source.
	 * @return array<string, mixed>
	 */
	public function describe( Source $source ): array {
		$settings = $this->settings->get( $source );
		return array(
			'id'                  => $source->id(),
			'label'               => $source->label(),
			'description'         => $source->description(),
			'enabled'             => $settings->enabled,
			'available'           => $this->registry->is_available( $source ),
			'missing'             => array_map( static fn ( Requirement $requirement ): string => $requirement->message(), $this->registry->missing( $source ) ),
			'rules'               => SettingsPresenter::values( $settings ),
			'outcomes'            => self::pairs( $source->outcomes() ),
			'categories_editable' => null === $source->derived_categories( $settings ),
			'flag_actions'        => self::pairs( $source->flag_actions() ),
			'max_flags'           => array() === $source->flag_actions() ? 0 : SourceSettings::MAX_FLAGS,
		);
	}

	/**
	 * 404 for an unknown Source.
	 */
	public static function not_found(): WP_Error {
		return new WP_Error( 'sortcapy_source_not_found', __( 'This source does not exist.', 'sortcapy' ), array( 'status' => 404 ) );
	}

	/**
	 * Identifier => label as a list of {id, label}.
	 *
	 * @param array<string, string> $labels Labels by identifier.
	 * @return list<array{id: string, label: string}>
	 */
	private static function pairs( array $labels ): array {
		$pairs = array();
		foreach ( $labels as $id => $label ) {
			$pairs[] = array(
				'id'    => (string) $id,
				'label' => $label,
			);
		}
		return $pairs;
	}

	/**
	 * JSON Schema of the input.
	 *
	 * @return array<string, mixed>
	 */
	public static function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'source' => array(
					'type'        => 'string',
					'description' => __( 'Only this source, for example "comments". Leave out for every source.', 'sortcapy' ),
					'pattern'     => '^[a-z0-9_]{1,32}$',
				),
			),
			'additionalProperties' => false,
			'default'              => array(),
		);
	}

	/**
	 * JSON Schema of one Source and its rules.
	 *
	 * @return array<string, mixed>
	 */
	public static function source_schema(): array {
		$pairs = array(
			'type'  => 'array',
			'items' => array(
				'type'       => 'object',
				'properties' => array(
					'id'    => array( 'type' => 'string' ),
					'label' => array( 'type' => 'string' ),
				),
			),
		);
		return array(
			'type'       => 'object',
			'properties' => array(
				'id'                  => array(
					'type'        => 'string',
					'description' => __( 'Source identifier.', 'sortcapy' ),
				),
				'label'               => array( 'type' => 'string' ),
				'description'         => array( 'type' => 'string' ),
				'enabled'             => array(
					'type'        => 'boolean',
					'description' => __( 'Whether the source classifies new items (changed in SortCapy > Integrations only).', 'sortcapy' ),
				),
				'available'           => array(
					'type'        => 'boolean',
					'description' => __( 'Whether every plugin the source needs is active.', 'sortcapy' ),
				),
				'missing'             => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'rules'               => array( 'description' => __( 'Thresholds, categories (with the action each one applies), labels and source settings.', 'sortcapy' ) ) + SettingsSchema::values(),
				'outcomes'            => array( 'description' => __( 'Actions a category of this source can apply.', 'sortcapy' ) ) + $pairs,
				'categories_editable' => array(
					'type'        => 'boolean',
					'description' => __( 'False when the categories are computed from the settings (the terms of a taxonomy).', 'sortcapy' ),
				),
				'flag_actions'        => array( 'description' => __( 'Actions a label can take; empty when the source takes no labels.', 'sortcapy' ) ) + $pairs,
				'max_flags'           => array(
					'type'        => 'integer',
					'description' => __( 'Most labels of the source (0: no labels).', 'sortcapy' ),
				),
			),
		);
	}

	/**
	 * JSON Schema of the output.
	 *
	 * @return array<string, mixed>
	 */
	public static function output_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'sources' => array(
					'type'  => 'array',
					'items' => self::source_schema(),
				),
			),
		);
	}
}
