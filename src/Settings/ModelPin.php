<?php
/**
 * Keeps the model of a site already in use when the default changes.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Settings;

use SortCapy\Stats\ModelHistory;

/**
 * Jev 1.16 replaced Jev 1.14 as the default model. Saving the settings
 * stores a model for every provider, but a site can have a key and no stored
 * model: a key in wp-config.php, or one saved with WP-CLI. Such a site would
 * switch models on update without anyone choosing to, with confidence
 * thresholds tuned on Jev 1.14. The update stores the model it was using
 * instead; new sites start with the new default.
 */
final class ModelPin {

	/**
	 * The defaults that changed with Jev 1.16, per provider (ProviderId
	 * values, written out: a constant cannot read an enum before PHP 8.2).
	 */
	public const JEV_1_14 = array(
		'openrouter' => 'typesafe/jev-1.14',
		'typesafe'   => 'jev-1.14.0',
		'vercel'     => 'typesafe-ai/jev-1.14.0',
	);

	/**
	 * Builds the service.
	 *
	 * @param Settings        $settings Settings of the site.
	 * @param NetworkSettings $network  Settings of the network key.
	 * @param ApiKeyStore     $keys     Keys.
	 * @param ModelHistory    $history  Model history.
	 */
	public function __construct(
		private Settings $settings,
		private NetworkSettings $network,
		private ApiKeyStore $keys,
		private ModelHistory $history,
	) {
	}

	/**
	 * Stores Jev 1.14 where a key was used with the default model. Without
	 * any key nothing was classified yet: the site takes the new default.
	 */
	public function keep_jev_1_14(): void {
		$this->network->pin_models( self::JEV_1_14 );
		if ( ! $this->keys->any() ) {
			return;
		}
		$this->history->without_recording(
			function (): void {
				$this->settings->pin_models( self::JEV_1_14 );
			}
		);
	}
}
