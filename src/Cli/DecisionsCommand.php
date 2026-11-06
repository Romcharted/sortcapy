<?php
/**
 * `wp sortcapy decisions` commands.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Cli;

use SortCapy\Db\DecisionQuery;
use SortCapy\Db\DecisionRepository;
use SortCapy\Review\DecisionPresenter;
use WP_CLI;

/**
 * Lists the decisions SortCapy recorded. No text is stored, so none is
 * shown: only the object, the category, the confidence and the call figures.
 */
final class DecisionsCommand {

	private const FIELDS = array( 'id', 'created_at', 'source', 'object_type', 'object_id', 'status', 'label', 'confidence', 'applied_action', 'model', 'latency_ms', 'cost_nanos', 'reviewed_at' );

	/**
	 * Builds the command.
	 *
	 * @param DecisionRepository $decisions Decisions table.
	 * @param DecisionPresenter  $presenter Row formatting.
	 */
	public function __construct( private DecisionRepository $decisions, private DecisionPresenter $presenter ) {
	}

	/**
	 * Lists decisions, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--source=<source>]
	 * : Only this Source (for example comments).
	 *
	 * [--status=<status>]
	 * : Only this status.
	 * ---
	 * options:
	 *   - auto
	 *   - suggested
	 *   - pending_review
	 *   - error
	 * ---
	 *
	 * [--label=<label>]
	 * : Only this category (for example spam).
	 *
	 * [--object-id=<id>]
	 * : Every decision about one object.
	 *
	 * [--queue]
	 * : The review queue: latest decision of each object waiting for a human, oldest first.
	 *
	 * [--per-page=<number>]
	 * : Rows per page (1 to 100).
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--page=<number>]
	 * : Page.
	 * ---
	 * default: 1
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields to show.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy decisions list
	 *     wp sortcapy decisions list --status=pending_review --source=comments
	 *     wp sortcapy decisions list --queue --format=json
	 *
	 * @subcommand list
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function list_( array $args, array $assoc_args ): void {
		$per_page = max( 1, min( DecisionQuery::MAX_PER_PAGE, (int) ( $assoc_args['per-page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $assoc_args['page'] ?? 1 ) );

		$query = isset( $assoc_args['queue'] )
			? DecisionQuery::queue( (string) ( $assoc_args['source'] ?? '' ), (string) ( $assoc_args['status'] ?? '' ), $page, $per_page )
			: new DecisionQuery(
				source: (string) ( $assoc_args['source'] ?? '' ),
				status: (string) ( $assoc_args['status'] ?? '' ),
				label: (string) ( $assoc_args['label'] ?? '' ),
				object_id: (int) ( $assoc_args['object-id'] ?? 0 ),
				page: $page,
				per_page: $per_page,
			);

		$result = $this->decisions->search( $query );
		$rows   = array();
		foreach ( $result['rows'] as $row ) {
			$item = $this->presenter->present( $row, false );

			$item['confidence'] = null === $item['confidence'] ? '' : number_format( (float) $item['confidence'], 2 );
			$rows[]             = $item;
		}

		$fields = isset( $assoc_args['fields'] ) ? array_map( 'trim', explode( ',', $assoc_args['fields'] ) ) : self::FIELDS;
		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, $fields );

		if ( ( $assoc_args['format'] ?? 'table' ) === 'table' ) {
			WP_CLI::log( sprintf( 'Page %d of %d (%d decisions).', $page, max( 1, (int) ceil( $result['total'] / $per_page ) ), $result['total'] ) );
		}
	}
}
