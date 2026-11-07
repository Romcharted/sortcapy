<?php
/**
 * Posts, custom post types and taxonomies Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Posts;

use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\Decision;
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
 * Every term of the chosen taxonomies is an option of the Choice question
 * (`t{term_id}`, the most used first, at most 19), plus "none". Adding or
 * renaming a term changes the questions, hence prompt_version: feedback stays
 * grouped by the version of the questions it was given for.
 *
 * Terms are only ever added: SortCapy never removes a term a human chose.
 */
class PostsSource extends Source {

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
	 */
	public function __construct(
		private SourceSettingsStore $settings,
		private MetaMirror $meta,
		private ReviewGuard $guard,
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
	 * Source API 1.2: needs settings_fields(), derived categories, after_store().
	 */
	public function min_core_version(): string {
		return '1.2';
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
				'post_type'  => 'post',
				'taxonomies' => array( 'category' ),
				'mode'       => 'suggest',
				'hold'       => false,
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
			new Field( 'taxonomies', Field::MULTISELECT, __( 'Taxonomies', 'sortcapy' ), __( 'Their terms are the options Jev chooses from (the 19 most used).', 'sortcapy' ), array( 'category' ), $taxonomies, 'post_type' ),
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

		$key = md5( (string) wp_json_encode( array( $type, $taxonomies, $action, wp_cache_get_last_changed( 'terms' ) ) ) );
		if ( isset( $this->memo[ $key ] ) ) {
			return $this->memo[ $key ];
		}

		$categories = array();
		if ( array() !== $taxonomies ) {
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
		}
		$categories[] = new Category( self::NONE, __( 'None of these', 'sortcapy' ), 'None of the other options fits this content.', 'none' );

		$this->memo[ $key ] = $categories;
		return $categories;
	}

	/**
	 * Instructions of the Choice question.
	 */
	public function instructions(): string {
		return 'Choose the term that best describes this content published on a website.';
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
		if ( $post_id > 0 && ( in_array( get_post_status( $post_id ), array( 'publish', 'future', 'private' ), true ) || $this->meta->read( 'post', $post_id )['decision_id'] > 0 ) ) {
			// Only the first publication is classified.
			return null;
		}

		$field  = static fn ( string $key ): string => isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? wp_unslash( (string) $data[ $key ] ) : '';
		$title  = $field( 'post_title' );
		$author = (int) ( $data['post_author'] ?? 0 );

		return new Item(
			$this->state( $type, $title, $field( 'post_excerpt' ), $field( 'post_content' ), $post_id, $settings ),
			$post_id > 0 ? 'post:' . $post_id : self::new_post_key( $type, $title, $author ),
			0,
			false,
			array( 'may_hold' => $settings->option_bool( 'hold' ) && ! current_user_can( 'edit_others_posts' ) )
		);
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
	 * Asynchronous decision (outage recheck or "Reclassify"): adds the term in
	 * "Add" mode at or above the automatic threshold, and publishes a post that
	 * was held only because SortCapy could not decide.
	 *
	 * @param Decision $decision Decision.
	 * @param Item     $item     Item from load().
	 */
	public function apply_later( Decision $decision, Item $item ): ?string {
		$action = $this->target( $decision );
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

		$state = array(
			'type'          => null === $object ? $type : strtolower( self::text( (string) $object->labels->singular_name ) ),
			'post_type'     => $type,
			'site_language' => str_replace( '_', '-', get_locale() ),
			'title'         => self::text( $title ),
			'current_terms' => array() === $terms ? null : $terms,
			'text'          => mb_substr( $text, 0, $settings->option_int( Field::TEXT_LENGTH, self::TEXT_MAX ) ),
		);
		return array_filter( $state, static fn ( $value ): bool => null !== $value && '' !== $value );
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
	 * One term as a category.
	 *
	 * @param WP_Term $term   Term.
	 * @param bool    $many   Whether several taxonomies are offered.
	 * @param string  $action assign or suggest.
	 */
	private function category_of( WP_Term $term, bool $many, string $action ): Category {
		$name  = self::text( $term->name );
		$label = $name;
		if ( $many ) {
			$taxonomy = get_taxonomy( $term->taxonomy );
			$label   .= ' (' . ( false === $taxonomy ? $term->taxonomy : self::text( (string) $taxonomy->labels->singular_name ) ) . ')';
		}
		$about = self::text( $term->description );
		return new Category(
			self::category_id( $term->term_id ),
			mb_substr( $label, 0, Category::LABEL_MAX ),
			mb_substr( $name . ': ' . ( '' === $about ? 'content about ' . $name . '.' : $about ), 0, Category::DESCRIPTION_MAX ),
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
