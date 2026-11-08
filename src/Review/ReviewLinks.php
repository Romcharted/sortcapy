<?php
/**
 * One-click review links and their result notices.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Review;

use SortCapy\Capabilities;

/**
 * "Confirm" and "Correct" in a list table cell are plain links to
 * admin-post.php?action=sortcapy_review, each with its own nonce (one per
 * decision), so they work without JavaScript. The handler checks the nonce
 * and review_sortcapy, runs the Reviewer, then sends the user back with the
 * result, shown in a standard notice.
 */
final class ReviewLinks {

	public const ADMIN_POST_ACTION = 'sortcapy_review';

	public const ARG_ACTION = 'sortcapy_did';
	public const ARG_DONE   = 'sortcapy_done';
	public const ARG_FAILED = 'sortcapy_failed';
	public const ARG_ERROR  = 'sortcapy_error';

	/**
	 * Builds the service.
	 *
	 * @param Reviewer $reviewer Review actions.
	 */
	public function __construct( private Reviewer $reviewer ) {
	}

	/**
	 * Nonce action of one decision.
	 *
	 * @param int $decision_id Decision row.
	 */
	public static function nonce_action( int $decision_id ): string {
		return 'sortcapy_review_' . $decision_id;
	}

	/**
	 * Link that applies one review action.
	 *
	 * @param int         $decision_id Decision row.
	 * @param string      $action      confirm, correct or reclassify.
	 * @param string|null $label       Category, for correct.
	 */
	public function url( int $decision_id, string $action, ?string $label = null ): string {
		$args = array(
			'action'   => self::ADMIN_POST_ACTION,
			'decision' => $decision_id,
			'review'   => $action,
		);
		if ( null !== $label ) {
			$args['label'] = $label;
		}
		// Not wp_nonce_url(), which HTML-escapes the URL: it is escaped where printed.
		$args['_wpnonce'] = wp_create_nonce( self::nonce_action( $decision_id ) );
		return add_query_arg( $args, admin_url( 'admin-post.php' ) );
	}

