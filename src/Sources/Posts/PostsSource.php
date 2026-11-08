<?php
/**
 * Posts, custom post types and taxonomies Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Posts;

use SortCapy\Db\MetaMirror;
use SortCapy\Jev\ChoiceAnswer;
use SortCapy\Jev\ChoiceQuestion;
use SortCapy\Jev\QuestionSet;
use SortCapy\Jev\Result;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\DecisionPolicy;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Review\ReviewGuard;
use SortCapy\Sources\Applied;
use SortCapy\Sources\BulkSelection;
use SortCapy\Sources\Category;
use SortCapy\Sources\Comments\CommentsSource;
use SortCapy\Sources\Field;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Item;
use SortCapy\Sources\Preview;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use SortCapy\Sources\SourceSettingsStore;
use WP_Post;
use WP_Term;

/**
 * Files new content in the terms of the taxonomies the owner chose (categories,
 * tags, custom taxonomies), for one post type.
 *
 * - pre:  `wp_insert_post_data` (wp-includes/post.php, wp_insert_post()), when
 *         a post of the chosen type is published or scheduled for the first
 *         time. It can only change the post data: with "Hold for review" on,
 *         an author who cannot edit others' posts gets "Pending" instead of
 *         "Published" when SortCapy is not sure.
 * - post: `wp_after_insert_post`, which fires once the post, its terms and
 *         its meta are saved (for the block editor, from the REST controller
 *         after it saved the terms). after_store() adds the term there.
 *
 * Terms ("Term choice"):
 *
 * - One list (default): every term of the chosen taxonomies is an option of
 *   the Choice question (`t{term_id}`, the most used first, at most 19),
 *   plus "none".
 * - Parent, then child (lot 12): two questions about the same state, in one
 *   request: `category` offers the top-level terms, `subcategory` the terms
 *   below them ("Parent › Child"). choice() keeps the child when it belongs
 *   to the chosen parent and does not lower the decision's band (refine()).
 *
 * Adding or renaming a term changes the questions, hence prompt_version:
 * feedback stays grouped by the version of the questions it was given for.
 *
 * Custom fields (lot 12): the chosen meta keys of the post type are sent as
 * `fields`, sharing the text length with the text. Their values are saved
 * after `wp_insert_post_data` (REST, `save_post`, ACF meta boxes in a second
 * request of the block editor), so the first publication is then classified
 * DEFER_DELAY seconds later through the recheck queue instead of in real
 * time (defer_pre(), defer_post()).
 *
 * Terms are only ever added: SortCapy never removes a term a human chose.
 */
class PostsSource extends Source {

	/**
	 * Identifier of the child term question ("Parent, then child").
	 */
	public const SUBQUESTION = 'subcategory';

	/**
	 * "Term choice": one list of terms.
	 */
	public const FLAT = 'flat';

	/**
	 * "Term choice": a top-level term, then one below it.
	 */
	public const HIERARCHICAL = 'hierarchical';

	/**
	 * Meta of a post whose first classification waits for its custom fields:
	 * the term_taxonomy IDs it had when it was published (JSON list).
	 */
	public const DEFERRED = '_sortcapy_deferred';

	/**
	 * Seconds between the publication and the classification of content with
	 * custom fields, so that every field is saved.
	 */
	public const DEFER_DELAY = 30;

	/**
	 * Deferred publications between the pre and the post stage, keyed like
	 * the pipeline's correlation keys: whether the post is held.
	 *
	 * @var array<string, bool>
	 */
	private array $deferring = array();

	/**
	 * Default length of the text sent, in characters ("Maximum text length").
	 */
	public const TEXT_MAX = 2000;

	/**
	 * Option of the "none of these" category.
	 */
	public const NONE = 'none';

	/**
	 * Meta set while a post waits in "Pending" because SortCapy was not sure.
	 */
	public const HELD = '_sortcapy_held';

	/**
	 * Most terms offered, besides "none".
	 */
	public const MAX_TERMS = SourceSettings::MAX_CATEGORIES - 1;

	/**
	 * Derived categories computed during this request.
	 *
	 * @var array<string, list<Category>>
	 */
	private array $memo = array();

	/**
	 * Builds the Source.
	 *
	 * @param SourceSettingsStore $settings Source settings.
	 * @param MetaMirror          $meta     Meta mirror.
	 * @param ReviewGuard         $guard    Raised while SortCapy changes a post.
	 * @param MetaFields          $fields   Custom fields.
	 * @param Scheduler           $queue    Background classification queue.
	 * @param RealtimeGate        $gate     Whether a key is configured.
	 */
	public function __construct(
		private SourceSettingsStore $settings,
		private MetaMirror $meta,
		private ReviewGuard $guard,
		private MetaFields $fields,
		private Scheduler $queue,
		private RealtimeGate $gate,
	) {
	}

	/**
	 * Identifier.
	 */
	public function id(): string {
		return 'posts';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'Posts and custom post types', 'sortcapy' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Files new content in your categories, tags or custom taxonomies when it is published: SortCapy suggests the best term, or adds it.', 'sortcapy' );
	}

	/**
	 * Source API 1.6: needs settings_fields(), derived categories,
	 * after_store() (1.2), boot() (1.4), choice() and empty multiselects (1.6).
	 */
	public function min_core_version(): string {
		return '1.6';
	}

