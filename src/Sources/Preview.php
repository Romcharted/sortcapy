<?php
/**
 * What the review queue shows about an object.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources;

/**
 * A short, plain-text description of a stored object for wp-admin: never sent
 * to Jev, only shown to users who can review it.
 */
final class Preview {

	/**
	 * Longest excerpt, in characters.
	 */
	public const EXCERPT_MAX = 280;

	/**
	 * Builds a preview.
	 *
	 * @param string $title   What the object is attached to (for comments, the post title).
	 * @param string $excerpt Start of the text.
	 * @param string $author  Who wrote it, as shown in wp-admin.
	 * @param string $url     Edit screen of the object, empty if none.
	 * @param string $state   Current state of the object, translated (Pending, Approved, Spam…).
	 */
	public function __construct(
		public readonly string $title,
		public readonly string $excerpt,
		public readonly string $author = '',
		public readonly string $url = '',
		public readonly string $state = '',
	) {
	}

	/**
	 * Cuts a text to EXCERPT_MAX characters, on a word when possible.
	 *
	 * @param string $text Plain text.
	 */
	public static function excerpt( string $text ): string {
		if ( mb_strlen( $text ) <= self::EXCERPT_MAX ) {
			return $text;
		}
		$cut   = mb_substr( $text, 0, self::EXCERPT_MAX );
		$space = mb_strrpos( $cut, ' ' );
		return rtrim( false !== $space && $space > self::EXCERPT_MAX / 2 ? mb_substr( $cut, 0, $space ) : $cut ) . '…';
	}

	/**
	 * Array form, for REST. The URL becomes a link in SortCapy > To review: a
	 * Source of another plugin may build it, so only http and https pass.
	 *
	 * @return array{title: string, excerpt: string, author: string, url: string, state: string}
	 */
	public function to_array(): array {
		return array(
			'title'   => $this->title,
			'excerpt' => $this->excerpt,
			'author'  => $this->author,
			'url'     => '' === $this->url ? '' : esc_url_raw( $this->url, array( 'http', 'https' ) ),
			'state'   => $this->state,
		);
	}
}
