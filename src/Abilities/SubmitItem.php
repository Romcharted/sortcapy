<?php
/**
 * The sortcapy/submit ability.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Abilities;

use SortCapy\Capabilities;
use SortCapy\Sources\Custom\Definition;
use SortCapy\Sources\Custom\Submission;
use WP_Error;

/**
 * Sends an item to a custom Source (lot 18 bis), for automation tools
 * (Zapier, Make, n8n) and AI agents: the same input, checks and answer as
 * `POST /sortcapy/v1/sources/{id}/items`.
 *
 * Unlike sortcapy/classify, which only tries a text, the item is stored, its
 * decision recorded and the Source's e-mails, webhook and labels run.
 *
 * - Annotations: not readonly (it stores and acts), not destructive, not
 *   idempotent (each call is a new item).
 * - Users with `classify_sortcapy` (administrators, or the user an
 *   automation tool signs in as with an application password).
 */
final class SubmitItem implements Ability {

	public const NAME = 'sortcapy/submit';

	/**
	 * Builds the ability.
	 *
	 * @param Submission $submission Items of custom Sources.
	 */
	public function __construct( private Submission $submission ) {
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
			'label'               => __( 'Send an item to a custom source', 'sortcapy' ),
			'description'         => __( 'Sends a text to a SortCapy custom source (created in SortCapy > Sources, identifier "custom_…"). The text is classified into the source\'s categories, its decision is recorded and the source\'s e-mails, webhook and labels run. Returns the category, the confidence, the action to take (accept, reject or review) and what was done. E-mail addresses and phone numbers are masked first. Each call is billed by the AI provider.', 'sortcapy' ),
			'input_schema'        => self::input_schema( true ),
			'output_schema'       => self::output_schema(),
			'execute_callback'    => array( $this, 'execute' ),
			'permission_callback' => array( $this, 'can_execute' ),
			'meta'                => Registrar::meta( read_only: false, destructive: false, idempotent: false ),
		);
	}

	/**
	 * Permission: users allowed to send items.
	 *
	 * @param mixed $input Input (unused).
	 */
	public function can_execute( mixed $input = null ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Abilities API signature.
		return current_user_can( Capabilities::CLASSIFY );
	}

	/**
	 * Sends the item.
	 *
	 * @param mixed $input Input matching input_schema().
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( mixed $input = null ) {
		$input = is_array( $input ) ? $input : array();
		return $this->submission->submit(
			is_string( $input['source'] ?? null ) ? $input['source'] : '',
			$input['text'] ?? null,
			$input['context'] ?? array(),
			array(
				'reference' => $input['reference'] ?? '',
				'mode'      => $input['mode'] ?? Submission::SYNC,
			),
			Submission::VIA_REST
		);
	}

	/**
	 * JSON Schema of the input, shared with the REST route (which takes the
	 * Source from its URL).
	 *
	 * @param bool $with_source Whether the Source is part of the input.
	 * @return array<string, mixed>
	 */
	public static function input_schema( bool $with_source ): array {
		$properties = array(
			'text'      => array(
				'type'        => 'string',
				'description' => __( 'The text to classify. E-mail addresses and phone numbers are masked before it is sent or stored.', 'sortcapy' ),
				'minLength'   => 1,
			),
			'context'   => array(
				'type'                 => 'object',
				'description'          => __( 'Optional values sent with the text, label => value (20 at most, each 1,000 characters at most), for example {"channel": "chat"}. Values whose label looks personal (e-mail, phone, name…) are masked.', 'sortcapy' ),
				'maxProperties'        => Submission::CONTEXT_MAX_KEYS,
				'additionalProperties' => array( 'type' => array( 'string', 'number', 'boolean', 'null' ) ),
			),
			'reference' => array(
				'type'        => 'string',
				'description' => __( 'Your own identifier for the item (a ticket number…), given back in the answer, the webhook and the e-mails.', 'sortcapy' ),
				'maxLength'   => Submission::REFERENCE_MAX,
			),
			'mode'      => array(
				'type'        => 'string',
				'description' => __( 'sync (default): classify now and answer with the decision. async: answer at once, the decision reaching the source\'s webhook.', 'sortcapy' ),
				'enum'        => array( Submission::SYNC, Submission::ASYNC ),
			),
		);
		if ( $with_source ) {
			$properties = array(
				'source' => array(
					'type'        => 'string',
					'description' => __( 'Identifier of the custom source, shown on its card in SortCapy > Sources.', 'sortcapy' ),
					'pattern'     => trim( Definition::ID_PATTERN, '/' ),
				),
			) + $properties;
		}
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => $with_source ? array( 'source', 'text' ) : array( 'text' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * JSON Schema of the answer.
	 *
	 * @return array<string, mixed>
	 */
	public static function output_schema(): array {
		$nullable_string = array( 'type' => array( 'string', 'null' ) );
		return array(
			'type'       => 'object',
			'properties' => array(
				'item_id'     => array( 'type' => 'integer' ),
				'reference'   => array( 'type' => 'string' ),
				'source'      => array( 'type' => 'string' ),
				'status'      => array(
					'type'        => 'string',
					'description' => __( 'queued (waiting for the model), error (an outage: classified again later), auto, suggested, pending_review (a human decides) or reviewed.', 'sortcapy' ),
				),
				'queued'      => array(
					'type'        => 'boolean',
					'description' => __( 'Whether the item waits for a decision in the background.', 'sortcapy' ),
				),
				'category'    => array(
					'type'       => array( 'object', 'null' ),
					'properties' => array(
						'id'    => array( 'type' => 'string' ),
						'label' => array( 'type' => 'string' ),
					),
				),
				'confidence'  => array( 'type' => array( 'number', 'null' ) ),
				'action'      => array_merge( $nullable_string, array( 'description' => __( 'What to do with the item: accept, reject, or review (ask a human). Null without a decision.', 'sortcapy' ) ) ),
				'labels'      => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'          => array( 'type' => 'string' ),
							'label'       => array( 'type' => 'string' ),
							'probability' => array( 'type' => 'number' ),
						),
					),
				),
				'done'        => array(
					'type'        => 'object',
					'description' => __( 'What SortCapy did: addresses written to, webhook queued, review queue joined.', 'sortcapy' ),
					'properties'  => array(
						'emails'  => array( 'type' => 'integer' ),
						'webhook' => array( 'type' => 'boolean' ),
						'review'  => array( 'type' => 'boolean' ),
					),
				),
				'decision_id' => array( 'type' => array( 'integer', 'null' ) ),
				'model'       => $nullable_string,
				'latency_ms'  => array( 'type' => array( 'integer', 'null' ) ),
				'created_at'  => array( 'type' => 'string' ),
			),
		);
	}
}
