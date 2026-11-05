<?php
/**
 * One category of a Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

/**
 * An option of the Source's Choice question: its identifier (the label Jev
 * returns), a name for humans, the description sent to Jev as the criterion,
 * and the action the Source applies when Jev picks it.
 */
final class Category {

	public const ID_PATTERN = '/^[a-z0-9_]{1,32}$/';

	public const LABEL_MAX = 60;

	public const DESCRIPTION_MAX = 500;

	/**
	 * Builds a category. Validation happens in SourceSettings::from_array().
	 *
	 * @param string $id          Identifier, e.g. spam.
	 * @param string $label       Name shown in wp-admin.
	 * @param string $description Criterion sent to Jev.
	 * @param string $action      One of the Source's outcomes.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $label,
		public readonly string $description,
		public readonly string $action,
	) {
	}

	/**
	 * Plain array (option storage, REST).
	 *
	 * @return array{id: string, label: string, description: string, action: string}
	 */
	public function to_array(): array {
		return array(
			'id'          => $this->id,
			'label'       => $this->label,
			'description' => $this->description,
			'action'      => $this->action,
		);
	}
}
