<?php
/**
 * Global circuit breaker.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * Every call is skipped until the stored time, shared by every caller of the
 * site:
 *
 * - after a 429 without Retry-After, or when retries are exhausted: early
 *   retries would fail anyway and keep the provider overloaded;
 * - after a refused key or account (401, 402, 403), for KEY_REFUSED_COOL_DOWN:
 *   every visitor would otherwise pay a failing round trip until the owner
 *   fixes the key. Saving the settings or a key closes it at once
 *   (reset_key_refusal()), and so does any successful call.
 *
 * The option keeps the time, the reason and the provider; it was a bare
 * timestamp before lot 20.1, which is still read.
 */
final class CircuitBreaker {

	public const OPTION = 'sortcapy_api_down_until';

	/**
	 * How long a refused key pauses the calls, in seconds.
	 */
	public const KEY_REFUSED_COOL_DOWN = 300.0;

	/**
	 * Builds the breaker.
	 *
	 * @param Clock  $clock  Time source.
	 * @param string $option Option that holds the state: the active model's
	 *                       by default, the shadow model's for its own breaker
	 *                       (Pipeline\Shadow::BREAKER_OPTION, lot 20.2).
	 */
	public function __construct( private Clock $clock, private string $option = self::OPTION ) {
	}

	/**
	 * Whether calls are currently paused.
	 */
	public function is_open(): bool {
		return $this->remaining() > 0;
	}

	/**
	 * Seconds left before calls resume, 0 when closed.
	 */
	public function remaining(): float {
		$until = $this->stored()['until'];
		return null === $until ? 0.0 : max( 0.0, $until - $this->clock->now() );
	}

	/**
	 * Unix time at which calls resume, null when closed.
	 */
	public function until(): ?int {
		return $this->is_open() ? (int) $this->stored()['until'] : null;
	}

	/**
	 * Why the breaker opened, while it is open (null for a breaker opened
	 * before lot 20.1, or closed).
	 */
	public function reason(): ?ErrorKind {
		return $this->is_open() ? $this->stored()['reason'] : null;
	}

	/**
	 * Label of the provider that failed, while the breaker is open.
	 */
	public function provider(): ?string {
		return $this->is_open() ? $this->stored()['provider'] : null;
	}

	/**
	 * Whether the breaker is open because the provider refused the key or the
	 * account.
	 */
	public function is_key_refused(): bool {
		$reason = $this->reason();
		return null !== $reason && ErrorKind::is_key_refused( $reason );
	}

	/**
	 * Pauses calls.
	 *
	 * @param float          $seconds  Duration, clamped between 1 s and 10 min.
	 * @param ErrorKind|null $reason   What made the last call fail.
	 * @param string         $provider Label of the provider that failed.
	 */
	public function trip( float $seconds, ?ErrorKind $reason = null, string $provider = '' ): void {
		$seconds = max( 1.0, min( $seconds, RetryPolicy::RETRY_AFTER_MAX ) );
		update_option(
			$this->option,
			array(
				'until'    => (int) ceil( $this->clock->now() + $seconds ),
				'reason'   => $reason?->value,
				'provider' => $provider,
			),
			false
		);
	}

	/**
	 * Resumes calls.
	 */
	public function reset(): void {
		if ( false !== get_option( $this->option, false ) ) {
			delete_option( $this->option );
		}
	}

	/**
	 * Resumes calls paused by a refused key: the owner changed the settings
	 * or the key, so the next call deserves a try. A breaker opened by an
	 * overloaded provider stays open.
	 */
	public function reset_key_refusal(): void {
		if ( $this->is_key_refused() ) {
			$this->reset();
		}
	}

	/**
	 * State for REST and Site Health.
	 *
	 * @return array{open: bool, until: int|null, until_label: string|null, reason: string|null, provider: string|null, key_refused: bool}
	 */
	public function describe(): array {
		$until = $this->until();
		return array(
			'open'        => $this->is_open(),
			'until'       => $until,
			// In the site's time zone and time format, like the admin notice.
			'until_label' => null === $until ? null : (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $until ),
			'reason'      => $this->reason()?->value,
			'provider'    => $this->provider(),
			'key_refused' => $this->is_key_refused(),
		);
	}

	/**
	 * The stored state, whatever its format.
	 *
	 * @return array{until: float|null, reason: ErrorKind|null, provider: string|null}
	 */
	private function stored(): array {
		$value = get_option( $this->option, 0 );
		if ( is_numeric( $value ) ) {
			// Before lot 20.1: a bare timestamp.
			return array(
				'until'    => (float) $value,
				'reason'   => null,
				'provider' => null,
			);
		}
		if ( ! is_array( $value ) || ! isset( $value['until'] ) || ! is_numeric( $value['until'] ) ) {
			return array(
				'until'    => null,
				'reason'   => null,
				'provider' => null,
			);
		}
		$provider = $value['provider'] ?? null;
		return array(
			'until'    => (float) $value['until'],
			'reason'   => isset( $value['reason'] ) && is_string( $value['reason'] ) ? ErrorKind::tryFrom( $value['reason'] ) : null,
			'provider' => is_string( $provider ) && '' !== $provider ? $provider : null,
		);
	}
}