	/**
	 * Posts.
	 */
	public function object_type(): string {
		return 'post';
	}

	/**
	 * Hooks.
	 *
	 * @return list<Hook>
	 */
	public function hooks(): array {
		return array(
			new Hook( 'wp_insert_post_data', Hook::PRE, 20, 4 ),
			new Hook( 'wp_after_insert_post', Hook::POST, 10, 4 ),
		);
	}

	/**
	 * Actions.
	 *
	 * @return array<string, string>
	 */
	public function outcomes(): array {
		return array(
			'assign'  => __( 'Add the term', 'sortcapy' ),
			'suggest' => __( 'Suggest the term', 'sortcapy' ),
			'none'    => __( 'Leave the terms as they are', 'sortcapy' ),
		);
	}

	/**
	 * Defaults: disabled, posts filed in categories, suggestions only.
	 */
	public function default_settings(): SourceSettings {
		return new SourceSettings(
			false,
			SourceSettings::DEFAULT_AUTO_THRESHOLD,
			SourceSettings::DEFAULT_REVIEW_FLOOR,
			array(),
			array(
				'post_type'   => 'post',
				'taxonomies'  => array( 'category' ),
				'term_choice' => self::FLAT,
				'meta_fields' => array(),
				'mode'        => 'suggest',
				'hold'        => false,
			)
		);
	}

	/**
	 * Post type, taxonomies, mode, "Hold for review" and the text length.
	 *
	 * @return list<Field>
	 */
	public function settings_fields(): array {
		$types      = array();
		$taxonomies = array();
		foreach ( get_taxonomies( array( 'show_ui' => true ), 'objects' ) as $taxonomy ) {
			$parents = array_values( array_filter( (array) $taxonomy->object_type, static fn ( $type ): bool => is_string( $type ) && self::eligible_type( $type ) ) );
			if ( array() === $parents ) {
				continue;
			}
			$taxonomies[] = array(
				'value'   => $taxonomy->name,
				'label'   => self::text( (string) $taxonomy->labels->name ) . ' (' . $taxonomy->name . ')',
				'parents' => $parents,
			);
			foreach ( $parents as $type ) {
				$types[ $type ] = true;
			}
		}

		$type_choices = array();
		foreach ( array_keys( $types ) as $type ) {
			$object         = get_post_type_object( $type );
			$type_choices[] = array(
				'value' => $type,
				'label' => ( null === $object ? $type : self::text( (string) $object->labels->name ) ) . ' (' . $type . ')',
			);
		}

		return array(
			new Field( 'post_type', Field::SELECT, __( 'Content type', 'sortcapy' ), __( 'Content of this type is classified when it is published for the first time.', 'sortcapy' ), 'post', $type_choices ),
			new Field( 'taxonomies', Field::MULTISELECT, __( 'Taxonomies', 'sortcapy' ), __( 'Their terms are the options the model chooses from (the 19 most used).', 'sortcapy' ), array( 'category' ), $taxonomies, 'post_type' ),
			new Field(
				'term_choice',
				Field::SELECT,
				__( 'Term choice', 'sortcapy' ),
				__( 'One list: the model chooses among the 19 most used terms. Parent, then child: it chooses a top-level term, then one of the terms below it, in the same request (one more question, about 90 more tokens per request); only the most precise term it is sure of is used.', 'sortcapy' ),
				self::FLAT,
				array(
					array(
						'value' => self::FLAT,
						'label' => __( 'One list of terms', 'sortcapy' ),
					),
					array(
						'value' => self::HIERARCHICAL,
						'label' => __( 'Parent term, then its child', 'sortcapy' ),
					),
				)
			),
			new Field(
				'meta_fields',
				Field::MULTISELECT,
				__( 'Custom fields', 'sortcapy' ),
				__( 'Sent to the model with the title and the text, within the maximum text length. Nothing is sent unless you check it, and fields that look personal (e-mail, phone, name, address…) are not offered. With at least one field, new content is classified about 30 seconds after it is published, once its fields are saved.', 'sortcapy' ),
				array(),
				$this->fields->choices( array_keys( $types ) ),
				'post_type',
				0
			),
			new Field(
				'mode',
				Field::SELECT,
				__( 'Mode', 'sortcapy' ),
				__( 'Suggest: the term is shown in the list of posts, an editor confirms it. Add: the term is added automatically from the automatic threshold.', 'sortcapy' ),
				'suggest',
				array(
					array(
						'value' => 'suggest',
						'label' => __( 'Suggest the term', 'sortcapy' ),
					),
					array(
						'value' => 'assign',
						'label' => __( 'Add the term', 'sortcapy' ),
					),
				)
			),
			new Field( 'hold', Field::TOGGLE, __( 'Hold for review', 'sortcapy' ), __( 'When SortCapy is not sure, content published by authors and contributors is saved as "Pending" for an editor. Editors and administrators are never held.', 'sortcapy' ), false ),
			Field::text_length( self::TEXT_MAX ),
		);
	}

