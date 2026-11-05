<?php
/**
 * The provider catalogue.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * The three supported providers. Base URLs and model identifiers come from
 * the providers' own documentation (see docs/architecture.md) and are not
 * filterable: a filter would let any code redirect the API key elsewhere.
 * Only versioned model identifiers are listed; aliases such as jev-latest
 * move between releases and would silently change calibrated answers.
 */
final class ProviderProfiles {

	/**
	 * Built profiles, keyed by identifier.
	 *
	 * @var array<string, ProviderProfile>|null
	 */
	private ?array $profiles = null;

	/**
	 * Every profile, keyed by identifier, in display order.
	 *
	 * @return array<string, ProviderProfile>
	 */
	public function all(): array {
		if ( null === $this->profiles ) {
			$this->profiles = array();
			foreach ( $this->build() as $profile ) {
				$this->profiles[ $profile->id->value ] = $profile;
			}
		}
		return $this->profiles;
	}

	/**
	 * One profile.
	 *
	 * @param ProviderId $id Identifier.
	 */
	public function get( ProviderId $id ): ProviderProfile {
		return $this->all()[ $id->value ];
	}

	/**
	 * The profile list.
	 *
	 * @return list<ProviderProfile>
	 */
	private function build(): array {
		return array(
			new ProviderProfile(
				ProviderId::OpenRouter,
				'OpenRouter',
				'https://openrouter.ai/api',
				array( 'typesafe/jev-1.14', 'typesafe/jev-1.13' ),
				'SORTCAPY_OPENROUTER_API_KEY',
				'https://openrouter.ai/settings/keys',
				'https://openrouter.ai/docs/guides/privacy/data-collection'
			),
			new ProviderProfile(
				ProviderId::TypeSafe,
				'TypeSafe',
				'https://api.typesafe.ai',
				array( 'jev-1.14.0', 'jev-1.13.0' ),
				'SORTCAPY_TYPESAFE_API_KEY',
				'https://console.typesafe.ai/keys',
				'https://typesafe.ai/legal/privacy-policy'
			),
			new ProviderProfile(
				ProviderId::Vercel,
				'Vercel AI Gateway',
				'https://ai-gateway.vercel.sh/typesafe',
				array( 'typesafe-ai/jev-1.14.0' ),
				'SORTCAPY_VERCEL_API_KEY',
				'https://vercel.com/docs/ai-gateway/authentication-and-byok',
				'https://vercel.com/docs/ai-gateway/security-and-compliance/zdr'
			),
		);
	}
}
