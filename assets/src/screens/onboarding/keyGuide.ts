/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { ProviderInfo } from '@/api/settings';

export interface GuideStep {
	text: string;
	/** Official page of the provider, opened in a new tab. */
	link?: { url: string; label: string };
}

/**
 * How to get a key, step by step, with the providers' official pages only
 * (checked on 7 November 2026). The key page itself comes from the server
 * (ProviderProfiles::key_url), so it stays in one place.
 *
 * @param provider Provider.
 */
export function keyGuide( provider: ProviderInfo ): GuideStep[] {
	if ( provider.id === 'openrouter' ) {
		return [
			{
				text: __(
					'Create a free OpenRouter account, or sign in.',
					'sortcapy'
				),
				link: {
					url: 'https://openrouter.ai',
					label: __( 'Open openrouter.ai', 'sortcapy' ),
				},
			},
			{
				text: __(
					'Add a few dollars of credit: one dollar sorts tens of thousands of comments.',
					'sortcapy'
				),
				link: {
					url: 'https://openrouter.ai/settings/credits',
					label: __( 'Open the Credits page', 'sortcapy' ),
				},
			},
			{
				text: __(
					'Create an API key named “SortCapy” and copy it: OpenRouter shows it only once.',
					'sortcapy'
				),
				link: {
					url: provider.key_url,
					label: __( 'Open the Keys page', 'sortcapy' ),
				},
			},
		];
	}
	if ( provider.id === 'typesafe' ) {
		return [
			{
				text: __(
					'TypeSafe makes Jev. If new sign-ups are paused, choose OpenRouter or Vercel instead: same model, same price.',
					'sortcapy'
				),
				link: {
					url: 'https://typesafe.ai',
					label: __( 'Open typesafe.ai', 'sortcapy' ),
				},
			},
			{
				text: __(
					'In the TypeSafe console, create an API key and copy it.',
					'sortcapy'
				),
				link: {
					url: provider.key_url,
					label: __( 'Open the TypeSafe console', 'sortcapy' ),
				},
			},
		];
	}
	return [
		{
			text: __( 'Create a Vercel account, or sign in.', 'sortcapy' ),
			link: {
				url: 'https://vercel.com/signup',
				label: __( 'Open vercel.com', 'sortcapy' ),
			},
		},
		{
			text: __(
				'In your Vercel dashboard, open AI Gateway, then API Keys, and create a key. Vercel’s guide shows where.',
				'sortcapy'
			),
			link: {
				url: provider.key_url,
				label: __( 'Open Vercel’s guide', 'sortcapy' ),
			},
		},
		{
			text: __( 'Copy the key: Vercel shows it only once.', 'sortcapy' ),
		},
	];
}
