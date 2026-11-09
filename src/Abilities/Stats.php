<?php
/**
 * The sortcapy/stats ability.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Abilities;

use SortCapy\Capabilities;
use SortCapy\Review\Stats as Volumes;
use SortCapy\Sources\Registry;
use WP_Error;

/**
 * How many items each Source classified over the last N days, per category,
 * and how many were acted on automatically, cautiously or held for a human:
 * Review\Stats::volumes(), the reading WP-CLI uses too.
 *
 * - Readonly: WordPress runs it with GET, the input holds no personal data.
 * - Same permission as SortCapy > Dashboard and `GET /sortcapy/v1/stats`:
 *   `review_sortcapy`.
 * - No text, no object, no reviewer: counts only.
 */
final class Stats implements Ability {

	public const NAME = 'sortcapy/stats';

	public const DEFAULT_DAYS = 7;

	/**
	 * Builds the ability.
	 *
	 * @param Volumes  $volumes  Statistics.
	 * @param Registry $registry Sources.
	 */
	public function __construct(
		private Volumes $volumes,
		private Registry $registry,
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
			'label'               => __( 'Read the classification statistics', 'sortcapy' ),
			'description'         => __( 'Counts the items each SortCapy source classified over the last days (today included, in the site time zone), per category: how many were acted on automatically (auto), in the cautious way (suggested) or held for a human (pending_review), and how many calls failed. For example, the "spam" category of the form sources (cf7, wpforms, fluentforms, forminator, ninja_forms, formidable) over 7 days tells how much form spam SortCapy stopped this week.', 'sortcapy' ),
			'input_schema'        => self::input_schema(),
			'output_schema'       => self::output_schema(),
			'execute_callback'    => array( $this, 'execute' ),
			'permission_callback' => array( $this, 'can_execute' ),
			'meta'                => Registrar::meta( read_only: true, destructive: false, idempotent: true ),
		);
	}

	/**
	 * Permission: users who review SortCapy's decisions, like the Dashboard.
	 *
	 * @param mixed $input Input (unused).
	 */
	public function can_execute( mixed $input = null ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Abilities API signature.
		return current_user_can( Capabilities::REVIEW );
	}

	/**
	 * The volumes.
	 *
	 * @param mixed $input Input matching input_schema().
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( mixed $input = null ) {
		$input  = is_array( $input ) ? $input : array();
		$days   = is_numeric( $input['days'] ?? null ) ? (int) $input['days'] : self::DEFAULT_DAYS;
		$source = is_string( $input['source'] ?? null ) && '' !== $input['source'] ? $input['source'] : null;

		if ( null !== $source && null === $this->registry->get( $source ) ) {
			return new WP_Error( 'sortcapy_source_not_found', __( 'This source does not exist.', 'sortcapy' ), array( 'status' => 404 ) );
		}

		return $this->volumes->volumes( $days, time(), $source );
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
				'days'   => array(
					'type'        => 'integer',
					'description' => __( 'Number of days, today included (1 to 365, 7 by default).', 'sortcapy' ),
					'minimum'     => 1,
					'maximum'     => Volumes::MAX_DAYS,
					'default'     => self::DEFAULT_DAYS,
				),
				'source' => array(
					'type'        => 'string',
					'description' => __( 'Only this source, for example "comments" or "cf7" (sortcapy/get-rules lists them). Leave out for every source.', 'sortcapy' ),
					'pattern'     => '^[a-z0-9_]{1,32}$',
				),
			),
			'additionalProperties' => false,
			'default'              => array(),
		);
	}

	/**
	 * JSON Schema of the output.
	 *
	 * @return array<string, mixed>
	 */
	public static function output_schema(): array {
		$count = array( 'type' => 'integer' );
		return array(
			'type'       => 'object',
			'properties' => array(
				'period'  => array(
					'type'        => 'object',
					'description' => __( 'The period counted, as ISO 8601 dates.', 'sortcapy' ),
					'properties'  => array(
						'days'  => $count,
						'since' => array( 'type' => 'string' ),
						'until' => array( 'type' => 'string' ),
					),
				),
				'sources' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'         => array( 'type' => 'string' ),
							'label'      => array( 'type' => 'string' ),
							'decisions'  => $count,
							'errors'     => array(
								'type'        => 'integer',
								'description' => __( 'Calls that failed (no category).', 'sortcapy' ),
							),
							'categories' => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'id'             => array(
											'type'        => 'string',
											'description' => __( 'Category identifier; empty for the decisions without a category.', 'sortcapy' ),
										),
										'label'          => array( 'type' => 'string' ),
										'decisions'      => $count,
										'auto'           => array(
											'type'        => 'integer',
											'description' => __( 'Acted on automatically (the category action was applied).', 'sortcapy' ),
										),
										'suggested'      => array(
											'type'        => 'integer',
											'description' => __( 'Acted on in the cautious way.', 'sortcapy' ),
										),
										'pending_review' => array(
											'type'        => 'integer',
											'description' => __( 'Held for a human.', 'sortcapy' ),
										),
									),
								),
							),
						),
					),
				),
			),
		);
	}
}
