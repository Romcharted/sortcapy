<?php
/**
 * Provider identifiers.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * The services SortCapy can send a System One request to.
 */
enum ProviderId: string {

	case TypeSafe   = 'typesafe';
	case OpenRouter = 'openrouter';
	case Vercel     = 'vercel';
	case Cloudflare = 'cloudflare';

	/**
	 * Google AI Studio (Gemini API), for Gemini Decision (lot 20.1).
	 */
	case Google = 'google';

	/**
	 * The site's own WordPress AI connector (WordPress 7.0+, lot 18): no
	 * SortCapy key, used only once the owner turns it on.
	 */
	case WpAiClient = 'wp_ai_client';

	/**
	 * Every identifier, as strings.
	 *
	 * @return list<string>
	 */
	public static function values(): array {
		return array_map( static fn ( self $id ): string => $id->value, self::cases() );
	}
}
