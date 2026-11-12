<?php
/**
 * Request shapes.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * How a provider wants the decision body: the System One body as is, wrapped
 * in `input`, or Google's Decisions API body.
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

	/**
	 * `{model, input, questions}`: Google's Decisions API
	 * (https://aistudio.google.com/docs/decisions-api). `input` is text, so a
	 * JSON state is sent serialised; a yes/no question's criteria are named
	 * `true_description` and `false_description`; question keys match
	 * `[A-Za-z0-9_-]{1,64}`.
	 */
	case GoogleDecisions = 'google_decisions';
}
