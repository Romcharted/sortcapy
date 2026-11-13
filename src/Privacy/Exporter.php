<?php
/**
 * WordPress personal data exporter.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Privacy;

use SortCapy\Db\PrivacyRepository;
use SortCapy\Db\ShadowRepository;

/**
 * Adds what SortCapy stored about a person to the export of Tools > Export
 * Personal Data: the decisions about their comments, messages, posts and
 * account, and, for an account, the reviews they made and the bulk jobs
 * they started. SortCapy stores no text: the export holds labels, scores,
 * dates and the model that answered.
 */
final class Exporter {

	public const ID = 'sortcapy';

	/**
	 * Builds the exporter.
	 *
	 * @param PersonalObjects   $objects Decisions by e-mail address.
	 * @param PrivacyRepository $repo    Tables.
	 * @param ShadowRepository  $shadow  Answers of the shadow model (lot 20.2).
	 */
	public function __construct( private PersonalObjects $objects, private PrivacyRepository $repo, private ShadowRepository $shadow ) {
	}

	/**
	 * Adds the exporter (filter `wp_privacy_personal_data_exporters`).
	 *
	 * @param mixed $exporters Registered exporters.
	 * @return array<mixed>
	 */
	public function register( mixed $exporters ): array {
		$exporters             = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'SortCapy', 'sortcapy' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * One page of the export.
	 *
	 * @param string $email E-mail address.
	 * @param int    $page  Page, from 1.
	 * @return array{data: list<array{group_id: string, group_label: string, group_description: string, item_id: string, data: list<array{name: string, value: string}>}>, done: bool}
	 */
	public function export( string $email, int $page = 1 ): array {
		$email = sanitize_email( $email );
		$page  = max( 1, $page );
		if ( '' === $email ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$data   = array();
		$result = $this->objects->page( $email, $page );
		foreach ( $result['groups'] as $group ) {
			$ids = array();
			foreach ( $group['decisions'] as $row ) {
				$data[] = $this->decision_item( $group['source']->label(), $row );
				$ids[]  = is_numeric( $row['id'] ?? null ) ? (int) $row['id'] : 0;
			}
			foreach ( $this->shadow->for_decisions( $ids ) as $row ) {
				$data[] = $this->shadow_item( $group['source']->label(), $row );
			}
		}

		$done = $result['done'];
		$user = get_user_by( 'email', $email );
		if ( $user instanceof \WP_User ) {
			$feedback = $this->repo->feedback_by( (int) $user->ID, $page, PersonalObjects::PER_PAGE );
			foreach ( $feedback as $row ) {
				$data[] = $this->feedback_item( $row );
			}
			$jobs = $this->repo->jobs_by( (int) $user->ID, $page, PersonalObjects::PER_PAGE );
			foreach ( $jobs as $row ) {
				$data[] = $this->job_item( $row );
			}
			$done = $done && count( $feedback ) < PersonalObjects::PER_PAGE && count( $jobs ) < PersonalObjects::PER_PAGE;
		}

		return array(
			'data' => $data,
			'done' => $done,
		);
	}

	/**
	 * Export item of a decision.
	 *
	 * @param string               $source Source name.
	 * @param array<string, mixed> $row    Decision row.
	 * @return array{group_id: string, group_label: string, group_description: string, item_id: string, data: list<array{name: string, value: string}>}
	 */
	private function decision_item( string $source, array $row ): array {
		$confidence = is_numeric( $row['confidence'] ?? null ) ? sprintf( '%d%%', (int) round( (float) $row['confidence'] * 100 ) ) : '';
		return array(
			'group_id'          => 'sortcapy-decisions',
			'group_label'       => __( 'SortCapy decisions', 'sortcapy' ),
			'group_description' => __( 'How SortCapy sorted your comments, messages, posts or account. SortCapy keeps no text: only the category, the confidence and the model that answered.', 'sortcapy' ),
			'item_id'           => 'sortcapy-decision-' . self::text( $row['id'] ?? '' ),
			'data'              => self::pairs(
				array(
					__( 'Source', 'sortcapy' )         => $source,
					__( 'Item', 'sortcapy' )           => self::text( $row['object_type'] ?? '' ) . ' #' . self::text( $row['object_id'] ?? '' ),
					__( 'Category', 'sortcapy' )       => self::text( $row['label'] ?? '' ),
					__( 'Confidence', 'sortcapy' )     => $confidence,
					__( 'Status', 'sortcapy' )         => self::text( $row['status'] ?? '' ),
					__( 'Action applied', 'sortcapy' ) => self::text( $row['applied_action'] ?? '' ),
					__( 'Provider', 'sortcapy' )       => self::text( $row['provider'] ?? '' ),
					__( 'Model', 'sortcapy' )          => self::text( $row['model'] ?? '' ),
					// How many images went with the text (lot 20.3): the images
					// themselves are never kept.
					__( 'Images sent', 'sortcapy' )    => self::text( $row['images_sent'] ?? '0' ),
					__( 'Date (UTC)', 'sortcapy' )     => self::text( $row['created_at'] ?? '' ),
					__( 'Reviewed (UTC)', 'sortcapy' ) => self::text( $row['reviewed_at'] ?? '' ),
				)
			),
		);
	}

	/**
	 * Export item of a shadow model's answer: the same item, read again by a
	 * second model that decided nothing (lot 20.2).
	 *
	 * @param string               $source Source name.
	 * @param array<string, mixed> $row    Shadow row.
	 * @return array{group_id: string, group_label: string, group_description: string, item_id: string, data: list<array{name: string, value: string}>}
	 */
	private function shadow_item( string $source, array $row ): array {
		$confidence = is_numeric( $row['confidence'] ?? null ) ? sprintf( '%d%%', (int) round( (float) $row['confidence'] * 100 ) ) : '';
		return array(
			'group_id'          => 'sortcapy-shadow',
			'group_label'       => __( 'SortCapy shadow model', 'sortcapy' ),
			'group_description' => __( 'A second model the site compared with the first one. It read the same item in the background and decided nothing. SortCapy keeps no text.', 'sortcapy' ),
			'item_id'           => 'sortcapy-shadow-' . self::text( $row['id'] ?? '' ),
			'data'              => self::pairs(
				array(
					__( 'Source', 'sortcapy' )      => $source,
					__( 'Item', 'sortcapy' )        => self::text( $row['object_type'] ?? '' ) . ' #' . self::text( $row['object_id'] ?? '' ),
					__( 'Decision', 'sortcapy' )    => '#' . self::text( $row['decision_id'] ?? '' ),
					__( 'Category', 'sortcapy' )    => self::text( $row['label'] ?? '' ),
					__( 'Confidence', 'sortcapy' )  => $confidence,
					__( 'Error', 'sortcapy' )       => self::text( $row['error_code'] ?? '' ),
					__( 'Provider', 'sortcapy' )    => self::text( $row['provider'] ?? '' ),
					__( 'Model', 'sortcapy' )       => self::text( $row['model'] ?? '' ),
					__( 'Images sent', 'sortcapy' ) => self::text( $row['images_sent'] ?? '0' ),
					__( 'Date (UTC)', 'sortcapy' )  => self::text( $row['created_at'] ?? '' ),
				)
			),
		);
	}

	/**
	 * Export item of a review made by the person.
	 *
	 * @param array<string, mixed> $row Feedback row.
	 * @return array{group_id: string, group_label: string, group_description: string, item_id: string, data: list<array{name: string, value: string}>}
	 */
	private function feedback_item( array $row ): array {
		return array(
			'group_id'          => 'sortcapy-reviews',
			'group_label'       => __( 'SortCapy reviews', 'sortcapy' ),
			'group_description' => __( 'Decisions you confirmed or corrected in SortCapy.', 'sortcapy' ),
			'item_id'           => 'sortcapy-feedback-' . self::text( $row['id'] ?? '' ),
			'data'              => self::pairs(
				array(
					__( 'Source', 'sortcapy' )             => self::text( $row['source'] ?? '' ),
					__( 'Category predicted', 'sortcapy' ) => self::text( $row['predicted'] ?? '' ),
					__( 'Category chosen', 'sortcapy' )    => self::text( $row['label'] ?? '' ),
					__( 'Type', 'sortcapy' )               => self::text( $row['feedback_type'] ?? '' ),
					__( 'Date (UTC)', 'sortcapy' )         => self::text( $row['created_at'] ?? '' ),
				)
			),
		);
	}

	/**
	 * Export item of a bulk job started by the person.
	 *
	 * @param array<string, mixed> $row Job row.
	 * @return array{group_id: string, group_label: string, group_description: string, item_id: string, data: list<array{name: string, value: string}>}
	 */
	private function job_item( array $row ): array {
		return array(
			'group_id'          => 'sortcapy-jobs',
			'group_label'       => __( 'SortCapy bulk jobs', 'sortcapy' ),
			'group_description' => __( 'Bulk clean-up jobs you started.', 'sortcapy' ),
			'item_id'           => 'sortcapy-job-' . self::text( $row['id'] ?? '' ),
			'data'              => self::pairs(
				array(
					__( 'Source', 'sortcapy' )        => self::text( $row['source'] ?? '' ),
					__( 'Status', 'sortcapy' )        => self::text( $row['status'] ?? '' ),
					__( 'Items', 'sortcapy' )         => self::text( $row['total'] ?? '' ),
					__( 'Processed', 'sortcapy' )     => self::text( $row['processed'] ?? '' ),
					__( 'Started (UTC)', 'sortcapy' ) => self::text( $row['created_at'] ?? '' ),
					__( 'Ended (UTC)', 'sortcapy' )   => self::text( $row['finished_at'] ?? '' ),
				)
			),
		);
	}

	/**
	 * Name/value pairs, without the empty values.
	 *
	 * @param array<string, string> $values Label => value.
	 * @return list<array{name: string, value: string}>
	 */
	private static function pairs( array $values ): array {
		$pairs = array();
		foreach ( $values as $name => $value ) {
			if ( '' !== $value ) {
				$pairs[] = array(
					'name'  => (string) $name,
					'value' => $value,
				);
			}
		}
		return $pairs;
	}

	/**
	 * A scalar column as text.
	 *
	 * @param mixed $value Column value.
	 */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
