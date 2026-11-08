<?php
/**
 * `wp sortcapy classify`.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Cli;

use SortCapy\Db\MetaMirror;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Pipeline\Reclassifier;
use SortCapy\Sources\Registry;
use WP_CLI;

/**
 * Classifies objects now, through the same path as a background recheck: the
 * object is marked pending, then classified with the recheck timeouts, and
 * the decision is applied only if the object still waits for moderation (a
 * human's choice is never overridden). A failure is retried in the
 * background like any recheck.
 */
final class ClassifyCommand {

	public const DEFAULT_LIMIT = 50;

	/**
	 * Builds the command.
	 *
	 * @param Registry     $registry     Sources.
	 * @param RealtimeGate $gate         Whether a key is configured.
	 * @param MetaMirror   $meta         Meta mirror.
	 * @param Reclassifier $reclassifier Classification path.
	 */
	public function __construct(
		private Registry $registry,
		private RealtimeGate $gate,
		private MetaMirror $meta,
		private Reclassifier $reclassifier,
	) {
	}

	/**
	 * Classifies one or more objects, or the objects waiting for a decision.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : Source identifier, for example comments.
	 *
	 * [<id>...]
	 * : Object identifiers (comment IDs for the comments Source).
	 *
	 * [--pending]
	 * : Classify the objects held because no decision could be made (outage).
	 *
	 * [--limit=<number>]
	 * : Maximum number of pending objects.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--state]
	 * : Print, as JSON, exactly what would be sent to the model about each
	 * object (the state), without sending anything. No API key is needed.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sortcapy classify comments 42
	 *     wp sortcapy classify comments --pending
	 *     wp sortcapy classify posts 12 --state
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$source = $this->registry->get( (string) ( $args[0] ?? '' ) );
		if ( null === $source ) {
			WP_CLI::error( sprintf( 'Unknown source "%s". Use one of: %s.', (string) ( $args[0] ?? '' ), implode( ', ', array_keys( $this->registry->all() ) ) ) );
		}
		if ( ! $this->registry->is_available( $source ) ) {
			WP_CLI::error( sprintf( 'The %s source is unavailable: a plugin it needs is missing.', $source->id() ) );
		}
		$type = $source->object_type();
		$ids  = array_values( array_filter( array_map( 'intval', array_slice( $args, 1 ) ), static fn ( int $id ): bool => $id > 0 ) );

		if ( isset( $assoc_args['state'] ) ) {
			if ( array() === $ids ) {
				WP_CLI::error( 'Give the object IDs whose state to print.' );
			}
			$states = array();
			foreach ( $ids as $id ) {
				$item     = $source->load( $id );
				$states[] = array(
					'id'    => $id,
					'state' => null === $item ? null : $item->state,
				);
			}
			WP_CLI::log( (string) wp_json_encode( $states, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		if ( ! $this->gate->is_configured() ) {
			WP_CLI::error( 'No API key is configured: run wp sortcapy key set <provider> first.' );
		}
		if ( isset( $assoc_args['pending'] ) ) {
			$limit = max( 1, (int) ( $assoc_args['limit'] ?? self::DEFAULT_LIMIT ) );
			$ids   = array_values( array_unique( array_merge( $ids, $this->meta->pending_ids( $type, time() + 1, $limit ) ) ) );
		}
		if ( array() === $ids ) {
			WP_CLI::error( 'Nothing to classify: give object IDs or --pending.' );
		}

		$rows = array();
		foreach ( $ids as $id ) {
			$before = $this->meta->read( $type, $id )['decision_id'];
			$this->meta->mark_pending( $type, $id, time() );
			$this->reclassifier->run( $source->id(), $id );

			$mirror = $this->meta->read( $type, $id );
			$rows[] = array(
				'id'          => $id,
				'decision_id' => $mirror['decision_id'],
				'status'      => $mirror['decision_id'] === $before && 0 === $mirror['pending'] ? 'skipped' : $mirror['status'],
				'label'       => $mirror['label'],
				'confidence'  => null === $mirror['confidence'] ? '' : number_format( $mirror['confidence'], 2 ),
				'action'      => $mirror['action'],
				'retry'       => $mirror['pending'] > 0 ? 'yes' : 'no',
			);
		}

		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'id', 'decision_id', 'status', 'label', 'confidence', 'action', 'retry' ) );

		$failed = count( array_filter( $rows, static fn ( array $row ): bool => 'yes' === $row['retry'] ) );
		if ( $failed > 0 ) {
			WP_CLI::warning( sprintf( '%d object(s) could not be classified now: they stay on hold and are retried in the background.', $failed ) );
			return;
		}
		WP_CLI::success( sprintf( '%d object(s) processed.', count( $rows ) ) );
	}
}
