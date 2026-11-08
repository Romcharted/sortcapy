<?php
/**
 * Request shapes.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * How a provider wants the System One body: as is, or wrapped in `input`.
 */
enum RequestShape: string {

	/**
	 * `{model, state, questions}`: TypeSafe, OpenRouter, Vercel, and Clef on
	 * Cloudflare.
	 */
	case Native = 'native';

	/**
	 * `{model, input: {state, questions}}`: third-party models on Cloudflare's
	 * universal `/ai/run` endpoint (Jev).
	 */
	case Wrapped = 'wrapped';
}
