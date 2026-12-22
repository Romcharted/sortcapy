<?php
/**
 * The Source contract.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

use SortCapy\Capabilities;
use SortCapy\Jev\ChoiceAnswer;
use SortCapy\Jev\ChoiceQuestion;
use SortCapy\Jev\NoulAnswer;
use SortCapy\Jev\NoulQuestion;
use SortCapy\Jev\QuestionSet;
use SortCapy\Jev\Result;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\DecisionPolicy;
use SortCapy\Sources\Images\ImageRef;
use SortCapy\Sources\Images\SourceImages;

/**
 * A Source plugs one kind of content (comments, reviews, form entries…) into
 * the engine. It declares; the core acts:
 *
 * 1. The core registers it (action `sortcapy/register_sources`), checks
 *    min_core_version() against SORTCAPY_API_VERSION and evaluates requires().
 * 2. If it is available and enabled, the core adds the hooks it declares.
 * 3. Pre stage: extract() builds an Item from the filter arguments; the core
 *    asks Jev the questions(), turns the answer (choice(), API 1.6) into a
 *    Decision with the Source's thresholds, and returns apply()'s value
 *    from the filter.
 * 4. Post stage: extract() identifies the stored object; the core records the
 *    decision and, if none could be made, queues a new attempt. An Item
 *    whose object_id is 0 (API 1.4) means nothing was stored (a form
 *    plugin that keeps no entries): the decision is only logged.
 * 5. Asynchronously: load() rebuilds the Item from the stored object and
 *    apply_later() acts on it.
 * 6. In bulk (API 1.3): bulk_ids() walks existing objects, load() builds
 *    each Item and apply_bulk() decides what, if anything, changes.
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
	 * Source API 1.7: an applied action that asks for a human. A decision
	 * recorded with it joins the review queue whatever its confidence (the
	 * Orders Source returns it for a risky order, held or not).
	 */
	public const REVIEW = 'review';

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
	 * Type of the objects it classifies: comment, post or user, whose meta
	 * mirror the decisions, or another identifier (at most 20 characters)
	 * for objects stored elsewhere (Fluent Forms entries): those are
	 * reviewed from SortCapy > To review only, without a meta mirror and
	 * without automatic new attempts (Source API 1.4).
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
	 * options are the categories, then one yes/no question per label the
	 * owner defined (Source API 1.8).
	 *
	 * @param SourceSettings $settings Current settings.
	 */
	public function questions( SourceSettings $settings ): QuestionSet {
		$criteria = array();
		foreach ( $settings->categories as $category ) {
			$criteria[ $category->id ] = $category->description;
		}
		return $this->flag_questions( $settings, new QuestionSet( array( self::QUESTION => new ChoiceQuestion( $this->instructions(), $criteria ) ) ) );
	}

	/**
	 * Source API 1.8: the actions a label can take, id => label. A Source
	 * that returns some accepts labels: the owner defines them (at most
	 * SourceSettings::MAX_FLAGS), each one a yes/no question asked about
	 * every item in the same request. Default: none, no labels.
	 *
	 * @return array<string, string>
	 */
	public function flag_actions(): array {
		return array();
	}

	/**
	 * Source API 1.8: fields every label carries (Field::EMAIL, Field::URL),
	 * like category_fields(). Default: none.
	 *
	 * @return list<Field>
	 */
	public function flag_fields(): array {
		return array();
	}

	/**
	 * Source API 1.8: labels the owner can add in one click, each with a
	 * translated name and the English sentence the model reads. Default: none.
	 *
	 * @return list<array{label: string, description: string}>
	 */
	public function flag_examples(): array {
		return array();
	}

	/**
	 * Source API 1.8: adds one yes/no question per label to a set. The default
	 * questions() calls it; a Source that redefines questions() calls it too,
	 * or its labels are never asked.
	 *
	 * @param SourceSettings $settings Current settings.
	 * @param QuestionSet    $set      The Source's own questions.
	 */
	protected function flag_questions( SourceSettings $settings, QuestionSet $set ): QuestionSet {
		if ( array() === $this->flag_actions() ) {
			return $set;
		}
		foreach ( $settings->flags as $flag ) {
			$set->add( $flag->question_id(), new NoulQuestion( $flag->description ) );
		}
		return $set;
	}

	/**
	 * Source API 1.8: the labels the model set, label id => probability of
	 * "yes", for those at or above their own threshold. A missing answer
	 * (an outage, an older result) sets nothing.
	 *
	 * @param Result         $result   Model result.
	 * @param SourceSettings $settings Settings.
	 * @return array<string, float>
	 */
	public function flags( Result $result, SourceSettings $settings ): array {
		$set = array();
		foreach ( $settings->flags as $flag ) {
			$answer = $result->answer( $flag->question_id() );
			// A label is an action too: the connector only sets one when allowed to act alone.
			if ( $answer instanceof NoulAnswer && DecisionPolicy::cap( $result, $answer->probability, $flag->threshold ) >= $flag->threshold ) {
				$set[ $flag->id ] = round( $answer->probability, 4 );
			}
		}
		return $set;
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

	/**
	 * Review (Source API 1.1): applies the action of the category a human
	 * chose, by confirming or correcting a decision, to the stored object.
	 * Returns the action applied, or null when nothing was done. A human
	 * decides here, so the action is applied as is, without the cautious
	 * rules of apply(). The default does nothing: the feedback is still
	 * recorded.
	 *
	 * @param string $action    One of outcomes().
	 * @param int    $object_id Object identifier.
	 */
	public function apply_review( string $action, int $object_id ): ?string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Default: nothing to apply.
		return null;
	}

	/**
	 * Review (Source API 1.1): whether the current user may see and review
	 * this object. The core already requires review_sortcapy; add the object's
	 * own capability (for comments, edit_comment).
	 *
	 * @param int $object_id Object identifier.
	 */
	public function can_review( int $object_id ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Default: the capability only.
		return current_user_can( Capabilities::REVIEW );
	}

	/**
	 * Review (Source API 1.1): what the review queue shows about an object,
	 * or null when it no longer exists. Only shown in wp-admin, never sent to
	 * Jev. The default shows the object identifier only.
	 *
	 * @param int $object_id Object identifier.
	 */
	public function preview( int $object_id ): ?Preview { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Default: no preview.
		return null;
	}

	/**
	 * Source API 1.2: settings of this Source besides the thresholds and the
	 * categories (a post type, taxonomies, a mode…). The core stores them,
	 * validates them and renders them in the Configure dialog; read them with
	 * SourceSettings::option_string(), option_list() or option_bool().
	 *
	 * @return list<Field>
	 */
	public function settings_fields(): array {
		return array();
	}

	/**
	 * Every field the core stores for this Source: settings_fields(), plus
	 * the "Send images" group of a Source that has images (API 1.10).
	 *
	 * @return list<Field>
	 */
	final public function all_settings_fields(): array {
		return $this->supports_images() ? array_merge( $this->settings_fields(), SourceImages::fields() ) : $this->settings_fields();
	}

	/**
	 * Source API 1.10: whether this Source's items can have images (the
	 * photos of a review, a featured image, files sent with a form). The core
	 * then offers a "Send images" option, off by default, and sends the
	 * images to models that read them. Default: no.
	 */
	public function supports_images(): bool {
		return false;
	}

	/**
	 * Source API 1.10: the item's images, as local files (never URLs: see
	 * ImageRef). Called only while the "Send images" option is on, in the
	 * background (after the item was decided on its text) unless
	 * images_in_realtime() says otherwise. The filter `sortcapy_item_images`
	 * adds attachments.
	 *
	 * @param Item $item Item from extract() or load().
	 * @return list<ImageRef>
	 */
	public function images( Item $item ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Default: no image.
		return array();
	}

	/**
	 * Source API 1.10: whether images go with the real-time call, while the
	 * visitor waits. Only for files that are gone once the request ends
	 * (Contact Form 7 deletes its uploads after the mail). Default: no, the
	 * images are read in the background, within no visitor's time.
	 */
	public function images_in_realtime(): bool {
		return false;
	}

	/**
	 * Source API 1.10: acts on a stored object after it was classified again
	 * with its images (SortCapy > the background "images" pass). The object
	 * may already carry the text decision's action: a confident decision
	 * applies its action as a review would (apply_review()), anything less
	 * leaves the object as it is and the decision waits in the review queue.
	 *
	 * @param Decision $decision Decision with images.
	 * @param Item     $item     Item from load().
	 */
	public function apply_images( Decision $decision, Item $item ): ?string {
		if ( Decision::AUTO !== $decision->status || null === $decision->action ) {
			return null;
		}
		return $this->apply_review( $decision->action, $item->object_id );
	}

	/**
	 * Source API 1.4: called once when the Source is available, after the
	 * core added its hooks(). Add here the hooks the pipeline does not run:
	 * the form Sources filter the notification e-mails sent after the
	 * decision. Check that the Source is enabled when they run. Default:
	 * nothing.
	 */
	public function boot(): void {
	}

	/**
	 * Source API 1.4: fields every category carries, e-mail or URL, all
	 * optional (the form Sources route a category to an address and a
	 * webhook). The core validates them with the categories and renders them
	 * in each category of the Configure dialog; read them with
	 * Category::option().
	 *
	 * @return list<Field>
	 */
	public function category_fields(): array {
		return array();
	}

	/**
	 * Source API 1.2: categories computed from the settings (the Posts Source
	 * offers the terms of the chosen taxonomies). Null, the default, means the
	 * owner edits the categories on SortCapy > Integrations. A list replaces the
	 * stored categories and is never saved.
	 *
	 * @param SourceSettings $settings Settings, with the field values.
	 * @return list<Category>|null
	 */
	public function derived_categories( SourceSettings $settings ): ?array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Default: categories are edited by the owner.
		return null;
	}

	/**
	 * Source API 1.2, post stage: the object now exists and the decision is
	 * recorded. Act on it here when the pre stage could only return a value
	 * (assign a term to a new post, mark a new account). $action is what
	 * apply() returned. SortCapy\Review\ReviewGuard is raised meanwhile, so
	 * the change is not recorded as implicit feedback. Default: nothing.
	 *
	 * @param Decision    $decision Decision.
	 * @param Item        $target   Item from extract( 'post' ), with object_id.
	 * @param string|null $action   Action apply() returned.
	 */
	public function after_store( Decision $decision, Item $target, ?string $action ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Default: nothing to do.
	}

	/**
	 * Source API 1.2, review: applies the category a human chose. Sources
	 * whose action depends on the category itself (the Posts Source adds the
	 * chosen term) override it; the default applies the category's action
	 * through apply_review().
	 *
	 * @param Category $category  Category chosen by the reviewer.
	 * @param int      $object_id Object identifier.
	 */
	public function apply_category( Category $category, int $object_id ): ?string {
		return $this->apply_review( $category->action, $object_id );
	}

	/**
	 * Source API 1.3, bulk: statuses a bulk job can select, value => label,
	 * the default first. An empty array (the default) means the Source cannot
	 * be classified in bulk.
	 *
	 * @return array<string, string>
	 */
	public function bulk_statuses(): array {
		return array();
	}

	/**
	 * Source API 1.3, bulk: identifiers of the selected objects after
	 * $after_id, in ascending order (keyset pagination, so objects added
	 * during the job never shift the cursor).
	 *
	 * @param BulkSelection $selection Selection.
	 * @param int           $after_id  Last identifier handled (0 to start).
	 * @param int           $limit     Most identifiers returned.
	 * @return list<int>
	 */
	public function bulk_ids( BulkSelection $selection, int $after_id, int $limit ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Default: no bulk.
		return array();
	}

	/**
	 * Source API 1.3, bulk: number of selected objects.
	 *
	 * @param BulkSelection $selection Selection.
	 */
	public function bulk_count( BulkSelection $selection ): int { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Default: no bulk.
		return 0;
	}

	/**
	 * Source API 1.3, bulk: acts on an existing object after a bulk decision,
	 * and returns what was done (stored as the applied action). The default
	 * changes nothing: the label is recorded, shown in the list tables and the
	 * review queue, and a human decides. SortCapy\Review\ReviewGuard is raised
	 * meanwhile, so a change is not recorded as implicit feedback.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_bulk( Decision $decision, Item $item ): ?string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Default: record only.
		return null;
	}

	/**
	 * Source API 1.5, privacy: identifiers of the objects (of object_type())
	 * that belong to the person with this e-mail address, for the WordPress
	 * personal data exporter and eraser. Pages start at 1 and hold at most
	 * $per_page identifiers; a shorter page is the last one. The default finds
	 * nothing: SortCapy then keeps no data that can be tied to a person.
	 *
	 * @param string $email    E-mail address, already validated.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Most identifiers returned.
	 * @return list<int>
	 */
	public function personal_objects( string $email, int $page, int $per_page ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Default: no personal data.
		return array();
	}

	/**
	 * Source API 1.5, onboarding: how many objects this Source would have
	 * classified over the last $days days, for the monthly cost estimate.
	 * The default counts with the bulk selection (the "all" status when
	 * offered) of a Source that supports bulk jobs; null means the Source
	 * cannot tell, and the estimate says so.
	 *
	 * @param int $days Days counted back from now.
	 */
	public function recent_count( int $days ): ?int {
		$statuses = $this->bulk_statuses();
		if ( array() === $statuses ) {
			return null;
		}
		$status = isset( $statuses['all'] ) ? 'all' : (string) array_key_first( $statuses );
		return $this->bulk_count( new BulkSelection( $status, gmdate( 'Y-m-d', time() - max( 1, $days ) * DAY_IN_SECONDS ), '', false ) );
	}

	/**
	 * Source API 1.6: the answer the decision is made from. The default is
	 * the answer to the `category` question; a Source that asks more than
	 * one question about the same state (the Posts Source: a parent term,
	 * then its child) combines them here. The thresholds are applied to the
	 * returned confidence, and the returned choice must be a category.
	 *
	 * @param Result         $result   Jev result.
	 * @param SourceSettings $settings Settings the questions were built from.
	 */
	public function choice( Result $result, SourceSettings $settings ): ?ChoiceAnswer { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Default: the category question alone.
		$answer = $result->answer( self::QUESTION );
		return $answer instanceof ChoiceAnswer ? $answer : null;
	}
}