	/**
	 * The terms of the chosen taxonomies, plus "none".
	 *
	 * @param SourceSettings $settings Settings.
	 * @return list<Category>
	 */
	public function derived_categories( SourceSettings $settings ): array {
		$type       = $settings->option_string( 'post_type' );
		$taxonomies = array_values( array_filter( $settings->option_list( 'taxonomies' ), static fn ( string $taxonomy ): bool => is_object_in_taxonomy( $type, $taxonomy ) ) );
		$action     = 'assign' === $settings->option_string( 'mode' ) ? 'assign' : 'suggest';
		$nested     = self::is_hierarchical( $settings );

		$key = md5( (string) wp_json_encode( array( $type, $taxonomies, $action, $nested, wp_cache_get_last_changed( 'terms' ) ) ) );
		if ( isset( $this->memo[ $key ] ) ) {
			return $this->memo[ $key ];
		}

		$categories = array();
		if ( $nested && array() !== $taxonomies ) {
			$categories = $this->nested_categories( $taxonomies, $action );
		} elseif ( array() !== $taxonomies ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomies,
					'hide_empty' => false,
					'orderby'    => 'count',
					'order'      => 'DESC',
					'number'     => self::MAX_TERMS + 1,
					'exclude'    => array( (int) get_option( 'default_category' ) ),
				)
			);
			$many  = count( $taxonomies ) > 1;
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( ! $term instanceof WP_Term || count( $categories ) >= self::MAX_TERMS ) {
					continue;
				}
				$categories[] = $this->category_of( $term, $many, $action );
			}
		}//end if
		$categories[] = new Category( self::NONE, __( 'None of these', 'sortcapy' ), 'None of the other options fits this content.', 'none' );

		$this->memo[ $key ] = $categories;
		return $categories;
	}

	/**
	 * "Parent, then child": the top-level terms (at most 19, the most used
	 * first), then the terms below them (at most 19), "Parent › Child".
	 *
	 * @param string[] $taxonomies Taxonomies.
	 * @param string   $action     assign or suggest.
	 * @return list<Category>
	 */
	private function nested_categories( array $taxonomies, string $action ): array {
		$many    = count( $taxonomies ) > 1;
		$exclude = array( (int) get_option( 'default_category' ) );
		$parents = get_terms(
			array(
				'taxonomy'   => $taxonomies,
				'hide_empty' => false,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'parent'     => 0,
				'number'     => self::MAX_TERMS + 1,
				'exclude'    => $exclude,
			)
		);
		$top     = array();
		foreach ( is_array( $parents ) ? $parents : array() as $term ) {
			if ( $term instanceof WP_Term && count( $top ) < self::MAX_TERMS ) {
				$top[ $term->term_id ] = $term;
			}
		}

		$below  = array();
		$nested = array_values( array_filter( $taxonomies, 'is_taxonomy_hierarchical' ) );
		$all    = array() === $top || array() === $nested ? array() : get_terms(
			array(
				'taxonomy'   => $nested,
				'hide_empty' => false,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'exclude'    => $exclude,
				'number'     => 500,
			)
		);
		foreach ( is_array( $all ) ? $all : array() as $term ) {
			if ( ! $term instanceof WP_Term || 0 === $term->parent || count( $below ) >= self::MAX_TERMS ) {
				continue;
			}
			$path = $this->path_of( $term );
			if ( isset( $top[ $path[0]->term_id ] ) ) {
				$below[] = $this->category_of( $term, $many, $action, $path );
			}
		}

		$categories = array();
		foreach ( $top as $term ) {
			$categories[] = $this->category_of( $term, $many, $action );
		}
		return array_merge( $categories, $below );
	}

	/**
	 * The terms from the top level down to $term (itself last).
	 *
	 * @param WP_Term $term Term.
	 * @return non-empty-list<WP_Term>
	 */
	private function path_of( WP_Term $term ): array {
		$path = array( $term );
		foreach ( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) as $ancestor ) {
			$parent = get_term( (int) $ancestor, $term->taxonomy );
			if ( $parent instanceof WP_Term ) {
				array_unshift( $path, $parent );
			}
		}
		return $path;
	}

	/**
	 * Instructions of the Choice question.
	 */
	public function instructions(): string {
		return 'Choose the term that best describes this content published on a website.';
	}

	/**
	 * "One list": the default Choice question. "Parent, then child": the
	 * top-level terms, then the terms below them, about the same state.
	 *
	 * @param SourceSettings $settings Settings.
	 */
	public function questions( SourceSettings $settings ): QuestionSet {
		if ( ! self::is_hierarchical( $settings ) ) {
			return parent::questions( $settings );
		}
		$top   = array();
		$below = array();
		foreach ( $settings->categories as $category ) {
			if ( self::NONE === $category->id ) {
				continue;
			}
			$term = $this->term_of( $category->id );
			if ( null !== $term && 0 !== $term->parent ) {
				$below[ $category->id ] = $category->description;
			} else {
				$top[ $category->id ] = $category->description;
			}
		}
		$top[ self::NONE ] = 'None of the other options fits this content.';

		$questions = new QuestionSet( array( self::QUESTION => new ChoiceQuestion( 'Choose the top-level term that best describes this content published on a website.', $top ) ) );
		if ( array() !== $below ) {
			$below[ self::NONE ] = 'None of these more precise terms fits this content.';
			$questions->add( self::SUBQUESTION, new ChoiceQuestion( 'Choose the most precise term that describes this content published on a website. Each option starts with the top-level term it belongs to.', $below ) );
		}
		return $questions;
	}

	/**
	 * Source API 1.6: "Parent, then child" keeps the child term when it
	 * belongs to the chosen parent and does not lower the decision's band.
	 *
	 * @param Result         $result   Jev result.
	 * @param SourceSettings $settings Settings.
	 */
	public function choice( Result $result, SourceSettings $settings ): ?ChoiceAnswer {
		$parent = parent::choice( $result, $settings );
		if ( null === $parent || ! self::is_hierarchical( $settings ) ) {
			return $parent;
		}
		$child = $result->answer( self::SUBQUESTION );
		if ( ! $child instanceof ChoiceAnswer ) {
			return $parent;
		}
		$term = null === $settings->category( $child->choice ) ? null : $this->term_of( $child->choice );
		$root = null === $term ? null : self::category_id( $this->path_of( $term )[0]->term_id );
		return self::refine( $parent, $child, $root, $settings );
	}

	/**
	 * The arbitration between a parent and a child term: the child, with the
	 * lower of the two confidences, when it belongs to the chosen parent and
	 * that confidence stays in the parent's band (automatic, suggested or
	 * review); otherwise the parent alone. A more precise term never lowers
	 * the decision's status.
	 *
	 * @param ChoiceAnswer      $top      Answer to the top-level question.
	 * @param ChoiceAnswer|null $child    Answer to the child question.
	 * @param string|null       $root     Category of the child's top-level term (null: not an offered term).
	 * @param SourceSettings    $settings Thresholds.
	 */
	public static function refine( ChoiceAnswer $top, ?ChoiceAnswer $child, ?string $root, SourceSettings $settings ): ChoiceAnswer {
		if ( null === $child || null === $root || self::NONE === $top->choice || self::NONE === $child->choice || $root !== $top->choice ) {
			return $top;
		}
		$own        = max( 0.0, min( 1.0, $top->confidence() ) );
		$confidence = min( $own, max( 0.0, min( 1.0, $child->confidence() ) ) );
		if ( DecisionPolicy::status( $confidence, $settings ) !== DecisionPolicy::status( $own, $settings ) ) {
			return $top;
		}
		return new ChoiceAnswer( $child->choice, $confidence, $child->probabilities );
	}

	/**
	 * Whether "Parent, then child" is chosen.
	 *
	 * @param SourceSettings $settings Settings.
	 */
	private static function is_hierarchical( SourceSettings $settings ): bool {
		return self::HIERARCHICAL === $settings->option_string( 'term_choice' );
	}

	/**
	 * Builds the item.
	 *
	 * @param string       $stage Stage.
	 * @param array<mixed> $args  Hook arguments.
	 */
	public function extract( string $stage, array $args ): ?Item {
		$settings = $this->settings->get( $this );
		$type     = $settings->option_string( 'post_type' );

		if ( Hook::POST === $stage ) {
			$post = $args[1] ?? null;
			if ( ! $post instanceof WP_Post || $post->post_type !== $type ) {
				return null;
			}
			$correlation = true === ( $args[2] ?? false ) ? 'post:' . $post->ID : self::new_post_key( $post->post_type, $post->post_title, (int) $post->post_author );
			return new Item( array(), $correlation, (int) $post->ID );
		}

		$publication = $this->first_publication( $args, $settings );
		if ( null === $publication || self::defers( $settings ) ) {
			// With custom fields, defer_pre() and defer_post() take over.
			return null;
		}
		$data  = $publication['data'];
		$field = static fn ( string $key ): string => isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? wp_unslash( (string) $data[ $key ] ) : '';

		return new Item(
			$this->state( $type, $field( 'post_title' ), $field( 'post_excerpt' ), $field( 'post_content' ), $publication['post_id'], $settings ),
			$publication['key'],
			0,
			false,
			array( 'may_hold' => $this->may_hold( $settings ) )
		);
	}

	/**
	 * Pre stage: the first publication of content of the chosen type, or null
	 * (another type, an update, an autosave, SortCapy's own change, no term
	 * to choose from).
	 *
	 * @param array<mixed>   $args     Arguments of wp_insert_post_data.
	 * @param SourceSettings $settings Settings.
	 * @return array{data: array<mixed>, post_id: int, key: string}|null
	 */
	private function first_publication( array $args, SourceSettings $settings ): ?array {
		$type    = $settings->option_string( 'post_type' );
		$data    = $args[0] ?? null;
		$postarr = $args[1] ?? null;
		if ( $this->guard->active() || ! is_array( $data ) || ! is_array( $postarr ) || ( $data['post_type'] ?? '' ) !== $type ) {
			return null;
		}
		if ( ! in_array( $data['post_status'] ?? '', array( 'publish', 'future' ), true ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return null;
		}
		if ( count( $settings->categories ) < 2 ) {
			// No term to choose from.
			return null;
		}

		$post_id = isset( $postarr['ID'] ) && is_numeric( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		if ( $post_id > 0 && ( in_array( get_post_status( $post_id ), array( 'publish', 'future', 'private' ), true ) || $this->meta->read( 'post', $post_id )['decision_id'] > 0 || $this->meta->pending_since( 'post', $post_id ) > 0 ) ) {
			// Only the first publication is classified.
			return null;
		}

		$title  = isset( $data['post_title'] ) && is_scalar( $data['post_title'] ) ? wp_unslash( (string) $data['post_title'] ) : '';
		$author = (int) ( $data['post_author'] ?? 0 );
		return array(
			'data'    => $data,
			'post_id' => $post_id,
			'key'     => $post_id > 0 ? 'post:' . $post_id : self::new_post_key( $type, $title, $author ),
		);
	}

	/**
	 * Whether unsure content of the current user is saved as "Pending".
	 *
	 * @param SourceSettings $settings Settings.
	 */
	private function may_hold( SourceSettings $settings ): bool {
		return $settings->option_bool( 'hold' ) && ! current_user_can( 'edit_others_posts' );
	}

	/**
	 * Whether the first classification waits for the custom fields.
	 *
	 * @param SourceSettings $settings Settings.
	 */
	private static function defers( SourceSettings $settings ): bool {
		return array() !== $settings->option_list( 'meta_fields' );
	}

	/**
	 * Source API 1.4: the hooks of the deferred classification.
	 */
	public function boot(): void {
		add_filter( 'wp_insert_post_data', array( $this, 'defer_pre' ), 21, 4 );
		add_action( 'wp_after_insert_post', array( $this, 'defer_post' ), 20, 4 );
	}

	/**
	 * Deferred classification, pre stage (`wp_insert_post_data`, after the
	 * pipeline): notes the first publication of content whose custom fields
	 * are sent, and saves it as "Pending" when "Hold for review" applies to
	 * its author, until the decision.
	 *
	 * @param mixed $data                Post data (slashed).
	 * @param mixed $postarr             Sanitized post array.
	 * @param mixed $unsanitized_postarr Raw post array.
	 * @param mixed $update              Whether an existing post is updated.
	 * @return mixed
	 */
	public function defer_pre( mixed $data, mixed $postarr = array(), mixed $unsanitized_postarr = array(), mixed $update = false ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
		$settings = $this->settings->get( $this );
		if ( ! $settings->enabled || ! self::defers( $settings ) || ! is_array( $data ) ) {
			return $data;
		}
		$publication = $this->first_publication( array( $data, $postarr ), $settings );
		if ( null === $publication || ! $this->gate->is_configured() ) {
			return $data;
		}
		$held                                   = $this->may_hold( $settings );
		$this->deferring[ $publication['key'] ] = $held;
		if ( $held ) {
			$data['post_status'] = 'pending';
		}
		return $data;
	}

	/**
	 * Deferred classification, post stage (`wp_after_insert_post`): marks the
	 * new post as waiting, remembers its terms and queues the classification
	 * DEFER_DELAY seconds later (Reclassifier, then apply_later()).
	 *
	 * @param mixed $post_id Post identifier.
	 * @param mixed $post    Post.
	 * @param mixed $update  Whether an existing post was updated.
	 * @param mixed $before  Post before the update.
	 */
	public function defer_post( mixed $post_id, mixed $post, mixed $update = false, mixed $before = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
		if ( array() === $this->deferring || ! $post instanceof WP_Post ) {
			return;
		}
		$key = true === $update ? 'post:' . $post->ID : self::new_post_key( $post->post_type, $post->post_title, (int) $post->post_author );
		if ( ! array_key_exists( $key, $this->deferring ) ) {
			return;
		}
		$held = $this->deferring[ $key ];
		unset( $this->deferring[ $key ] );

		$id = (int) $post->ID;
		update_post_meta( $id, self::DEFERRED, (string) wp_json_encode( $this->own_terms( $id ) ) );
		if ( $held ) {
			update_post_meta( $id, self::HELD, '1' );
		}
		$this->meta->mark_pending( 'post', $id, time() );
		$this->queue->enqueue( $this->id(), $id, self::DEFER_DELAY );
	}

	/**
	 * The term_taxonomy IDs of a post in the chosen taxonomies, without the
	 * default category.
	 *
	 * @param int $post_id Post identifier.
	 * @return list<int>
	 */
	private function own_terms( int $post_id ): array {
		$taxonomies = array_values( array_filter( $this->settings->get( $this )->option_list( 'taxonomies' ), 'taxonomy_exists' ) );
		if ( array() === $taxonomies ) {
			return array();
		}
		clean_object_term_cache( $post_id, (string) get_post_type( $post_id ) );
		$terms   = wp_get_object_terms( $post_id, $taxonomies );
		$default = (int) get_option( 'default_category' );
		$ids     = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof WP_Term && $term->term_id !== $default ) {
				$ids[] = (int) $term->term_taxonomy_id;
			}
		}
		sort( $ids );
		return $ids;
	}

	/**
	 * Whether a term was added by hand since the deferred post was published.
	 *
	 * @param int    $post_id  Post identifier.
	 * @param string $snapshot DEFERRED meta.
	 */
	private function terms_changed( int $post_id, string $snapshot ): bool {
		$before = json_decode( $snapshot, true );
		$before = is_array( $before ) ? array_map( 'intval', $before ) : array();
		return array() !== array_diff( $this->own_terms( $post_id ), $before );
	}

	/**
	 * Rebuilds the item of a stored post.
	 *
	 * @param int $object_id Post identifier.
	 */
	public function load( int $object_id ): ?Item {
		$post     = get_post( $object_id );
		$settings = $this->settings->get( $this );
		if ( ! $post instanceof WP_Post || $post->post_type !== $settings->option_string( 'post_type' ) ) {
			return null;
		}
		$held = '' !== (string) get_post_meta( $post->ID, self::HELD, true );
		if ( '' !== (string) get_post_meta( $post->ID, self::DEFERRED, true ) && ! in_array( $post->post_status, array( 'publish', 'future' ), true ) && ! ( $held && 'pending' === $post->post_status ) ) {
			// Deferred, then unpublished or trashed before its turn: give up.
			delete_post_meta( $post->ID, self::DEFERRED );
			delete_post_meta( $post->ID, self::HELD );
			return null;
		}
		return new Item(
			$this->state( $post->post_type, $post->post_title, $post->post_excerpt, $post->post_content, (int) $post->ID, $settings ),
			'post:' . $post->ID,
			(int) $post->ID
		);
	}

	/**
	 * Pre stage: the post data, saved as "Pending" when allowed and SortCapy
	 * is not sure.
	 *
	 * @param Decision     $decision Decision.
	 * @param Item         $item     Item.
	 * @param array<mixed> $args     Hook arguments.
	 */
	public function apply( Decision $decision, Item $item, array $args ): Applied {
		$data = $args[0] ?? array();
		if ( Decision::AUTO !== $decision->status && true === ( $item->context['may_hold'] ?? false ) && is_array( $data ) ) {
			$data['post_status'] = 'pending';
			return new Applied( $data, 'hold' );
		}
		return new Applied( $data, $this->target( $decision ) );
	}

	/**
	 * Post stage: adds the term, or remembers that the post is held.
	 *
	 * @param Decision    $decision Decision.
	 * @param Item        $target   Post-stage item.
	 * @param string|null $action   Action apply() returned.
	 */
	public function after_store( Decision $decision, Item $target, ?string $action ): void {
		if ( 'hold' === $action ) {
			update_post_meta( $target->object_id, self::HELD, '1' );
			return;
		}
		if ( 'assign' === $action && null !== $decision->label ) {
			$this->add_term( $target->object_id, $decision->label );
		}
	}

	/**
	 * Asynchronous decision (outage recheck, "Reclassify" or the deferred
	 * classification of content with custom fields): adds the term in "Add"
	 * mode at or above the automatic threshold, and publishes a post that was
	 * held only because SortCapy had not decided yet. A deferred post whose
	 * author added a term in the meantime only gets a suggestion.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_later( Decision $decision, Item $item ): ?string {
		$action   = $this->target( $decision );
		$snapshot = (string) get_post_meta( $item->object_id, self::DEFERRED, true );
		if ( '' !== $snapshot ) {
			delete_post_meta( $item->object_id, self::DEFERRED );
			if ( 'assign' === $action && $this->terms_changed( $item->object_id, $snapshot ) ) {
				$action = 'suggest';
			}
		}
		if ( 'assign' === $action && null !== $decision->label ) {
			$this->add_term( $item->object_id, $decision->label );
		}
		if ( Decision::AUTO === $decision->status ) {
			$this->release( $item->object_id );
		}
		return $action;
	}

	/**
	 * Review: adds the chosen term ("none" adds nothing) and removes the term
	 * SortCapy itself added before, if the reviewer chose another one. A post
	 * held for review is published: a human chose its term.
	 *
	 * @param Category $category  Category chosen by the reviewer.
	 * @param int      $object_id Post identifier.
	 */
	public function apply_category( Category $category, int $object_id ): ?string {
		$post = get_post( $object_id );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}

		$mirror = $this->meta->read( 'post', $object_id );
		if ( 'assign' === $mirror['action'] && '' !== $mirror['label'] && $mirror['label'] !== $category->id ) {
			$previous = $this->term_of( $mirror['label'] );
			if ( null !== $previous ) {
				wp_remove_object_terms( $object_id, $previous->term_id, $previous->taxonomy );
			}
		}

		$applied = 'none';
		if ( self::NONE !== $category->id && $this->add_term( $object_id, $category->id ) ) {
			$applied = 'assign';
		}
		$this->release( $object_id );
		return $applied;
	}

	/**
	 * Bulk: published content of the chosen type, or every status but trash.
	 *
	 * @return array<string, string>
	 */
	public function bulk_statuses(): array {
		return array(
			'publish' => __( 'Published', 'sortcapy' ),
			'all'     => __( 'Published, scheduled, pending, private and drafts', 'sortcapy' ),
		);
	}

	/**
	 * Bulk: selected post identifiers after $after_id.
	 *
	 * @param BulkSelection $selection Selection.
	 * @param int           $after_id  Last identifier handled.
	 * @param int           $limit     Most identifiers returned.
	 * @return list<int>
	 */
	public function bulk_ids( BulkSelection $selection, int $after_id, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Keyset pagination; bulk_where() is built with prepare().
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID > %d", $after_id ) . $this->bulk_where( $selection ) . $wpdb->prepare( ' ORDER BY p.ID ASC LIMIT %d', max( 1, $limit ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Bulk: number of selected posts.
	 *
	 * @param BulkSelection $selection Selection.
	 */
	public function bulk_count( BulkSelection $selection ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- bulk_where() is built with prepare().
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE 1 = 1" . $this->bulk_where( $selection ) );
	}

	/**
	 * Bulk: adds the term in "Add" mode at or above the automatic threshold.
	 * A bulk job never changes a post's status: existing content is neither
	 * held nor published.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_bulk( Decision $decision, Item $item ): ?string {
		$action = $this->target( $decision );
		if ( 'assign' === $action && null !== $decision->label && ! $this->add_term( $item->object_id, $decision->label ) ) {
			return 'suggest';
		}
		return $action;
	}

	/**
	 * Privacy: the posts written by the account with this e-mail address, of
	 * any type (the classified type may have changed since).
	 *
	 * @param string $email    E-mail address.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Most identifiers returned.
	 * @return list<int>
	 */
	public function personal_objects( string $email, int $page, int $per_page ): array {
		global $wpdb;
		$user = get_user_by( 'email', $email );
		if ( ! $user instanceof \WP_User ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Every post of the author, whatever its type and status.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_author = %d ORDER BY ID ASC LIMIT %d OFFSET %d", $user->ID, max( 1, $per_page ), max( 0, $page - 1 ) * max( 1, $per_page ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Onboarding: posts of the classified type published over the period.
	 *
	 * @param int $days Days counted back from now.
	 */
	public function recent_count( int $days ): int {
		return $this->bulk_count( new BulkSelection( 'publish', gmdate( 'Y-m-d', time() - max( 1, $days ) * DAY_IN_SECONDS ), '', false ) );
	}

	/**
	 * Conditions shared by bulk_ids() and bulk_count().
	 *
	 * @param BulkSelection $selection Selection.
	 */
	private function bulk_where( BulkSelection $selection ): string {
		global $wpdb;
		$statuses = 'all' === $selection->status ? array( 'publish', 'future', 'pending', 'draft', 'private' ) : array( 'publish' );
		$sql      = $wpdb->prepare( ' AND p.post_type = %s', $this->settings->get( $this )->option_string( 'post_type' ) );
		$sql     .= $wpdb->prepare( ' AND p.post_status IN ( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' )', ...$statuses );
		return $sql . $selection->date_sql( 'p.post_date' ) . $selection->unclassified_sql( $this->id(), 'post', 'p.ID' );
	}

	/**
	 * Review: the reviewer must be allowed to edit this post.
	 *
	 * @param int $object_id Post identifier.
	 */
	public function can_review( int $object_id ): bool {
		return parent::can_review( $object_id ) && current_user_can( 'edit_post', $object_id );
	}

	/**
	 * Review: the title, the start of the text, the author and the status.
	 *
	 * @param int $object_id Post identifier.
	 */
	public function preview( int $object_id ): ?Preview {
		$post = get_post( $object_id );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}
		$status = get_post_status_object( (string) get_post_status( $post ) );
		return new Preview(
			self::text( $post->post_title ),
			Preview::excerpt( self::text( '' !== trim( $post->post_excerpt ) ? $post->post_excerpt : $post->post_content ) ),
			self::text( (string) get_the_author_meta( 'display_name', (int) $post->post_author ) ),
			(string) get_edit_post_link( $post, 'raw' ),
			null === $status ? (string) $post->post_status : self::text( (string) $status->label )
		);
	}

	/**
	 * What to do with the term: assign at or above the automatic threshold in
	 * "Add" mode, otherwise a suggestion; nothing without a usable label.
	 *
	 * @param Decision $decision Decision.
	 */
	public function target( Decision $decision ): string {
		if ( null === $decision->label || null === $decision->action || self::NONE === $decision->label ) {
			return 'none';
		}
		if ( 'assign' === $decision->action && Decision::AUTO === $decision->status ) {
			return 'assign';
		}
		return 'suggest';
	}

	/**
	 * The state sent to Jev: the content and its context, nothing about the
	 * author.
	 *
	 * @param string         $type     Post type.
	 * @param string         $title    Title.
	 * @param string         $excerpt  Excerpt.
	 * @param string         $content  Content.
	 * @param int            $post_id  Post identifier (0 for a new post).
	 * @param SourceSettings $settings Settings.
	 * @return array<string, mixed>
	 */
	protected function state( string $type, string $title, string $excerpt, string $content, int $post_id, SourceSettings $settings ): array {
		$terms = array();
		if ( $post_id > 0 ) {
			$taxonomies = array_values( array_filter( $settings->option_list( 'taxonomies' ), 'taxonomy_exists' ) );
			$names      = array() === $taxonomies ? array() : wp_get_object_terms( $post_id, $taxonomies, array( 'fields' => 'names' ) );
			if ( is_array( $names ) ) {
				$terms = array_slice( array_map( static fn ( $name ): string => self::text( (string) $name ), $names ), 0, 10 );
			}
		}
		$object = get_post_type_object( $type );
		$text   = self::text( '' !== trim( $excerpt ) ? $excerpt . ' ' . $content : $content );
		$shared = self::share( $text, $this->fields->values( $post_id, $type, $settings->option_list( 'meta_fields' ) ), $settings->text_length( self::TEXT_MAX ) );

		$state = array(
			'type'          => null === $object ? $type : strtolower( self::text( (string) $object->labels->singular_name ) ),
			'post_type'     => $type,
			'site_language' => str_replace( '_', '-', get_locale() ),
			'title'         => self::text( $title ),
			'current_terms' => array() === $terms ? null : $terms,
			'text'          => $shared['text'],
			'fields'        => array() === $shared['fields'] ? null : $shared['fields'],
		);
		return array_filter( $state, static fn ( $value ): bool => null !== $value && '' !== $value );
	}

	/**
	 * Shares the text length between the custom fields and the text: each
	 * field gets at most an equal share, limit / (fields + 1), and the text
	 * the rest, so the whole never exceeds the limit. Without fields, the
	 * text is cut at the limit as before.
	 *
	 * @param string                $text   Text.
	 * @param array<string, string> $fields Label => value.
	 * @param int                   $limit  Most characters in all.
	 * @return array{text: string, fields: array<string, string>}
	 */
	public static function share( string $text, array $fields, int $limit ): array {
		$limit = max( 0, $limit );
		$part  = intdiv( $limit, count( $fields ) + 1 );
		$used  = 0;
		$cut   = array();
		foreach ( $fields as $label => $value ) {
			$value = mb_substr( $value, 0, $part );
			if ( '' === $value ) {
				continue;
			}
			$used         += mb_strlen( $value );
			$cut[ $label ] = $value;
		}
		return array(
			'text'   => mb_substr( $text, 0, $limit - $used ),
			'fields' => $cut,
		);
	}

	/**
	 * Adds the term of a category to a post. False when the category is not a
	 * term of the chosen taxonomies.
	 *
	 * @param int    $post_id  Post identifier.
	 * @param string $category Category identifier (t{term_id}).
	 */
	private function add_term( int $post_id, string $category ): bool {
		$term = $this->term_of( $category );
		if ( null === $term || ! in_array( $term->taxonomy, $this->settings->get( $this )->option_list( 'taxonomies' ), true ) || ! is_object_in_taxonomy( (string) get_post_type( $post_id ), $term->taxonomy ) ) {
			return false;
		}
		$result = wp_set_object_terms( $post_id, array( $term->term_id ), $term->taxonomy, true );
		return ! is_wp_error( $result );
	}

	/**
	 * Publishes a post SortCapy held, if it is still pending. Publishing a post
	 * whose date is in the future schedules it, as core does.
	 *
	 * @param int $post_id Post identifier.
	 */
	private function release( int $post_id ): void {
		if ( '' === (string) get_post_meta( $post_id, self::HELD, true ) ) {
			return;
		}
		delete_post_meta( $post_id, self::HELD );
		if ( 'pending' !== get_post_status( $post_id ) ) {
			// A human already decided.
			return;
		}
		$this->guard->run(
			static fn () => wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'publish',
				)
			)
		);
	}

	/**
	 * The term behind a category identifier.
	 *
	 * @param string $category Category identifier (t{term_id}).
	 */
	public function term_of( string $category ): ?WP_Term {
		if ( 1 !== preg_match( '/^t(\d+)$/', $category, $match ) ) {
			return null;
		}
		$term = get_term( (int) $match[1] );
		return $term instanceof WP_Term ? $term : null;
	}

	/**
	 * Category identifier of a term.
	 *
	 * @param int $term_id Term identifier.
	 */
	public static function category_id( int $term_id ): string {
		return 't' . $term_id;
	}

	/**
	 * One term as a category. Below the top level ($path given), its name is
	 * the path from the top-level term: "Parent › Child".
	 *
	 * @param WP_Term   $term   Term.
	 * @param bool      $many   Whether several taxonomies are offered.
	 * @param string    $action assign or suggest.
	 * @param WP_Term[] $path   Terms from the top level down to $term.
	 */
	private function category_of( WP_Term $term, bool $many, string $action, array $path = array() ): Category {
		$name  = count( $path ) > 1 ? implode( ' › ', array_map( static fn ( WP_Term $step ): string => self::text( $step->name ), $path ) ) : self::text( $term->name );
		$label = $name;
		if ( $many ) {
			$taxonomy = get_taxonomy( $term->taxonomy );
			$label   .= ' (' . ( false === $taxonomy ? $term->taxonomy : self::text( (string) $taxonomy->labels->singular_name ) ) . ')';
		}
		$about = self::text( $term->description );
		return new Category(
			self::category_id( $term->term_id ),
			mb_substr( $label, 0, Category::LABEL_MAX ),
			mb_substr( $name . ': ' . ( '' === $about ? 'content about ' . self::text( $term->name ) . '.' : $about ), 0, Category::DESCRIPTION_MAX ),
			$action
		);
	}

	/**
	 * Whether a post type can be chosen: shown in wp-admin, public, not media.
	 *
	 * @param string $type Post type.
	 */
	private static function eligible_type( string $type ): bool {
		$object = get_post_type_object( $type );
		return null !== $object && $object->show_ui && $object->public && 'attachment' !== $type;
	}

	/**
	 * Matching key of a post created without an identifier (wp_insert_post()
	 * called directly with "publish").
	 *
	 * @param string $type   Post type.
	 * @param string $title  Title (unslashed).
	 * @param int    $author Author.
	 */
	private static function new_post_key( string $type, string $title, int $author ): string {
		return 'new:' . md5( $type . '|' . $title . '|' . $author );
	}

	/**
	 * Plain text.
	 *
	 * @param string $text Text.
	 */
	private static function text( string $text ): string {
		return CommentsSource::normalize( $text );
	}
}
