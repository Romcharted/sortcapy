<?php
/**
 * The sortcapy/update-rules ability.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Abilities;

use SortCapy\Capabilities;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SettingsSchema;
use SortCapy\Sources\SettingsUpdate;
use WP_Error;

/**
 * Changes the rules of one Source: thresholds, categories and their actions,
 * labels and the Source's own settings. Same properties, bounds and checks as
 * `POST /sortcapy/v1/sources/{id}` (SettingsSchema, SettingsUpdate), except
 * `enabled`: turning a Source on or off starts costs and automatic actions on
 * the site, so it stays a choice made in SortCapy > Integrations.
 *
 * - Annotations: not readonly, destructive (it replaces the categories and
 *   changes what is applied automatically, so MCP clients ask before running
 *   it) and not idempotent: WordPress runs a destructive and idempotent
 *   ability with DELETE, the input in the URL; this one takes POST.
 * - `manage_sortcapy`, like SortCapy > Integrations.
 * - Only the rules given change; the answer is the Source's rules after the
 *   change (as sortcapy/get-rules returns them).
 */
final class UpdateRules implements Ability {

	public const NAME = 'sortcapy/update-rules';

	/**
	 * Builds the ability.
	 *
	 * @param Registry       $registry Sources.
	 * @param SettingsUpdate $update   Partial updates.
	 * @param GetRules       $rules    Presents the rules.
	 */
	public function __construct(
		private Registry $registry,
		private SettingsUpdate $update,
		private GetRules $rules,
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
			'label'               => __( 'Change the rules of a source', 'sortcapy' ),
			'description'         => __( 'Changes the rules of one SortCapy source: automatic and review thresholds, thresholds per category, categories and the action each one applies, labels and the source settings. Only the rules given change; categories and labels are replaced as a whole list. Read them first with sortcapy/get-rules. Turning a source on or off is not possible here: it is done in SortCapy > Integrations.', 'sortcapy' ),
			'input_schema'        => self::input_schema(),
			'output_schema'       => GetRules::source_schema(),
			'execute_callback'    => array( $this, 'execute' ),
			'permission_callback' => array( $this, 'can_execute' ),
			'meta'                => Registrar::meta( read_only: false, destructive: true, idempotent: false ),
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
	 * Saves the rules given.
	 *
	 * @param mixed $input Input matching input_schema().
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( mixed $input = null ) {
		$input  = is_array( $input ) ? $input : array();
		$source = $this->registry->get( is_string( $input['source'] ?? null ) ? $input['source'] : '' );
		if ( null === $source ) {
			return GetRules::not_found();
		}

		$changes = array_intersect_key( $input, SettingsSchema::rules() );
		if ( array() === $changes ) {
			return new WP_Error( 'sortcapy_no_rules', __( 'Give at least one rule to change.', 'sortcapy' ), array( 'status' => 400 ) );
		}

		$saved = $this->update->apply( $source, $changes );
		if ( $saved instanceof WP_Error ) {
			return $saved;
		}
		return $this->rules->describe( $source );
	}

	/**
	 * A clear error when `enabled` is sent (filter wp_ability_validate_input,
	 * WordPress 7.1+; before, the schema refuses it with WordPress' message).
	 *
	 * @param mixed  $is_valid Result of the schema validation.
	 * @param mixed  $input    Input.
	 * @param string $name     Ability name.
	 * @return mixed
	 */
	public static function explain_enabled( mixed $is_valid, mixed $input, string $name ): mixed {
		if ( self::NAME !== $name || ! is_array( $input ) || ! array_key_exists( 'enabled', $input ) ) {
			return $is_valid;
		}
		return new WP_Error(
			'sortcapy_enabled_not_allowed',
			__( 'Turning a source on or off is not possible here: it starts costs and automatic actions on the site, so it is done in SortCapy > Integrations.', 'sortcapy' ),
			array( 'status' => 400 )
		);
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
					'description' => __( 'Identifier of the source, for example "comments" (sortcapy/get-rules lists them).', 'sortcapy' ),
					'pattern'     => '^[a-z0-9_]{1,32}$',
				),
			) + SettingsSchema::rules(),
			'required'             => array( 'source' ),
			'additionalProperties' => false,
		);
	}
}
