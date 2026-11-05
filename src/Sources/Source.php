<?php
/**
 * The Source contract.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

use SortCapy\Jev\ChoiceQuestion;
use SortCapy\Jev\QuestionSet;
use SortCapy\Pipeline\Decision;

/**
 * A Source plugs one kind of content (comments, reviews, form entries…) into
 * the engine. It declares; the core acts:
 *
 * 1. The core registers it (action `sortcapy/register_sources`), checks
 *    min_core_version() against SORTCAPY_API_VERSION and evaluates requires().
 * 2. If it is available and enabled, the core adds the hooks it declares.
 * 3. Pre stage: extract() builds an Item from the filter arguments; the core
 *    asks Jev the questions(), turns the answer into a Decision with the
 *    Source's thresholds, and returns apply()'s value from the filter.
 * 4. Post stage: extract() identifies the stored object; the core records the
 *    decision and, if none could be made, queues a new attempt.
 * 5. Asynchronously: load() rebuilds the Item from the stored object and
 *    apply_later() acts on it.
 *
 * An abstract class rather than an interface, so that later versions can add
 * methods with defaults without breaking third-party Sources. See
 * docs/sources.md for a complete example.
 */
abstract class Source {

	/**
	 * Identifier of the Choice question every Source asks.
	 */
	public const QUESTION = 'category';

	/**
	 * Identifier: 1 to 32 lowercase letters, digits or underscores.
	 */
	abstract public function id(): string;

	/**
	 * Name shown in wp-admin.
	 */
	abstract public function label(): string;

	/**
	 * One sentence shown under the name.
	 */
	abstract public function description(): string;

	/**
	 * Lowest Source API version of the core this Source works with.
	 */
	public function min_core_version(): string {
		return '1';
	}

	/**
	 * Meta type of the objects it classifies: comment, post or user.
	 */
	public function object_type(): string {
		return 'comment';
	}

	/**
	 * What must exist on the site. Missing requirements grey the Source out.
	 *
	 * @return list<Requirement>
	 */
	public function requires(): array {
		return array();
	}

	/**
	 * Hooks the core adds for this Source.
	 *
	 * @return list<Hook>
	 */
	abstract public function hooks(): array;

	/**
	 * Actions a category can trigger: identifier => name shown in wp-admin.
	 *
	 * @return array<string, string>
	 */
	abstract public function outcomes(): array;

	/**
	 * Default settings (disabled, thresholds, categories).
	 */
	abstract public function default_settings(): SourceSettings;

	/**
	 * What Jev is asked to do, e.g. "Classify this comment posted on a website."
	 */
	abstract public function instructions(): string;

	/**
	 * Questions sent with each item: by default, one Choice question whose
	 * options are the categories.
	 *
	 * @param SourceSettings $settings Current settings.
	 */
	public function questions( SourceSettings $settings ): QuestionSet {
		$criteria = array();
		foreach ( $settings->categories as $category ) {
			$criteria[ $category->id ] = $category->description;
		}
		return new QuestionSet( array( self::QUESTION => new ChoiceQuestion( $this->instructions(), $criteria ) ) );
	}

	/**
	 * Builds the item from hook arguments, or returns null when this hook call
	 * is not for this Source (another content type, already rejected…).
	 *
	 * @param string       $stage Hook::PRE or Hook::POST.
	 * @param array<mixed> $args  Hook arguments.
	 */
	abstract public function extract( string $stage, array $args ): ?Item;

	/**
	 * Rebuilds the item of a stored object, for an asynchronous attempt.
	 * Null when the object no longer exists.
	 *
	 * @param int $object_id Object identifier.
	 */
	abstract public function load( int $object_id ): ?Item;

	/**
	 * Pre stage: the value the filter returns. Must never be more permissive
	 * than the filter's input when the decision is an error.
	 *
	 * @param Decision     $decision Decision.
	 * @param Item         $item     Item.
	 * @param array<mixed> $args     Hook arguments.
	 */
	abstract public function apply( Decision $decision, Item $item, array $args ): Applied;

	/**
	 * Acts on a stored object after an asynchronous decision. Returns the
	 * action applied, or null when nothing was done (for instance because a
	 * moderator already handled the object).
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	abstract public function apply_later( Decision $decision, Item $item ): ?string;
}
