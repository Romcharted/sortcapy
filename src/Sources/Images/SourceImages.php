<?php
/**
 * The "Send images" option of a Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Images;

use SortCapy\Jev\Model;
use SortCapy\Sources\Field;
use SortCapy\Sources\Item;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use SortCapy\Sources\SourceSettingsStore;

/**
 * Text by default; images only when the site owner turns them on for a
 * Source, resized and without metadata (owner decision of 2026-11-13,
 * lot 20.3). Three fields, added by Source::all_settings_fields() to a Source that has
 * images: the switch (off), how many images per item (1) and their longest
 * side (768 pixels). The images go only to a model that reads them
 * (Model::$images); with any other model the switch is greyed in the
 * settings and the text goes alone.
 */
final class SourceImages {

	public const FIELD      = 'images';
	public const FIELD_MAX  = 'images_max';
	public const FIELD_SIDE = 'images_side';

	public const DEFAULT_MAX  = 1;
	public const DEFAULT_SIDE = 768;

	/**
	 * Longest sides offered, in pixels.
	 */
	public const SIDES = array( 512, 768, 1024 );

	/**
	 * Filter: attachment IDs to send as an item's images, for a photo plugin
	 * SortCapy does not read itself.
	 */
	public const FILTER = 'sortcapy_item_images';

	/**
	 * Most images an item may point to before preparation.
	 */
	private const MAX_REFS = 10;

	/**
	 * Builds the service.
	 *
	 * @param SourceSettingsStore $settings Source settings.
	 * @param ImagePreparer       $preparer Image preparation.
	 */
	public function __construct(
		private SourceSettingsStore $settings,
		private ImagePreparer $preparer,
	) {
	}

	/**
	 * The three fields.
	 *
	 * @return list<Field>
	 */
	public static function fields(): array {
		return array(
			new Field(
				self::FIELD,
				Field::TOGGLE,
				__( 'Send images to the model', 'sortcapy' ),
				__( 'Also send the item\'s images to a model that reads them, resized and without their metadata (EXIF, location). Each image costs input tokens. Off: the text goes alone.', 'sortcapy' ),
				false
			),
			new Field(
				self::FIELD_MAX,
				Field::NUMBER,
				__( 'Images per item', 'sortcapy' ),
				__( 'The first images of each item, from 1 to 4. The rest are not sent.', 'sortcapy' ),
				self::DEFAULT_MAX,
				array(),
				null,
				1,
				4
			),
			new Field(
				self::FIELD_SIDE,
				Field::SELECT,
				__( 'Image size', 'sortcapy' ),
				__( 'Longest side of each image sent. Smaller images cost less; the model may read less detail.', 'sortcapy' ),
				(string) self::DEFAULT_SIDE,
				array_map(
					static fn ( int $side ): array => array(
						'value' => (string) $side,
						/* translators: %s: a number of pixels. */
						'label' => sprintf( __( '%s px', 'sortcapy' ), number_format_i18n( $side ) ),
					),
					self::SIDES
				)
			),
		);
	}

	/**
	 * Whether a Source sends images (it has some, and the option is on).
	 *
	 * @param Source         $source   Source.
	 * @param SourceSettings $settings Its settings.
	 */
	public static function enabled( Source $source, SourceSettings $settings ): bool {
		return $source->supports_images() && $settings->option_bool( self::FIELD );
	}

	/**
	 * Images per item.
	 *
	 * @param SourceSettings $settings Settings.
	 */
	public static function max( SourceSettings $settings ): int {
		return max( 1, min( 4, $settings->option_int( self::FIELD_MAX, self::DEFAULT_MAX ) ) );
	}

	/**
	 * Longest side, in pixels.
	 *
	 * @param SourceSettings $settings Settings.
	 */
	public static function side( SourceSettings $settings ): int {
		$side = (int) $settings->option_string( self::FIELD_SIDE );
		return in_array( $side, self::SIDES, true ) ? $side : self::DEFAULT_SIDE;
	}

	/**
	 * Whether this Source's items go with their images now.
	 *
	 * @param Source $source Source.
	 */
	public function wanted( Source $source ): bool {
		return self::enabled( $source, $this->settings->get( $source ) );
	}

	/**
	 * The item with its images, when the Source sends them: the Source's own,
	 * then the attachments of the `sortcapy_item_images` filter.
	 *
	 * @param Source $source Source.
	 * @param Item   $item   Item.
	 */
	public function attach( Source $source, Item $item ): Item {
		if ( ! $this->wanted( $source ) ) {
			return $item;
		}

		$refs = $source->images( $item );
		/**
		 * Filters the attachments sent as an item's images, for a photo plugin
		 * SortCapy does not read itself. Only image attachments of the Media
		 * Library are read; anything else is ignored.
		 *
		 * @param list<int> $attachment_ids Attachment IDs (none by default).
		 * @param string    $source_id      Source identifier.
		 * @param int       $object_id      Object identifier (0 before it is stored).
		 */
		$extra = apply_filters( 'sortcapy_item_images', array(), $source->id(), $item->object_id );
		foreach ( is_array( $extra ) ? $extra : array() as $id ) {
			$ref = is_numeric( $id ) ? ImageRef::from_attachment( (int) $id ) : null;
			if ( null !== $ref ) {
				$refs[] = $ref;
			}
		}

		$unique = array();
		foreach ( $refs as $ref ) {
			$unique[ $ref->path ] = $ref;
		}
		return $item->with_images( array_slice( array_values( $unique ), 0, self::MAX_REFS ) );
	}

	/**
	 * The item's images prepared for a model, within the Source's settings.
	 *
	 * @param Source $source Source.
	 * @param Item   $item   Item (with its images from attach()).
	 * @param Model  $model  Model the request goes to.
	 */
	public function prepare( Source $source, Item $item, Model $model ): PreparedSet {
		if ( array() === $item->images ) {
			return new PreparedSet();
		}
		$settings = $this->settings->get( $source );
		return $this->preparer->prepare_all( $item->images, $model->images, self::max( $settings ), self::side( $settings ) );
	}

	/**
	 * What one image adds with a model, in a sentence for the settings: the
	 * mean measured on the Source's decisions of the last 30 days when there
	 * are some, else the provider's figure at this size.
	 *
	 * @param Model      $model    Model.
	 * @param float      $price    USD per million input tokens.
	 * @param int        $side     Longest side, in pixels.
	 * @param float|null $measured Measured input tokens per image, if any.
	 */
	public static function cost_text( Model $model, float $price, int $side, ?float $measured ): string {
		$tokens = null !== $measured && $measured > 0 ? (int) round( $measured ) : $model->images->tokens_for( $side );
		if ( null === $tokens ) {
			return sprintf(
				/* translators: %s: model name. */
				__( '%s does not publish what an image costs: it will show here after the first items.', 'sortcapy' ),
				$model->label
			);
		}
		$per_thousand = $tokens * $price / 1000;
		return sprintf(
			/* translators: 1: number of tokens, 2: model name, 3: cost in US dollars, 4: "measured" or "documented". */
			__( 'Each image adds about %1$s input tokens with %2$s: about $%3$s per 1,000 images (%4$s).', 'sortcapy' ),
			number_format_i18n( $tokens ),
			$model->label,
			number_format_i18n( $per_thousand, $per_thousand < 0.01 ? 4 : 3 ),
			null !== $measured && $measured > 0 ? __( 'measured on this site', 'sortcapy' ) : __( 'provider\'s figure', 'sortcapy' )
		);
	}
}
