<?php
/**
 * WP-CLI: export of the labelled dataset.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Cli;

use InvalidArgumentException;
use SortCapy\Export\LabelledExport;

/**
 * `wp sortcapy export`.
 */
final class ExportCommand {

	/**
	 * Builds the command.
	 *
	 * @param LabelledExport $export Export.
	 */
	public function __construct( private LabelledExport $export ) {
	}

	/**
	 * Exports the labelled dataset, without the text of the content.
	 *
	 * One row per decision a human checked (their latest word): Source,
	 * object type, provider, model, prompt version, the model's category and
	 * confidence, the human's category, whether the model was right, cost and
	 * latency. Never the text, the object identifier, the raw answers nor who
	 * reviewed.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : File format.
	 * ---
	 * default: csv
	 * options:
	 *   - csv
	 *   - json
	 * ---
	 *
	 * [--source=<source>]
	 * : Only this Source.
	 *
	 * [--since=<date>]
	 * : Feedback given on or after this local date (Y-m-d).
	 *
	 * [--until=<date>]
	 * : Feedback given on or before this local date (Y-m-d).
	 *
	 * [--all-feedback]
	 * : Every feedback row, not only the latest of each decision.
	 *
	 * [--output=<file>]
	 * : Write to this file instead of the standard output.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy export > labelled.csv
	 *     wp sortcapy export --format=json --source=comments --since=2026-10-01 --output=comments.json
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 */
	public function __invoke( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- WP-CLI signature.
		try {
			$filters = $this->export->filters(
				array(
					'format'       => $assoc_args['format'] ?? 'csv',
					'source'       => $assoc_args['source'] ?? null,
					'since'        => $assoc_args['since'] ?? null,
					'until'        => $assoc_args['until'] ?? null,
					'all_feedback' => ! empty( $assoc_args['all-feedback'] ),
				)
			);
		} catch ( InvalidArgumentException $error ) {
			\WP_CLI::error( $error->getMessage() );
		}

		$file = isset( $assoc_args['output'] ) ? (string) $assoc_args['output'] : '';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Command-line output.
		$out = fopen( '' === $file ? 'php://stdout' : $file, 'w' );
		if ( false === $out ) {
			/* translators: %s: file path. */
			\WP_CLI::error( sprintf( __( 'Cannot write %s.', 'sortcapy' ), $file ) );
		}
		$count = $this->export->write( $out, $filters );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Command-line output.

		if ( '' !== $file ) {
			/* translators: 1: number of rows, 2: file path. */
			\WP_CLI::success( sprintf( _n( '%1$d row written to %2$s.', '%1$d rows written to %2$s.', $count, 'sortcapy' ), $count, $file ) );
		}
	}
}
