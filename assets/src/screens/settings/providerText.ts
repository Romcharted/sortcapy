/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { ProviderId } from '@/api/settings';

/**
 * One-line pitch of each provider, shown under its name.
 * @param id
 */
export function providerDescription( id: ProviderId ): string {
	switch ( id ) {
		case 'openrouter':
			return __(
				'Jev or Gemini Decision 1 with one OpenRouter key, no waitlist. Billed to your OpenRouter credit.',
				'sortcapy'
			);
		case 'typesafe':
			return __(
				'Direct access from TypeSafe, the makers of Jev. Sign-ups may be limited.',
				'sortcapy'
			);
		case 'vercel':
			return __(
				'Jev or Gemini Decision 1 through Vercel AI Gateway, with the gateway credit of your Vercel team.',
				'sortcapy'
			);
		case 'cloudflare':
			return __(
				'Jev, or Cloudflare’s own Clef models, with a Cloudflare API token and your account ID.',
				'sortcapy'
			);
		case 'google':
			return __(
				'Gemini Decision 1 directly from Google, with a Gemini API key. Use a project with billing turned on.',
				'sortcapy'
			);
	}
}
