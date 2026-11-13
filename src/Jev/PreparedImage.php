<?php
/**
 * One image ready to be sent.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * An image re-encoded by SortCapy (Sources\Images\ImagePreparer): upright,
 * resized, without metadata, in a type the model reads. It lives in memory
 * only, for one request; it is never stored, queued or logged.
 */
final class PreparedImage {

	/**
	 * Builds the image.
	 *
	 * @param string $mime   image/jpeg, image/png or image/webp.
	 * @param string $bytes  Encoded file.
	 * @param int    $width  Width in pixels.
	 * @param int    $height Height in pixels.
	 */
	public function __construct(
		public readonly string $mime,
		private string $bytes,
		public readonly int $width,
		public readonly int $height,
	) {
	}

	/**
	 * Standard base64 of the file, without a data: prefix.
	 */
	public function base64(): string {
		return base64_encode( $this->bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The providers take images as base64 (no obfuscation).
	}

	/**
	 * Base64 data URL.
	 */
	public function data_url(): string {
		return 'data:' . $this->mime . ';base64,' . $this->base64();
	}

	/**
	 * TypeSafe's `format`: jpg or png.
	 */
	public function format(): string {
		return 'image/png' === $this->mime ? 'png' : 'jpg';
	}

	/**
	 * Size of the file in bytes.
	 */
	public function size(): int {
		return strlen( $this->bytes );
	}

	/**
	 * Keeps the bytes out of var_dump() and logs.
	 *
	 * @return array<string, int|string>
	 */
	public function __debugInfo(): array {
		return array(
			'mime'   => $this->mime,
			'width'  => $this->width,
			'height' => $this->height,
			'bytes'  => $this->size(),
		);
	}
}
