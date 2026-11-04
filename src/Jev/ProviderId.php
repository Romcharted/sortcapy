<?php
/**
 * Provider identifiers.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * The three services that serve Jev with the same POST /v1/systemone body.
 */
enum ProviderId: string {

	case TypeSafe   = 'typesafe';
	case OpenRouter = 'openrouter';
	case Vercel     = 'vercel';

	/**
	 * Every identifier, as strings.
	 *
	 * @return list<string>
	 */
	public static function values(): array {
		return array_map( static fn ( self $id ): string => $id->value, self::cases() );
	}
}
