<?php
/**
 * Contract of a SortCapy ability.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Abilities;

/**
 * One ability, registered by Registrar in the `sortcapy` category.
 */
interface Ability {

	/**
	 * Name, `sortcapy/…`.
	 *
	 * @return lowercase-string&non-falsy-string
	 */
	public function name(): string;

	/**
	 * Arguments of wp_register_ability(), without the category.
	 *
	 * @return array<string, mixed>
	 */
	public function args(): array;
}
