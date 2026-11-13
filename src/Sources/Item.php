<?php
/**
 * What a Source asks Jev about.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

/**
 * Built by Source::extract() from hook arguments or by Source::load() from a
 * stored object.
 *
 * - state:       exactly what is sent to Jev (minimal: no e-mail, IP or user
 *                agent). Empty in the post stage, where nothing is sent.
 * - correlation: a key the Source computes identically in the pre and post
 *                stages, so the core can attach the pre-stage decision to the
 *                object created afterwards.
 * - object_id:   0 until the object exists.
 * - trusted:     the author may never be blocked (a moderator, for comments);
 *                the core skips the call entirely.
 * - context:     private data the Source passes to its own apply().
 * - images:      local image files sent with the state to a model that reads
 *                images, when the Source's "Send images" option is on
 *                (lot 20.3; SourceImages::attach()).
 */
final class Item {

	/**
	 * Builds an item.
	 *
	 * @param array<string, mixed> $state       State sent to Jev.
	 * @param string               $correlation Pre/post matching key.
	 * @param int                  $object_id   Object identifier, 0 before it exists.
	 * @param bool                 $trusted     Never classify.
	 * @param array<string, mixed> $context     Source-private data.
	 * @param ImageRef[]           $images      Local images.
	 * @phpstan-param list<\SortCapy\Sources\Images\ImageRef> $images
	 */
	public function __construct(
		public readonly array $state,
		public readonly string $correlation,
		public readonly int $object_id = 0,
		public readonly bool $trusted = false,
		public readonly array $context = array(),
		public readonly array $images = array(),
	) {
	}

	/**
	 * Copy with images.
	 *
	 * @param ImageRef[] $images Local images.
	 * @phpstan-param list<\SortCapy\Sources\Images\ImageRef> $images
	 */
	public function with_images( array $images ): self {
		return new self( $this->state, $this->correlation, $this->object_id, $this->trusted, $this->context, $images );
	}

	/**
	 * SHA-256 of the state: identifies what was sent without storing it.
	 * Images are not part of it: the shadow model and the duplicate checks
	 * compare the text, which every model reads.
	 */
	public function hash(): string {
		return hash( 'sha256', (string) wp_json_encode( $this->state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}
}
