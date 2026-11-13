<?php
/**
 * Where an image goes in a request.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * Each provider documents its own place for an image (checked on 2026-11-13,
 * see docs/architecture.md, "Lot 20.3 building blocks"). Images are always
 * sent as base64 bytes, never as a URL.
 */
enum ImageEncoding: string {

	/**
	 * TypeSafe's shape: a top-level `assets` map keyed by reference, each
	 * reference written in `state` (https://docs.typesafe.ai/images). Jev on
	 * TypeSafe, OpenRouter and Cloudflare (`input.assets`).
	 */
	case TypeSafeAssets = 'typesafe_assets';

	/**
	 * OpenRouter's Decisions shape for every model but Jev: `state` is an
	 * array of plain strings and `image_url` parts with a base64 data URL,
	 * at its top level only
	 * (https://openrouter.ai/docs/guides/community/multimodal-decisions).
	 */
	case StateParts = 'state_parts';

	/**
	 * Clef on Cloudflare: a top-level `images` array of data URLs, read
	 * before the state (https://developers.cloudflare.com/workers-ai/models/clef/).
	 */
	case CloudflareImages = 'cloudflare_images';

	/**
	 * Google's Decisions API: `input` is a list of `text` and `image` blocks
	 * (https://aistudio.google.com/docs/decisions-api#input).
	 */
	case GoogleBlocks = 'google_blocks';
}
