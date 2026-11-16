<?php
/**
 * Default categories of the form Sources on new and existing sites.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Sources\Category;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Sources\Forms\FormSource
 * @covers \SortCapy\Sources\SourceSettingsStore
 */
final class FormCategoriesTest extends SourceTestCase {

	/**
	 * Category ids of a Source as the store returns them.
	 *
	 * @return list<string>
	 */
	private function categories( string $source_id ): array {
		$source = $this->container_get( Registry::class )->get( $source_id );
		$this->assertNotNull( $source );
		return array_map( static fn ( Category $category ): string => $category->id, $this->container_get( SourceSettingsStore::class )->get( $source )->categories );
	}

	public function test_a_form_source_never_saved_gets_the_complaint_category(): void {
		delete_option( SourceSettingsStore::OPTION );

		$this->assertSame( array( 'quote', 'support', 'complaint', 'job', 'spam', 'other' ), $this->categories( 'cf7' ) );
	}

	public function test_saved_categories_are_never_changed_silently(): void {
		$before = array( 'quote', 'support', 'job', 'spam', 'other' );
		$saved  = array();
		foreach ( $before as $id ) {
			$saved[] = array(
				'id'          => $id,
				'label'       => ucfirst( $id ),
				'description' => 'Saved before the default categories: ' . $id . '.',
				'action'      => 'spam' === $id ? 'spam' : 'deliver',
			);
		}
		update_option(
			SourceSettingsStore::OPTION,
			array(
				'wpforms' => array(
					'enabled'    => true,
					'categories' => $saved,
				),
			)
		);

		$this->assertSame( $before, $this->categories( 'wpforms' ), 'A site that saved its categories keeps them.' );
		$this->assertContains( 'complaint', $this->categories( 'cf7' ), 'Another form Source, never saved, gets the new default.' );

		$source = $this->container_get( Registry::class )->get( 'wpforms' );
		$this->assertNotNull( $source );
		$this->container_get( SourceSettingsStore::class )->reset( $source );
		$this->assertContains( 'complaint', $this->categories( 'wpforms' ), '"Reset to defaults" brings it.' );
	}
}
