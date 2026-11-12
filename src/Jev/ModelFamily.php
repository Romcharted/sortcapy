<?php
/**
 * Decision model families.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * Models that take the same System One request (a state and typed questions)
 * and return the same answers. A new family only needs a ModelFamily case and
 * its Model entries in ProviderProfiles.
 */
enum ModelFamily: string {

	/**
	 * TypeSafe's Jev.
	 */
	case Jev = 'jev';

	/**
	 * Cloudflare's Clef.
	 */
	case Clef = 'clef';

	/**
	 * Google's Gemini Decision, on the Decisions API (Google AI Studio) and on
	 * the TypeSafe-compatible endpoints of OpenRouter and Vercel.
	 */
	case GeminiDecision = 'gemini_decision';

	/**
	 * The default text model of the site's WordPress AI connector: a
	 * generative model asked for JSON (Providers\WpAiClientProvider).
	 */
	case Connector = 'connector';

	/**
	 * Display name (a brand, not translated). Static because
	 * PHPCompatibility does not yet understand $this in enums.
	 *
	 * @param ModelFamily $family Family.
	 */
	public static function label( ModelFamily $family ): string {
		return match ( $family ) {
			self::Jev            => 'Jev',
			self::Clef           => 'Clef',
			self::GeminiDecision => 'Gemini Decision',
			self::Connector      => 'WordPress AI connector',
		};
	}
}
