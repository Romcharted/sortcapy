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
	 * One decision.
	 *
	 * @param array<string, mixed> $row          Decisions row.
	 * @param bool                 $with_preview Whether to load the object preview.
	 * @return array<string, mixed>
	 */
	public function present( array $row, bool $with_preview = true ): array {
		$source    = $this->registry->get( (string) $row['source'] );
		$object_id = (int) $row['object_id'];
		$label     = isset( $row['label'] ) && is_string( $row['label'] ) ? $row['label'] : null;
		$can       = null !== $source && $source->can_review( $object_id );
		$preview   = $with_preview && $can && null !== $source ? $source->preview( $object_id ) : null;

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
			'applied_action' => isset( $row['applied_action'] ) ? (string) $row['applied_action'] : null,
			'provider'       => (string) $row['provider'],
			'model'          => (string) $row['model'],
			'prompt_version' => (string) $row['prompt_version'],
			'latency_ms'     => isset( $row['latency_ms'] ) ? (int) $row['latency_ms'] : null,
			'cost_nanos'     => (int) $row['cost_nanos'],
			'images_sent'    => (int) ( $row['images_sent'] ?? 0 ),
			'created_at'     => self::utc( (string) $row['created_at'] ),
			'reviewed_at'    => empty( $row['reviewed_at'] ) ? null : self::utc( (string) $row['reviewed_at'] ),
			'reviewed_by'    => empty( $row['reviewed_by'] ) ? null : (int) $row['reviewed_by'],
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
		return $this->present( $row ) + array( 'feedback' => $feedback );
	}

	/**
	 * Every registered Source with the categories a reviewer can choose.
	 *
	 * @return list<array{id: string, label: string, categories: list<array{id: string, label: string, action: string, action_label: string}>}>
	 */
	public function sources(): array {
		$list = array();
		foreach ( $this->registry->all() as $source ) {
			$outcomes = $source->outcomes();
			$list[]   = array(
				'id'         => $source->id(),
				'label'      => $source->label(),
				'categories' => array_map(
					static fn ( Category $category ): array => array(
						'id'           => $category->id,
						'label'        => $category->label,
						'action'       => $category->action,
						'action_label' => $outcomes[ $category->action ] ?? $category->action,
					),
					$this->settings->get( $source )->categories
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
