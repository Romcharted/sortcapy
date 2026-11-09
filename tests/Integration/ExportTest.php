<?php
/**
 * Export of the labelled dataset.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Db\Schema;
use SortCapy\Export\LabelledExport;
use SortCapy\Plugin;
use Yoast\WPTestUtils\WPIntegration\TestCase;

// phpcs:disable WordPress.DB -- Test fixtures in the plugin's own tables.
// phpcs:disable WordPress.WP.AlternativeFunctions -- In-memory streams.

/**
 * @covers \SortCapy\Export\LabelledExport
 * @covers \SortCapy\Db\ExportRepository
 */
final class ExportTest extends TestCase {

	private const SECRET = 'The private text of the comment, never exported';

	private const OBJECT_ID = 987654;

	private const USER_ID = 4321;

	private int $decision;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		Plugin::instance()->container()->reset_all_resolved();
		update_option( 'timezone_string', 'UTC' );
		$wpdb->query( 'DELETE FROM ' . Schema::decisions_table() );
		$wpdb->query( 'DELETE FROM ' . Schema::feedback_table() );

		$wpdb->insert(
			Schema::decisions_table(),
			array(
				'source'         => 'comments',
				'object_type'    => 'comment',
				'object_id'      => self::OBJECT_ID,
				'object_hash'    => str_repeat( 'ab', 32 ),
				'context'        => 'realtime',
				'prompt_version' => 'pv-a',
				'answers'        => (string) wp_json_encode( array( 'echo' => self::SECRET ) ),
				'label'          => 'spam',
				'confidence'     => 0.91,
				'provider'       => 'openrouter',
				'model'          => 'typesafe/jev-1.14-20261014',
				'cost_nanos'     => 12000,
				'latency_ms'     => 321,
				'status'         => 'auto',
				'applied_action' => 'spam',
				'reviewed_by'    => self::USER_ID,
				'created_at'     => '2026-11-01 10:00:00',
			)
		);
		$this->decision = (int) $wpdb->insert_id;