	/**
	 * Handler of admin-post.php?action=sortcapy_review.
	 */
	public function handle(): void {
		$decision_id = isset( $_GET['decision'] ) ? absint( $_GET['decision'] ) : 0;
		check_admin_referer( self::nonce_action( $decision_id ) );
		if ( ! current_user_can( Capabilities::REVIEW ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to review SortCapy decisions.', 'sortcapy' ), '', array( 'response' => 403 ) );
		}

		$action = isset( $_GET['review'] ) ? sanitize_key( wp_unslash( $_GET['review'] ) ) : '';
		$label  = isset( $_GET['label'] ) ? sanitize_key( wp_unslash( $_GET['label'] ) ) : null;

		$outcome = $this->reviewer->review( $decision_id, $action, $label, get_current_user_id() );
		$back    = wp_get_referer();
		$back    = false === $back ? admin_url( 'edit-comments.php' ) : $back;
		$url     = is_wp_error( $outcome )
			? $this->result_url( $back, $action, 0, 1, (string) $outcome->get_error_code() )
			: $this->result_url( $back, $action, 1, 0, '' );

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Redirect URL carrying a result.
	 *
	 * @param string $url    Page to go back to.
	 * @param string $action Review action.
	 * @param int    $done   Items handled.
	 * @param int    $failed Items that failed.
	 * @param string $error  Error code of the last failure.
	 */
	public function result_url( string $url, string $action, int $done, int $failed, string $error ): string {
		$url  = remove_query_arg( array( self::ARG_ACTION, self::ARG_DONE, self::ARG_FAILED, self::ARG_ERROR ), $url );
		$args = array(
			self::ARG_ACTION => $action,
			self::ARG_DONE   => $done,
			self::ARG_FAILED => $failed,
		);
		if ( '' !== $error ) {
			$args[ self::ARG_ERROR ] = $error;
		}
		return add_query_arg( $args, $url );
	}

	/**
	 * The result arguments are removed from the address bar after display.
	 *
	 * @param mixed $args Removable query arguments.
	 * @return mixed
	 */
	public function removable_args( mixed $args ): mixed {
		if ( is_array( $args ) ) {
			array_push( $args, self::ARG_ACTION, self::ARG_DONE, self::ARG_FAILED, self::ARG_ERROR );
		}
		return $args;
	}

	/**
	 * Shows the result of a review action (admin_notices).
	 */
	public function notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display of a result passed in the redirect.
		if ( ! isset( $_GET[ self::ARG_ACTION ] ) || ! current_user_can( Capabilities::REVIEW ) ) {
			return;
		}
		$action = sanitize_key( wp_unslash( $_GET[ self::ARG_ACTION ] ) );
		$done   = isset( $_GET[ self::ARG_DONE ] ) ? absint( $_GET[ self::ARG_DONE ] ) : 0;
		$failed = isset( $_GET[ self::ARG_FAILED ] ) ? absint( $_GET[ self::ARG_FAILED ] ) : 0;
		$error  = isset( $_GET[ self::ARG_ERROR ] ) ? sanitize_key( wp_unslash( $_GET[ self::ARG_ERROR ] ) ) : '';
		// phpcs:enable

		if ( $done > 0 ) {
			$message = match ( $action ) {
				/* translators: %s: number of items. */
				Reviewer::CONFIRM    => _n( 'SortCapy: %s label confirmed.', 'SortCapy: %s labels confirmed.', $done, 'sortcapy' ),
				/* translators: %s: number of items. */
				Reviewer::CORRECT    => _n( 'SortCapy: %s label corrected.', 'SortCapy: %s labels corrected.', $done, 'sortcapy' ),
				/* translators: %s: number of items. */
				default              => _n( 'SortCapy: %s item queued for a new classification.', 'SortCapy: %s items queued for a new classification.', $done, 'sortcapy' ),
			};
			wp_admin_notice(
				esc_html( sprintf( $message, number_format_i18n( $done ) ) ),
				array(
					'type'        => 'success',
					'dismissible' => true,
					'id'          => 'sortcapy-review-done',
				)
			);
		}

		if ( $failed > 0 ) {
			$reason = self::error_message( $error );
			wp_admin_notice(
				esc_html(
					sprintf(
						/* translators: 1: number of items, 2: reason. */
						_n( 'SortCapy: %1$s item could not be reviewed. %2$s', 'SortCapy: %1$s items could not be reviewed. %2$s', $failed, 'sortcapy' ),
						number_format_i18n( $failed ),
						$reason
					)
				),
				array(
					'type'        => 'error',
					'dismissible' => true,
					'id'          => 'sortcapy-review-failed',
				)
			);
		}
	}

	/**
	 * Readable reason of a failure.
	 *
	 * @param string $code Error code.
	 */
	public static function error_message( string $code ): string {
		return match ( $code ) {
			'sortcapy_not_classified'      => __( 'SortCapy has not classified it.', 'sortcapy' ),
			'sortcapy_nothing_to_confirm'  => __( 'It has no label to confirm: choose its category instead.', 'sortcapy' ),
			'sortcapy_decision_outdated'   => __( 'It was classified again since: reload the page.', 'sortcapy' ),
			'sortcapy_review_forbidden'    => __( 'You are not allowed to review it.', 'sortcapy' ),
			'sortcapy_invalid_label'       => __( 'This category does not exist for its source.', 'sortcapy' ),
			'sortcapy_no_key'              => __( 'Connect a provider in SortCapy > Settings first.', 'sortcapy' ),
			default                        => __( 'Try again.', 'sortcapy' ),
		};
	}

	/**
	 * Styles of the SortCapy column, inline and only on the screens that show
	 * it: plain wp-admin classes prefixed with "sortcapy-", no Tailwind.
	 */
	public static function inline_styles(): string {
		return '.fixed .column-sortcapy{width:11em}'
			. '.sortcapy-cell{line-height:1.6}'
			. '.sortcapy-pill{display:inline-block;padding:0 6px;border-radius:9px;font-size:11px;line-height:18px;font-variant-numeric:tabular-nums;background:#f0f0f1;color:#3c434a}'
			. '.sortcapy-pill--high{background:#edfaef;color:#005c12}'
			. '.sortcapy-pill--medium{background:#fcf9e8;color:#614200}'
			. '.sortcapy-pill--low{background:#fcf0f1;color:#8a2424}'
			. '.sortcapy-status{color:#50575e;font-size:12px}'
			. '.sortcapy-actions{margin-top:2px}'
			. '.sortcapy-correct{display:inline-block}'
			. '.sortcapy-correct summary{cursor:pointer;color:#2271b1;display:inline}'
			. '.sortcapy-correct ul{margin:4px 0 0 1em}'
			. '.sortcapy-correct li{margin:0}'
			. '.sortcapy-flags{margin-top:2px}'
			. '.sortcapy-flag{display:inline-block;margin:0 4px 2px 0;padding:0 6px;border:1px solid #c3c4c7;border-radius:3px;font-size:11px;line-height:18px;color:#1d2327}';
	}
}
