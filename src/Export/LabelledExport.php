<?php
/**
 * Export of the labelled dataset.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Export;

use SortCapy\Capabilities;
use SortCapy\Db\ExportRepository;
use SortCapy\Sources\Registry;
use SortCapy\Stats\DayBounds;

// Exception messages are translated plain text, escaped where rendered.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Writes the labelled dataset (one row per decision a human checked, or
 * every feedback row) as CSV or JSON, page by page, so that memory stays
 * flat whatever the size: from SortCapy > Accuracy (admin-post.php) and from
 * `wp sortcapy export`.
 *
 * The dataset never holds the text of the content, the object identifier
 * or hash, the raw answers, nor who reviewed: only what the model said, what
 * the human said, and the context (Source, model, prompt version,
 * confidence, cost, latency).
 */
final class LabelledExport {

	public const ACTION = 'sortcapy_export';

	/**
	 * Rows read per query.
	 */
	public const PAGE = 1000;

	public const FORMATS = array( 'csv', 'json' );

	/**
	 * Columns, in order.
	 */
	public const COLUMNS = array(
		'decision_id',
		'decided_at',
		'feedback_at',
		'source',
		'object_type',
		'context',
		'provider',
		'model',
		'prompt_version',
		'predicted',
		'confidence',
		'status',
		'applied_action',
		'human_label',
		'is_correct',
		'feedback_type',
		'cost_nanos',
		'latency_ms',
	);

	/**
	 * Columns of the tables that must never be exported (tests check it).
	 */
	public const FORBIDDEN = array( 'text', 'object_id', 'object_hash', 'answers', 'user_id', 'reviewed_by' );

	/**
	 * Builds the export.
	 *
	 * @param ExportRepository $repo     Rows.
	 * @param Registry         $registry Sources (filter validation).
	 * @param DayBounds        $days     Local dates.
	 */
	public function __construct( private ExportRepository $repo, private Registry $registry, private DayBounds $days ) {
	}

