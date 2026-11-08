<?php
/**
 * An owner-defined label (Source API 1.8).
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

/**
 * A label the site owner defines for a Source that accepts labels (its
 * flag_actions() is not empty): a yes/no question asked about every item, in
 * the same request as the Source's own questions, and the actions to take
 * when the model answers yes with at least the label's threshold.
 *
 * Labels are independent of each other and of the categories: an order can be
 * both "Gift" and "Urgent", and suspicious too.
 */
final class Flag {

	public const ID_PATTERN = Category::ID_PATTERN;

	public const LABEL_MAX = Category::LABEL_MAX;

	/**
	 * Characters of the sentence the model reads.
	 */
	public const DESCRIPTION_MAX = 300;

	public const MIN_THRESHOLD     = 0.5;
	public const MAX_THRESHOLD     = 0.99;
	public const DEFAULT_THRESHOLD = 0.85;

	/**
	 * Prefix of the question asked for a label.
	 */
	public const QUESTION_PREFIX = 'flag_';

	/**
	 * Builds a label.
	 *
	 * @param string                $id          1 to 32 lowercase letters, digits or underscores.
	 * @param string                $label       Name shown in wp-admin.
	 * @param string                $description The yes/no statement the model reads, in English.
	 * @param float                 $threshold   Probability of "yes" from which the label is set.
	 * @param string[]              $actions     Actions taken when it is set (some of Source::flag_actions()).
	 * @param array<string, string> $options     Values of the Source's flag_fields() (addresses, URL).
	 *
	 * @phpstan-param list<string> $actions
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $label,
		public readonly string $description,
		public readonly float $threshold = self::DEFAULT_THRESHOLD,
		public readonly array $actions = array(),
		public readonly array $options = array(),
	) {
	}

	/**
	 * Identifier of the question asked for this label.
	 */
	public function question_id(): string {
		return self::QUESTION_PREFIX . $this->id;
	}

	/**
	 * Whether this action is taken when the label is set.
	 *
	 * @param string $action Action identifier.
	 */
	public function has_action( string $action ): bool {
		return in_array( $action, $this->actions, true );
	}

	/**
	 * A field value, '' when empty.
	 *
	 * @param string $id Field identifier.
	 */
	public function option( string $id ): string {
		return $this->options[ $id ] ?? '';
	}

	/**
	 * Array form, as stored and returned by REST.
	 *
	 * @return array{id: string, label: string, description: string, threshold: float, actions: list<string>, options: array<string, string>}
	 */
	public function to_array(): array {
		return array(
			'id'          => $this->id,
			'label'       => $this->label,
			'description' => $this->description,
			'threshold'   => $this->threshold,
			'actions'     => $this->actions,
			'options'     => $this->options,
		);
	}
}
