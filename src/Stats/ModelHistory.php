<?php
/**
 * History of the selected provider and model.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Stats;

use SortCapy\Jev\Clock;
use SortCapy\Settings\Settings;

/**
 * Notes every change of the selected provider or model, whatever made it
 * (Settings screen, onboarding, `wp sortcapy provider use`), by watching the
 * settings option. The Accuracy screen compares the weeks before and after
 * each change.
 *
 * The option keeps who made the change (user ID), for the site's own
 * records; it is never returned by the REST API nor exported, and the
 * personal data eraser removes it.
 *
 * @phpstan-type Entry array{at: string|null, provider: string, model: string, user_id: int}
 */
final class ModelHistory {

	public const OPTION = 'sortcapy_model_history';

	/**
	 * Entries kept, newest last.
	 */
	public const MAX = 50;

	/**
	 * Whether changes are being ignored (without_recording()).
	 *
	 * @var bool
	 */
	private bool $silent = false;

	/**
	 * Builds the service.
	 *
	 * @param Settings $settings Settings (reads a selection from the option).
	 * @param Clock    $clock    Clock.
	 */
	public function __construct( private Settings $settings, private Clock $clock ) {
	}

	/**
	 * Notes a change of selection (update_option_sortcapy_settings and
	 * add_option_sortcapy_settings). The first change also notes the selection it
	 * replaced, with an unknown start (null).
	 *
	 * @param mixed $previous Previous option value.
	 * @param mixed $value    New option value.
	 */
	public function on_change( mixed $previous, mixed $value ): void {
		if ( $this->silent ) {
			return;
		}
		$before = $this->settings->selection_of( is_array( $previous ) ? $previous : array() );
		$after  = $this->settings->selection_of( is_array( $value ) ? $value : array() );
		if ( $before === $after ) {
			return;
		}

		$entries = $this->entries();
		if ( array() === $entries ) {
			$entries[] = $before + array(
				'at'      => null,
				'user_id' => 0,
			);
		}
		$last = $entries[ count( $entries ) - 1 ];
		if ( $last['provider'] === $after['provider'] && $last['model'] === $after['model'] ) {
			return;
		}
		$entries[] = $after + array(
			'at'      => gmdate( 'Y-m-d H:i:s', (int) $this->clock->now() ),
			'user_id' => get_current_user_id(),
		);
		update_option( self::OPTION, array_slice( $entries, -self::MAX ), false );
	}

	/**
	 * Runs a write that keeps the model in use and only stores its name: not
	 * a change of selection.
	 *
	 * @param callable(): void $write Write.
	 */
	public function without_recording( callable $write ): void {
		$this->silent = true;
		try {
			$write();
		} finally {
			$this->silent = false;
		}
	}

	/**
	 * Every entry, oldest first.
	 *
	 * @return list<Entry>
	 */
	public function entries(): array {
		$stored  = get_option( self::OPTION, array() );
		$entries = array();
		foreach ( is_array( $stored ) ? $stored : array() as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['provider'] ?? null ) || ! is_string( $entry['model'] ?? null ) ) {
				continue;
			}
			$at        = $entry['at'] ?? null;
			$entries[] = array(
				'at'       => is_string( $at ) ? $at : null,
				'provider' => $entry['provider'],
				'model'    => $entry['model'],
				'user_id'  => is_numeric( $entry['user_id'] ?? null ) ? (int) $entry['user_id'] : 0,
			);
		}
		return $entries;
	}

	/**
	 * The changes (entries with a date), without the user: what may be shown.
	 *
	 * @return list<array{at: string, provider: string, model: string, previous_provider: string, previous_model: string}>
	 */
	public function changes(): array {
		$changes  = array();
		$previous = null;
		foreach ( $this->entries() as $entry ) {
			if ( null !== $entry['at'] && null !== $previous ) {
				$changes[] = array(
					'at'                => $entry['at'],
					'provider'          => $entry['provider'],
					'model'             => $entry['model'],
					'previous_provider' => $previous['provider'],
					'previous_model'    => $previous['model'],
				);
			}
			$previous = $entry;
		}
		return $changes;
	}

	/**
	 * Removes a user from the history (personal data eraser).
	 *
	 * @param int $user_id User identifier.
	 * @return int Entries changed.
	 */
	public function forget_user( int $user_id ): int {
		$entries = $this->entries();
		$changed = 0;
		foreach ( $entries as $i => $entry ) {
			if ( $user_id > 0 && $entry['user_id'] === $user_id ) {
				$entries[ $i ]['user_id'] = 0;
				++$changed;
			}
		}
		if ( $changed > 0 ) {
			update_option( self::OPTION, $entries, false );
		}
		return $changed;
	}
}