		// The reviewer first confirmed, then corrected: the latest word counts.
		$this->feedback( $this->decision, 'spam', 'spam', '2026-11-01 11:00:00' );
		$this->feedback( $this->decision, 'spam', 'ham', '2026-11-02 11:00:00' );
		// Feedback of an erased decision (detached) stays exportable.
		$this->feedback( 0, 'ham', 'ham', '2026-11-03 11:00:00', 'posts' );
	}

	public function test_csv_has_the_documented_columns_and_nothing_forbidden(): void {
		$csv  = $this->export( array( 'format' => 'csv' ) );
		$rows = array_map( static fn ( string $line ): array => str_getcsv( $line, ',', '"', '' ), array_values( array_filter( explode( "\n", $csv ) ) ) );

		$this->assertSame( LabelledExport::COLUMNS, $rows[0] );
		foreach ( LabelledExport::FORBIDDEN as $column ) {
			$this->assertNotContains( $column, $rows[0], $column );
		}
		$this->assertCount( 3, $rows, 'Header, the latest word on the decision, the detached row.' );
		$this->assertNoForbiddenValue( $csv );

		$row = array_combine( $rows[0], $rows[1] );
		$this->assertSame( (string) $this->decision, $row['decision_id'] );
		$this->assertSame( 'spam', $row['predicted'] );
		$this->assertSame( 'ham', $row['human_label'] );
		$this->assertSame( '0', $row['is_correct'] );
		$this->assertSame( '0.91', $row['confidence'] );
		$this->assertSame( 'openrouter', $row['provider'] );
		$this->assertSame( '2026-11-01T10:00:00Z', $row['decided_at'] );
		$this->assertSame( '321', $row['latency_ms'] );

		$detached = array_combine( $rows[0], $rows[2] );
		$this->assertSame( '', $detached['decision_id'] );
		$this->assertSame( 'posts', $detached['source'] );
	}

	public function test_json_has_the_documented_keys_and_nothing_forbidden(): void {
		$json = $this->export( array( 'format' => 'json' ) );
		$rows = json_decode( $json, true );

		$this->assertIsArray( $rows );
		$this->assertCount( 2, $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( LabelledExport::COLUMNS, array_keys( $row ) );
			foreach ( LabelledExport::FORBIDDEN as $column ) {
				$this->assertArrayNotHasKey( $column, $row, $column );
			}
		}
		$this->assertNoForbiddenValue( $json );
		$this->assertFalse( $rows[0]['is_correct'] );
		$this->assertSame( 0.91, $rows[0]['confidence'] );
		$this->assertNull( $rows[1]['decision_id'] );
	}

	public function test_filters_and_every_feedback_row(): void {
		$this->assertCount(
			3,
			json_decode(
				$this->export(
					array(
						'format'       => 'json',
						'all_feedback' => true,
					)
				),
				true
			)
		);
		$this->assertCount(
			1,
			json_decode(
				$this->export(
					array(
						'format' => 'json',
						'source' => 'posts',
					)
				),
				true
			)
		);
		$this->assertCount(
			1,
			json_decode(
				$this->export(
					array(
						'format' => 'json',
						'since'  => '2026-11-03',
					)
				),
				true
			)
		);
		$this->assertCount(
			0,
			json_decode(
				$this->export(
					array(
						'format' => 'json',
						'until'  => '2026-11-01',
					)
				),
				true
			),
			'The latest word of the decision was given on the 2nd.'
		);
		$this->assertSame(
			"[]\n",
			$this->export(
				array(
					'format' => 'json',
					'source' => 'nothing',
				)
			)
		);
	}

	public function test_invalid_filters_are_refused(): void {
		$export = Plugin::instance()->container()->get( LabelledExport::class );
		foreach ( array( array( 'format' => 'xml' ), array( 'since' => '01/11/2026' ), array( 'source' => 'Not a source' ) ) as $input ) {
			try {
				$export->filters( $input );
				$this->fail( (string) wp_json_encode( $input ) );
			} catch ( \InvalidArgumentException $error ) {
				$this->assertNotSame( '', $error->getMessage() );
			}
		}
	}

	public function test_formula_cells_are_neutralised(): void {
		$this->assertSame( "'=HYPERLINK(1)", LabelledExport::csv_cell( '=HYPERLINK(1)' ) );
		$this->assertSame( "'@SUM(A1)", LabelledExport::csv_cell( '@SUM(A1)' ) );
		$this->assertSame( "'-1+2", LabelledExport::csv_cell( '-1+2' ) );
		$this->assertSame( 'spam', LabelledExport::csv_cell( 'spam' ) );
		$this->assertSame( '-3', LabelledExport::csv_cell( -3 ) );
		$this->assertSame( '1', LabelledExport::csv_cell( true ) );
		$this->assertSame( '', LabelledExport::csv_cell( null ) );
	}

	/**
	 * @param array<string, mixed> $input Filters.
	 */
	private function export( array $input ): string {
		$export = Plugin::instance()->container()->get( LabelledExport::class );
		$out    = fopen( 'php://memory', 'w+' );
		$this->assertIsResource( $out );
		$export->write( $out, $export->filters( $input ) );
		rewind( $out );
		$content = (string) stream_get_contents( $out );
		fclose( $out );
		return $content;
	}

	private function assertNoForbiddenValue( string $output ): void {
		$this->assertStringNotContainsString( self::SECRET, $output, 'No text.' );
		$this->assertStringNotContainsString( (string) self::OBJECT_ID, $output, 'No object identifier.' );
		$this->assertStringNotContainsString( 'abab', $output, 'No object hash.' );
		$this->assertStringNotContainsString( (string) self::USER_ID, $output, 'No reviewer.' );
	}

	private function feedback( int $decision, string $predicted, string $label, string $at, string $source = 'comments' ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::feedback_table(),
			array(
				'decision_id'    => $decision,
				'source'         => $source,
				'model'          => 'typesafe/jev-1.14-20261014',
				'prompt_version' => 'pv-a',
				'predicted'      => $predicted,
				'label'          => $label,
				'confidence'     => 0.91,
				'is_correct'     => $predicted === $label ? 1 : 0,
				'feedback_type'  => $predicted === $label ? 'confirmed' : 'corrected',
				'user_id'        => self::USER_ID,
				'created_at'     => $at,
			)
		);
	}
}
