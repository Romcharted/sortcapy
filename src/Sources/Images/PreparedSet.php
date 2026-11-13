<?php
/**
 * The images prepared for one request.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Images;

use SortCapy\Jev\PreparedImage;

/**
 * What ImagePreparer::prepare_all() kept, and why an image was left out
 * (the first reason met), so the decision can say "2 images sent" and why
 * a third one was not.
 */
final class PreparedSet {

	/**
	 * Builds the set.
	 *
	 * @param PreparedImage[] $images Images to send.
	 * @phpstan-param list<PreparedImage> $images
	 * @param string|null     $note   Why an image of the item was not sent (an ImagePreparer::SKIP_ code).
	 */
	public function __construct(
		public readonly array $images = array(),
		public readonly ?string $note = null,
	) {
	}

	/**
	 * Images sent.
	 */
	public function count(): int {
		return count( $this->images );
	}
}
