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
	 * Every identifier, as strings.
	 *
	 * @return list<string>
	 */
	public static function values(): array {
		return array_map( static fn ( self $id ): string => $id->value, self::cases() );
	}
}
