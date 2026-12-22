<?php
/**
 * Decision rows as shown to reviewers.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Review;

use SortCapy\Db\FeedbackRepository;
use SortCapy\Sources\Category;
use SortCapy\Sources\Registry;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettingsStore;

/**
 * Turns a decisions row into the shape returned by REST and WP-CLI: typed
 * values, the category's name, and a preview of the object when the current
 * user may review it. The raw answers and the object hash are never exposed.
 */
final class DecisionPresenter {

	/**
	 * Builds the presenter.
	 *
	 * @param Registry            $registry Sources.
	 * @param SourceSettingsStore $settings Source settings.
	 * @param FeedbackRepository  $feedback Feedback table.
	 */
	public function __construct(
		private Registry $registry,
		private SourceSettingsStore $settings,
		private FeedbackRepository $feedback,
	) {
	}

	/**
	 * Several decisions, each with what people answered.
	 *
	 * @param array<int, array<string, mixed>> $rows Decisions rows.
	 * @phpstan-param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	public function present_all( array $rows ): array {
		$reviewed = array_filter( $rows, static fn ( array $row ): bool => ! empty( $row['reviewed_at'] ) );
		$answers  = $this->feedback->latest_labels( array_values( array_map( static fn ( array $row ): int => (int) $row['id'], $reviewed ) ) );
		return array_map( fn ( array $row ): array => $this->present( $row, true, $answers[ (int) $row['id'] ] ?? null ), $rows );
	}

	/**
	 * One decision.
	 *
	 * @param array<string, mixed> $row          Decisions row.
	 * @param bool                 $with_preview Whether to load the object preview.
	 * @param string|null          $answer       Category a person chose, null when unknown.
	 * @return array<string, mixed>
	 */
	public function present( array $row, bool $with_preview = true, ?string $answer = null ): array {
		$source    = $this->registry->get( (string) $row['source'] );
		$object_id = (int) $row['object_id'];
		$label     = isset( $row['label'] ) && is_string( $row['label'] ) ? $row['label'] : null;
		$can       = null !== $source && $source->can_review( $object_id );
		$preview   = $with_preview && $can && null !== $source ? $source->preview( $object_id ) : null;
		$action    = isset( $row['applied_action'] ) ? (string) $row['applied_action'] : null;
		$reviewer  = empty( $row['reviewed_by'] ) ? null : (int) $row['reviewed_by'];
		$user      = null === $reviewer ? false : get_userdata( $reviewer );

		return array(
			'id'             => (int) $row['id'],
			'source'         => (string) $row['source'],
			'source_label'   => null === $source ? (string) $row['source'] : $source->label(),
			'object_type'    => (string) $row['object_type'],
			'object_id'      => $object_id,
			'context'        => (string) $row['context'],
			'label'          => $label,
			'label_name'     => null === $label || null === $source ? null : $this->category_name( $source, $label ),
			'confidence'     => is_numeric( $row['confidence'] ?? null ) ? (float) $row['confidence'] : null,
			'status'         => (string) $row['status'],
			'error_code'     => isset( $row['error_code'] ) ? (string) $row['error_code'] : null,
			'applied_action' => $action,
			'action_label'   => null === $action || null === $source ? null : ( $source->outcomes()[ $action ] ?? null ),
			'provider'       => (string) $row['provider'],
			'model'          => (string) $row['model'],
			'prompt_version' => (string) $row['prompt_version'],
			'latency_ms'     => isset( $row['latency_ms'] ) ? (int) $row['latency_ms'] : null,
			'cost_nanos'     => (int) $row['cost_nanos'],
			'images_sent'    => (int) ( $row['images_sent'] ?? 0 ),
			'created_at'     => self::utc( (string) $row['created_at'] ),
			'reviewed_at'    => empty( $row['reviewed_at'] ) ? null : self::utc( (string) $row['reviewed_at'] ),
			'reviewed_by'    => $reviewer,
			'reviewer'       => null === $reviewer ? null : array(
				'name' => false === $user ? '' : $user->display_name,
				'you'  => get_current_user_id() === $reviewer,
			),
			'answer'         => $answer,
			'answer_name'    => null === $answer || null === $source ? null : $this->category_name( $source, $answer ),
			'can_review'     => $can,
			'object'         => null === $preview ? null : $preview->to_array(),
		);
	}

	/**
	 * One decision with its feedback rows.
	 *
	 * @param array<string, mixed> $row Decisions row.
	 * @return array<string, mixed>
	 */
	public function present_with_feedback( array $row ): array {
		$feedback = array();
		foreach ( $this->feedback->for_decision( (int) $row['id'] ) as $signal ) {
			$feedback[] = array(
				'id'            => (int) $signal['id'],
				'predicted'     => isset( $signal['predicted'] ) ? (string) $signal['predicted'] : null,
				'label'         => (string) $signal['label'],
				'is_correct'    => 1 === (int) $signal['is_correct'],
				'feedback_type' => (string) $signal['feedback_type'],
				'user_id'       => empty( $signal['user_id'] ) ? null : (int) $signal['user_id'],
				'created_at'    => self::utc( (string) $signal['created_at'] ),
			);
		}
		$last = end( $feedback );
		return $this->present( $row, true, false === $last ? null : $last['label'] ) + array( 'feedback' => $feedback );
	}

	/**
	 * Every registered Source with the categories a reviewer can choose, and
	 * the confidence from which SortCapy acts: below `review_floor` a person
	 * decides, from `auto_threshold` on the category's action is applied.
	 *
	 * @return list<array{id: string, label: string, review_floor: float, categories: list<array{id: string, label: string, description: string, action: string, action_label: string, auto_threshold: float}>}>
	 */
	public function sources(): array {
		$list = array();
		foreach ( $this->registry->all() as $source ) {
			$outcomes = $source->outcomes();
			$settings = $this->settings->get( $source );
			$list[]   = array(
				'id'           => $source->id(),
				'label'        => $source->label(),
				'review_floor' => $settings->review_floor,
				'categories'   => array_map(
					static fn ( Category $category ): array => array(
						'id'             => $category->id,
						'label'          => $category->label,
						'description'    => $category->description,
						'action'         => $category->action,
						'action_label'   => $outcomes[ $category->action ] ?? $category->action,
						'auto_threshold' => $settings->auto_threshold_for( $category->id ),
					),
					$settings->categories
				),
			);
		}
		return $list;
	}

	/**
	 * Name of a category, or null if it was removed since.
	 *
	 * @param Source $source Source.
	 * @param string $id     Category identifier.
	 */
	private function category_name( Source $source, string $id ): ?string {
		return $this->settings->get( $source )->category( $id )?->label;
	}

	/**
	 * ISO 8601 date with its UTC offset, from a UTC MySQL datetime. Unlike
	 * mysql_to_rfc3339(), the offset is explicit, so browsers do not read
	 * the value as local time.
	 *
	 * @param string $mysql UTC datetime (Y-m-d H:i:s).
	 */
	public static function utc( string $mysql ): string {
		$time = strtotime( $mysql . ' UTC' );
		return false === $time ? '' : gmdate( 'c', $time );
	}
}
