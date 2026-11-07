<?php
/**
 * What SortCapy stored about the person behind an e-mail address.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Privacy;

use SortCapy\Db\PrivacyRepository;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Source;

/**
 * Asks each Source which of its objects belong to an e-mail address (Source
 * API 1.5) and reads their decisions. Shared by the exporter and the eraser.
 *
 * Paging follows the WordPress privacy tools: page N asks every Source for
 * its page N, and the work is done when every Source returned a short page.
 */
final class PersonalObjects {

	/**
	 * Objects asked to each Source per page.
	 */
	public const PER_PAGE = 50;

	/**
	 * Builds the finder.
	 *
	 * @param Registry          $registry Sources.
	 * @param PrivacyRepository $repo     Tables.
	 */
	public function __construct( private Registry $registry, private PrivacyRepository $repo ) {
	}

	/**
	 * Decisions about the objects of one page, grouped by Source.
	 *
	 * @param string $email E-mail address.
	 * @param int    $page  Page, from 1.
	 * @return array{groups: list<array{source: Source, object_ids: list<int>, decisions: list<array<string, mixed>>}>, done: bool}
	 */
	public function page( string $email, int $page ): array {
		$groups = array();
		$done   = true;
		foreach ( $this->sources() as $source ) {
			$ids = $source->personal_objects( $email, max( 1, $page ), self::PER_PAGE );
			if ( count( $ids ) >= self::PER_PAGE ) {
				$done = false;
			}
			if ( array() === $ids ) {
				continue;
			}
			$groups[] = array(
				'source'     => $source,
				'object_ids' => $ids,
				'decisions'  => $this->repo->decisions_for( $source->id(), $source->object_type(), $ids ),
			);
		}
		return array(
			'groups' => $groups,
			'done'   => $done,
		);
	}

	/**
	 * Sources to ask: those whose requirements are met, and those that left
	 * decisions behind (a form plugin deactivated since keeps its tables).
	 *
	 * @return list<Source>
	 */
	private function sources(): array {
		$with_decisions = array_flip( $this->repo->sources_with_decisions() );
		$sources        = array();
		foreach ( $this->registry->all() as $id => $source ) {
			if ( isset( $with_decisions[ $id ] ) || $this->registry->is_available( $source ) ) {
				$sources[] = $source;
			}
		}
		return $sources;
	}
}
