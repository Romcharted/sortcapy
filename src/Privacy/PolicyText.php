<?php
/**
 * Suggested privacy policy text.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Privacy;

use SortCapy\Jev\ProviderProfiles;
use SortCapy\Settings\Settings;
use SortCapy\Sources\Images\SourceImages;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;

/**
 * Adds a section to Settings > Privacy > Policy Guide: what SortCapy sends,
 * to whom, and how long it keeps what it stores. The site owner copies it
 * into their policy and adapts it.
 */
final class PolicyText {

	/**
	 * Builds the text.
	 *
	 * @param Settings            $settings Settings (provider, retention).
	 * @param ProviderProfiles    $profiles Providers.
	 * @param Registry            $registry Sources.
	 * @param SourceSettingsStore $sources  Source settings (which send images).
	 */
	public function __construct(
		private Settings $settings,
		private ProviderProfiles $profiles,
		private Registry $registry,
		private SourceSettingsStore $sources,
	) {
	}

	/**
	 * Names of the available Sources whose "Send images" option is on.
	 *
	 * @return list<string>
	 */
	private function image_sources(): array {
		$labels = array();
		foreach ( $this->registry->all() as $source ) {
			if ( $this->registry->is_available( $source ) && SourceImages::enabled( $source, $this->sources->get( $source ) ) ) {
				$labels[] = $source->label();
			}
		}
		return $labels;
	}

	/**
	 * Registers the text (on admin_init).
	 */
	public function register(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( __( 'SortCapy', 'sortcapy' ), wp_kses_post( $this->content() ) );
		}
	}

	/**
	 * The suggested text, as HTML.
	 */
	public function content(): string {
		$retention = $this->settings->retention();
		$profile   = $this->profiles->get( $this->settings->provider() );

		$feedback = 0 === $retention->feedback_days
			? __( 'Corrections made by moderators are kept without a time limit: they hold no text and no personal data, and help tune the filter.', 'sortcapy' )
			: sprintf(
				/* translators: %d: number of days. */
				_n( 'Corrections made by moderators are deleted after %d day.', 'Corrections made by moderators are deleted after %d days.', $retention->feedback_days, 'sortcapy' ),
				$retention->feedback_days
			);

		$paragraphs = array(
			'<strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'sortcapy' ) . '</strong> ' . esc_html__( 'This site uses SortCapy to sort comments, messages sent through its forms, new accounts and posts with an artificial intelligence model.', 'sortcapy' ),
			sprintf(
				/* translators: 1: provider name, 2: link to the provider's privacy policy. */
				esc_html__( 'When you post a comment, send a message or create an account, its text is sent to %1$s to decide whether it is spam or which category it belongs to. Your e-mail address, IP address and browser details are not sent, and form fields that identify you (name, e-mail, phone, address) are replaced with a placeholder. See the privacy policy of %1$s: %2$s.', 'sortcapy' ),
				esc_html( $profile->label ),
				'<a href="' . esc_url( $profile->privacy_url ) . '">' . esc_html( $profile->privacy_url ) . '</a>'
			),
			sprintf(
				/* translators: 1: number of days the raw answers are kept, 2: number of days the decisions are kept. */
				esc_html__( 'The site keeps the decision (category, confidence and model), never your text. The detailed answer of the model is deleted after %1$d days and the decision after %2$d days.', 'sortcapy' ),
				$retention->raw_days,
				$retention->decision_days
			) . ' ' . esc_html( $feedback ),
			esc_html__( 'You can ask for an export or the erasure of these decisions with the personal data tools of this site.', 'sortcapy' ),
		);

		// Images, once the owner turned them on for a Source (lot 20.3).
		$images = $this->image_sources();
		if ( array() !== $images ) {
			array_splice(
				$paragraphs,
				2,
				0,
				array(
					sprintf(
						/* translators: %s: list of sources, e.g. "WooCommerce product reviews, Posts and custom post types". */
						esc_html__( 'For %s, the images that come with an item (the photos of a product review, the featured image of a post, image files sent with a form) are sent too, to a model that reads images: resized, and without their metadata (camera details, location). The site does not keep them: it records only how many were sent.', 'sortcapy' ),
						esc_html( wp_sprintf_l( '%l', $images ) )
					),
				)
			);
		}

		// A shadow model at another provider reads part of the texts too
		// (lot 20.2): name it, next to the first one.
		$shadow = $this->settings->shadow();
		if ( $shadow->enabled && null !== $shadow->provider && $shadow->provider !== $profile->id ) {
			$second = $this->profiles->get( $shadow->provider );
			array_splice(
				$paragraphs,
				2,
				0,
				array(
					sprintf(
						/* translators: 1: provider name, 2: link to the provider's privacy policy. */
						esc_html__( 'To compare two models before changing, the site also sends part of these texts to %1$s, in the background. That second model decides nothing, and the same rules apply: no e-mail address, IP address or browser details. See the privacy policy of %1$s: %2$s.', 'sortcapy' ),
						esc_html( $second->label ),
						'<a href="' . esc_url( $second->privacy_url ) . '">' . esc_html( $second->privacy_url ) . '</a>'
					),
				)
			);
		}

		return '<p>' . implode( '</p><p>', $paragraphs ) . '</p>';
	}
}
