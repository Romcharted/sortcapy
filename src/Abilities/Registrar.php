<?php
/**
 * Registers SortCapy's abilities.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Abilities;

/**
 * Registers the `sortcapy` ability category and the abilities with the
 * WordPress Abilities API (WordPress 6.9+). They are then reachable from PHP
 * (`wp_get_ability()`), the REST API (`/wp-abilities/v1`) and AI agents through
 * the MCP Adapter plugin, which SortCapy does not ship.
 */
final class Registrar {

	public const CATEGORY = 'sortcapy';

	/**
	 * Builds the registrar.
	 *
	 * @param Classify    $classify     sortcapy/classify.
	 * @param Stats       $stats        sortcapy/stats.
	 * @param GetRules    $get_rules    sortcapy/get-rules.
	 * @param UpdateRules $update_rules sortcapy/update-rules.
	 * @param SubmitItem  $submit       sortcapy/submit (lot 18 bis).
	 */
	public function __construct(
		private Classify $classify,
		private Stats $stats,
		private GetRules $get_rules,
		private UpdateRules $update_rules,
		private SubmitItem $submit,
	) {
	}

	/**
	 * Registers the category (wp_abilities_api_categories_init).
	 */
	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'SortCapy', 'sortcapy' ),
				'description' => __( 'Classify text, send items to custom sources, read the statistics and read or change the rules of the SortCapy sources.', 'sortcapy' ),
			)
		);
	}

	/**
	 * Registers the abilities (wp_abilities_api_init).
	 */
	public function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		foreach ( array( $this->classify, $this->stats, $this->get_rules, $this->update_rules, $this->submit ) as $ability ) {
			wp_register_ability( $ability->name(), array( 'category' => self::CATEGORY ) + $ability->args() );
		}
	}

	/**
	 * The `meta` of a SortCapy ability: its annotations, and exposed to the
	 * REST API and to MCP. WordPress 7.1 reads `public`; 6.9 and 7.0 need the
	 * per-channel flags.
	 *
	 * @param bool $read_only   Reads only (WordPress then runs it with GET).
	 * @param bool $destructive May change or remove what exists.
	 * @param bool $idempotent  Calling it again with the same input changes nothing more.
	 * @return array<string, mixed>
	 */
	public static function meta( bool $read_only, bool $destructive, bool $idempotent ): array {
		return array(
			'annotations'  => array(
				'readonly'    => $read_only,
				'destructive' => $destructive,
				'idempotent'  => $idempotent,
			),
			'public'       => true,
			'show_in_rest' => true,
			'mcp'          => array(
				'public' => true,
				'type'   => 'tool',
			),
		);
	}
}
