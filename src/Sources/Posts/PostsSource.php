<?php
/**
 * Posts, custom post types and taxonomies Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Posts;

use SortCapy\Editor\SuggestLimits;
use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Field;
use SortCapy\Sources\Images\ImageRef;
use SortCapy\Sources\Item;
use SortCapy\Sources\SourceSettings;

/**
 * Files new content of the post type the owner chose in the terms of the
 * taxonomies they chose (categories, tags, custom taxonomies). Everything
 * else (term choice, custom fields, deferred classification, review, bulk) is
 * shared with the Products Source in TermsSource.
 *
 * With WooCommerce active, products are left to the Products Source: the
 * `product` type is not offered here, so that a product is never classified
 * twice. With bbPress active, forums, topics and replies are not offered
 * either: the Forums Source moderates topics and replies.
 */
class PostsSource extends TermsSource {

	/**
	 * Setting of the block editor panel (lot 20.4).
	 */
	public const EDITOR = 'editor';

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
	 * The post type the owner chose.
	 *
	 * @param SourceSettings $settings Settings.
	 */
	public function post_type( SourceSettings $settings ): string {
		return $settings->option_string( 'post_type' );
	}

	/**
	 * Posts can have a featured image (Source API 1.10).
	 */
	public function supports_images(): bool {
		return true;
	}

	/**
	 * The featured image only (owner decision of 2026-11-13): the images in
	 * the content are not sent.
	 *
	 * @param Item $item Item from load().
	 * @return list<ImageRef>
	 */
	public function images( Item $item ): array {
		$id  = $item->object_id > 0 ? (int) get_post_thumbnail_id( $item->object_id ) : 0;
		$ref = $id > 0 ? ImageRef::from_attachment( $id ) : null;
		return null === $ref ? array() : array( $ref );
	}

	/**
	 * After the images pass: a term is added as after any background
	 * decision (apply_later()); the term the text decision added stays.
	 *
	 * @param Decision $decision Decision with images.
	 * @param Item     $item     Item from load().
	 */
	public function apply_images( Decision $decision, Item $item ): ?string {
		return $this->apply_later( $decision, $item );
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
				self::EDITOR  => true,
			)
		);
	}

	/**
	 * Whether the SortCapy panel of the block editor suggests terms (lot 20.4).
	 *
	 * @param SourceSettings $settings Settings.
	 */
	public function suggests_in_editor( SourceSettings $settings ): bool {
		return $settings->enabled && $settings->option_bool( self::EDITOR );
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
			self::term_choice_field(),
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
			self::mode_field(),
			new Field( 'hold', Field::TOGGLE, __( 'Hold for review', 'sortcapy' ), __( 'When SortCapy is not sure, content published by authors and contributors is saved as "Pending" for an editor. Editors and administrators are never held.', 'sortcapy' ), false ),
			new Field( self::EDITOR, Field::TOGGLE, __( 'Suggest in the editor', 'sortcapy' ), SuggestLimits::describe(), true ),
			Field::text_length( self::TEXT_MAX ),
		);
	}

	/**
	 * Whether a post type can be chosen: shown in wp-admin, public, not media,
	 * not a WooCommerce product (the Products Source files those) and not a
	 * bbPress forum, topic or reply (the Forums Source moderates them).
	 *
	 * @param string $type Post type.
	 */
	private static function eligible_type( string $type ): bool {
		$object = get_post_type_object( $type );
		return null !== $object && $object->show_ui && $object->public && 'attachment' !== $type
			&& ! ( 'product' === $type && class_exists( 'WooCommerce' ) )
			&& ! ( in_array( $type, array( 'forum', 'topic', 'reply' ), true ) && function_exists( 'bbp_get_topic_post_type' ) );
	}
}