	/**
	 * Link of the download (admin-post.php with a nonce); the screen adds
	 * the filters.
	 */
	public static function url(): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION );
	}

	/**
	 * Validated filters from request or command arguments.
	 *
	 * @param array<mixed> $input format, source, since, until (local dates), all_feedback.
	 * @return array{format: string, source: string|null, since: string|null, until: string|null, all_feedback: bool}
	 * @throws \InvalidArgumentException With a translated message when a filter is invalid.
	 */
	public function filters( array $input ): array {
		$format = is_string( $input['format'] ?? null ) ? strtolower( $input['format'] ) : 'csv';
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			throw new \InvalidArgumentException( __( 'The export format is csv or json.', 'sortcapy' ) );
		}

		$source = is_string( $input['source'] ?? null ) && '' !== $input['source'] ? $input['source'] : null;
		if ( null !== $source && 1 !== preg_match( '/^[a-z0-9_]{1,32}$/', $source ) ) {
			throw new \InvalidArgumentException( __( 'This source does not exist.', 'sortcapy' ) );
		}

		$dates = array();
		foreach ( array( 'since', 'until' ) as $key ) {
			$value         = is_string( $input[ $key ] ?? null ) ? trim( $input[ $key ] ) : '';
			$dates[ $key ] = null;
			if ( '' === $value ) {
				continue;
			}
			if ( ! DayBounds::is_date( $value ) ) {
				throw new \InvalidArgumentException( __( 'Dates are written YYYY-MM-DD.', 'sortcapy' ) );
			}
			// Local dates, both included: since at its midnight, until at the next one.
			$dates[ $key ] = 'since' === $key ? $this->days->start( $value ) : $this->days->end( $value );
		}

		$all = $input['all_feedback'] ?? false;
		return array(
			'format'       => $format,
			'source'       => $source,
			'since'        => $dates['since'],
			'until'        => $dates['until'],
			'all_feedback' => true === $all || '1' === $all || 'true' === $all,
		);
	}

	/**
	 * Writes the dataset to a stream.
	 *
	 * @param resource                                                                                               $out     Stream.
	 * @param array{format: string, source: string|null, since: string|null, until: string|null, all_feedback: bool} $filters Filters.
	 * @return int Rows written.
	 */
	public function write( $out, array $filters ): int {
		$json  = 'json' === $filters['format'];
		$count = 0;
		$after = 0;

		if ( $json ) {
			fwrite( $out, '[' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streamed download.
		} else {
			fputcsv( $out, self::COLUMNS, ',', '"', '' );
		}

		do {
			$rows = $this->repo->page( $after, self::PAGE, $filters['all_feedback'], $filters['source'], $filters['since'], $filters['until'] );
			$read = count( $rows );
			foreach ( $rows as $raw ) {
				$after = (int) $raw['feedback_id'];
				$row   = self::row( $raw );
				if ( $json ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streamed download.
					fwrite( $out, ( $count > 0 ? ',' : '' ) . "\n" . (string) wp_json_encode( $row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
				} else {
					fputcsv( $out, array_map( array( self::class, 'csv_cell' ), array_values( $row ) ), ',', '"', '' );
				}
				++$count;
			}
		} while ( self::PAGE === $read );

		if ( $json ) {
			fwrite( $out, ( $count > 0 ? "\n" : '' ) . "]\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streamed download.
		}
		return $count;
	}

	/**
	 * Handles admin-post.php?action=sortcapy_export: checks the nonce and
	 * the capability, then streams the file.
	 */
	public function download(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to export SortCapy data.', 'sortcapy' ), '', array( 'response' => 403 ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Checked above by check_admin_referer().
		$input = array();
		foreach ( array( 'format', 'source', 'since', 'until', 'all_feedback' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
				$input[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		try {
			$filters = $this->filters( $input );
		} catch ( \InvalidArgumentException $error ) {
			wp_die( esc_html( $error->getMessage() ), '', array( 'response' => 400 ) );
		}
		if ( null !== $filters['source'] && null === $this->registry->get( $filters['source'] ) && ! $this->has_source_rows( $filters['source'] ) ) {
			wp_die( esc_html__( 'This source does not exist.', 'sortcapy' ), '', array( 'response' => 404 ) );
		}

		$name = 'sortcapy-labelled-' . gmdate( 'Y-m-d' ) . ( null === $filters['source'] ? '' : '-' . $filters['source'] ) . '.' . $filters['format'];
		nocache_headers();
		header( 'Content-Type: ' . ( 'json' === $filters['format'] ? 'application/json' : 'text/csv' ) . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streamed download.
		if ( false !== $out ) {
			$this->write( $out, $filters );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streamed download.
		}
		exit;
	}

	/**
	 * A Source that is no longer registered may still have feedback (its
	 * plugin was removed): its identifier is accepted when rows exist.
	 *
	 * @param string $source Source identifier.
	 */
	private function has_source_rows( string $source ): bool {
		return array() !== $this->repo->page( 0, 1, true, $source, null, null );
	}

	/**
	 * A row with typed values, in the order of COLUMNS.
	 *
	 * @param array<string, string|null> $raw Row from the repository.
	 * @return array<string, string|int|float|bool|null>
	 */
	public static function row( array $raw ): array {
		$int   = static fn ( ?string $value ): ?int => null === $value ? null : (int) $value;
		$float = static fn ( ?string $value ): ?float => null === $value ? null : (float) $value;
		$date  = static fn ( ?string $value ): ?string => null === $value ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $value . ' UTC' ) );

		$decision = $int( $raw['decision_id'] ?? null );
		return array(
			'decision_id'    => 0 === $decision ? null : $decision,
			'decided_at'     => $date( $raw['decided_at'] ?? null ),
			'feedback_at'    => $date( $raw['feedback_at'] ?? null ),
			'source'         => $raw['source'] ?? null,
			'object_type'    => $raw['object_type'] ?? null,
			'context'        => $raw['context'] ?? null,
			'provider'       => $raw['provider'] ?? null,
			'model'          => $raw['model'] ?? null,
			'prompt_version' => $raw['prompt_version'] ?? null,
			'predicted'      => $raw['predicted'] ?? null,
			'confidence'     => $float( $raw['confidence'] ?? null ),
			'status'         => $raw['status'] ?? null,
			'applied_action' => $raw['applied_action'] ?? null,
			'human_label'    => $raw['human_label'] ?? null,
			'is_correct'     => null === ( $raw['is_correct'] ?? null ) ? null : '1' === (string) $raw['is_correct'],
			'feedback_type'  => $raw['feedback_type'] ?? null,
			'cost_nanos'     => $int( $raw['cost_nanos'] ?? null ),
			'latency_ms'     => $int( $raw['latency_ms'] ?? null ),
		);
	}

	/**
	 * A CSV cell: text that a spreadsheet would read as a formula (starting
	 * with =, +, -, @, a tab or a carriage return) is prefixed with a quote.
	 * Numbers are written as they are.
	 *
	 * @param string|int|float|bool|null $value Value.
	 */
	public static function csv_cell( string|int|float|bool|null $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		if ( ! is_string( $value ) ) {
			return (string) $value;
		}
		return '' !== $value && false !== strpbrk( $value[0], "=+-@\t\r" ) ? "'" . $value : $value;
	}
}
