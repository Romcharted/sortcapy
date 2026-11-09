<?php
/**
 * Creating, changing and deleting custom Sources.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Custom;

use InvalidArgumentException;
use SortCapy\Db\ItemRepository;
use SortCapy\Sources\Forms\Webhook;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;
use WP_Error;

/**
 * Keeps the stored definitions and the Registry of the request in step, so
 * that the answer to a change already describes the Source as it now is.
 */
final class CustomSources {

	/**
	 * Items deleted with a Source during the request; older ones go with the
	 * retention purge.
	 */
	public const DELETE_BATCH = 500;

	public const DELETE_ROUNDS = 20;

	/**
	 * Builds the service.
	 *
	 * @param DefinitionStore     $definitions Definitions.
	 * @param Registry            $registry    Sources of the request.
	 * @param SourceSettingsStore $settings    Source settings.
	 * @param ItemRepository      $items       Items.
	 * @param Webhook             $webhook     Signed webhooks.
	 */
	public function __construct(
		private DefinitionStore $definitions,
		private Registry $registry,
		private SourceSettingsStore $settings,
		private ItemRepository $items,
		private Webhook $webhook,
	) {
	}

	/**
	 * Creates a custom Source, disabled, with two categories to rename.
	 *
	 * @param array<mixed> $data Values: id (optional), name, description, instructions.
	 */
	public function create( array $data ): CustomSource|WP_Error {
		$taken = array_merge( array_keys( $this->registry->all() ), array_map( 'strval', array_keys( $this->registry->rejected() ) ) );
		try {
			$definition = $this->definitions->create( $data, $taken );
		} catch ( InvalidArgumentException $error ) {
			return new WP_Error( 'sortcapy_invalid_custom_source', $error->getMessage(), array( 'status' => 400 ) );
		}
		$source = $this->build( $definition );
		$this->registry->add( $source );
		return $source;
	}

	/**
	 * Changes the name, description or instructions.
	 *
	 * @param string       $id   Identifier.
	 * @param array<mixed> $data Changes.
	 */
	public function update( string $id, array $data ): CustomSource|WP_Error {
		try {
			$definition = $this->definitions->update( $id, $data );
		} catch ( InvalidArgumentException $error ) {
			return new WP_Error( 'sortcapy_invalid_custom_source', $error->getMessage(), array( 'status' => 400 ) );
		}
		if ( null === $definition ) {
			return self::not_found();
		}
		$source = $this->build( $definition );
		$this->registry->remove( $id );
		$this->registry->add( $source );
		return $source;
	}

	/**
	 * Deletes a custom Source, its settings and its items. Its decisions and
	 * feedback stay, for the statistics, until the retention period ends.
	 *
	 * @param string $id Identifier.
	 * @return true|WP_Error
	 */
	public function delete( string $id ): bool|WP_Error {
		if ( ! $this->definitions->delete( $id ) ) {
			return self::not_found();
		}
		$this->settings->forget( $id );
		$this->registry->remove( $id );
		for ( $round = 0; $round < self::DELETE_ROUNDS; $round++ ) {
			if ( $this->items->delete_source( $id, self::DELETE_BATCH ) < self::DELETE_BATCH ) {
				break;
			}
		}
		return true;
	}

	/**
	 * The Source of a definition.
	 *
	 * @param Definition $definition Definition.
	 */
	private function build( Definition $definition ): CustomSource {
		return new CustomSource( $definition, $this->settings, $this->items, $this->webhook );
	}

	/**
	 * 404 for an unknown custom Source.
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'sortcapy_source_not_found', __( 'This custom source does not exist.', 'sortcapy' ), array( 'status' => 404 ) );
	}
}
