<?php
/**
 * Signals derived from a WooCommerce order.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\WooCommerce;

use SortCapy\Sources\Comments\CommentsSource;
use SortCapy\Sources\Forms\PersonalData;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

/**
 * What the model reads about an order: signals computed on the site, never
 * the personal data they come from. The name, e-mail address, postal
 * addresses, phone number, IP address, company and the customer's note are
 * read here only to compute a signal (a type of e-mail domain, whether two
 * countries match, how many orders came from the same IP address) and are
 * never part of the state. The remaining texts (product, payment and
 * shipping method names) go through PersonalData::scrub().
 *
 * The country of the IP address is the one WooCommerce's own geolocation
 * found during the checkout (remember_ip_country()): from the CDN's headers
 * or the MaxMind database when the store has set it up, never from an
 * outside service. Without it, the signal is left out.
 */
final class OrderSignals {

	/**
	 * Order meta: country of the customer's IP address at checkout.
	 */
	public const IP_COUNTRY = '_sortcapy_ip_country';

	/**
	 * Days of orders the store average is computed over.
	 */
	public const AVERAGE_DAYS = 90;

	/**
	 * Transient of the store average (12 hours).
	 */
	public const AVERAGE_CACHE = 'sortcapy_orders_average';

	/**
	 * Most order lines sent.
	 */
	public const MAX_ITEMS = 10;

	/**
	 * Most other orders counted (previous paid orders, orders of the last 24 hours).
	 */
	public const OTHERS_MAX = 50;

	/**
	 * Throwaway e-mail domains (the most common ones; `sortcapy/orders/disposable_domains` adds others).
	 */
	public const DISPOSABLE = array(
		'10minutemail.com',
		'20minutemail.com',
		'33mail.com',
		'anonaddy.me',
		'burnermail.io',
		'discard.email',
		'dispostable.com',
		'emailondeck.com',
		'fakeinbox.com',
		'fakemail.net',
		'getairmail.com',
		'getnada.com',
		'guerrillamail.biz',
		'guerrillamail.com',
		'guerrillamail.de',
		'guerrillamail.net',
		'guerrillamail.org',
		'guerrillamailblock.com',
		'harakirimail.com',
		'inboxbear.com',
		'incognitomail.org',
		'jetable.org',
		'mail-temp.com',
		'mailcatch.com',
		'maildrop.cc',
		'mailinator.com',
		'mailinator.net',
		'mailnesia.com',
		'mailpoof.com',
		'mintemail.com',
		'mohmal.com',
		'moakt.com',
		'mytemp.email',
		'nada.email',
		'sharklasers.com',
		'spam4.me',
		'spambox.us',
		'spamgourmet.com',
		'tempail.com',
		'temp-mail.io',
		'temp-mail.org',
		'tempmail.com',
		'tempmail.net',
		'tempmailo.com',
		'tempr.email',
		'throwawaymail.com',
		'trashmail.com',
		'trashmail.de',
		'trashmail.net',
		'yopmail.com',
		'yopmail.fr',
		'yopmail.net',
	);

	/**
	 * Free webmail domains (`sortcapy/orders/webmail_domains` adds others).
	 */
	public const WEBMAIL = array(
		'aol.com',
		'free.fr',
		'gmail.com',
		'gmx.com',
		'gmx.de',
		'gmx.fr',
		'googlemail.com',
		'hotmail.com',
		'hotmail.fr',
		'icloud.com',
		'laposte.net',
		'live.com',
		'mail.com',
		'mail.ru',
		'me.com',
		'msn.com',
		'orange.fr',
		'outlook.com',
		'outlook.fr',
		'proton.me',
		'protonmail.com',
		'qq.com',
		'sfr.fr',
		'web.de',
		'yahoo.com',
		'yahoo.fr',
		'yandex.ru',
		'zoho.com',
	);

	/**
	 * Builds the signals.
	 *
	 * @param OrderTables $tables Order queries.
	 */
	public function __construct( private OrderTables $tables ) {
	}

	/**
	 * Most characters of the customer's note sent.
	 */
	public const NOTE_MAX = 500;

	/**
	 * The customer's note, plain text, without the personal data a simple
	 * check can find: e-mail addresses and phone numbers (PersonalData::scrub())
	 * and the order's own names, company and address, found as they are in the
	 * text, whatever their case. At most NOTE_MAX characters.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function masked_note( WC_Order $order ): string {
		$note = CommentsSource::normalize( (string) $order->get_customer_note() );
		if ( '' === $note ) {
			return '';
		}
		$known = array();
		foreach ( array( 'billing', 'shipping' ) as $kind ) {
			foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'postcode' ) as $part ) {
				$getter = 'get_' . $kind . '_' . $part;
				$value  = is_callable( array( $order, $getter ) ) ? trim( (string) $order->$getter() ) : '';
				if ( mb_strlen( $value ) >= 2 ) {
					$known[ $value ] = mb_strlen( $value );
				}
			}
		}
		// The longest first: "12 rue des Lilas" before "Lilas".
		arsort( $known );
		foreach ( array_keys( $known ) as $value ) {
			$note = (string) preg_replace( '/(?<![\p{L}\p{N}])' . preg_quote( (string) $value, '/' ) . '(?![\p{L}\p{N}])/iu', PersonalData::PROVIDED, $note );
		}
		return mb_substr( PersonalData::scrub( $note ), 0, self::NOTE_MAX );
	}

	/**
	 * The state sent to the model.
	 *
	 * @param WC_Order $order Order.
	 * @param bool     $note  Whether the customer's note is sent (only when
	 *                        the shop has labels, Source API 1.8), masked.
	 * @return array<string, mixed>
	 */
	public function state( WC_Order $order, bool $note = false ): array {
		$billing  = (string) $order->get_billing_country();
		$shipping = $order->has_shipping_address() ? (string) $order->get_shipping_country() : '';
		$ip       = (string) $order->get_meta( self::IP_COUNTRY, true, 'edit' );
		$known    = array_values( array_filter( array( $billing, $shipping, $ip ) ) );
		$total    = (float) $order->get_total();
		$average  = $this->average();
		$subtotal = (float) $order->get_subtotal();
		$discount = (float) $order->get_discount_total();
		$created  = $order->get_date_created();

		$items = array();
		$count = 0;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$count += (int) $item->get_quantity();
			if ( count( $items ) < self::MAX_ITEMS ) {
				$items[] = array_filter(
					array(
						'product'  => self::clean( $item->get_name() ),
						'quantity' => (int) $item->get_quantity(),
						'category' => self::category( $item->get_product() ),
					),
					static fn ( $value ): bool => '' !== $value
				);
			}
		}

		$state = array(
			'type'                            => 'online store order',
			'site_language'                   => str_replace( '_', '-', get_locale() ),
			'store_country'                   => function_exists( 'wc_get_base_location' ) ? (string) ( wc_get_base_location()['country'] ?? '' ) : '',
			'currency'                        => $order->get_currency(),
			'total'                           => round( $total, 2 ),
			'total_vs_store_average'          => self::ratio( $total, $average ),
			'item_count'                      => $count,
			'distinct_products'               => count( $items ),
			'items'                           => $items,
			'customer'                        => $this->customer( $order ),
			'email_domain'                    => self::email_domain_type( (string) $order->get_billing_email() ),
			'billing_country'                 => $billing,
			'shipping_country'                => $shipping,
			'ip_country'                      => $ip,
			'countries_match'                 => count( $known ) < 2 ? null : 1 === count( array_unique( $known ) ),
			'company_given'                   => '' !== trim( (string) $order->get_billing_company() ),
			'shipping_same_as_billing'        => $order->has_shipping_address() ? self::same_address( self::address( $order, 'billing' ), self::address( $order, 'shipping' ) ) : null,
			'payment_method'                  => self::clean( (string) $order->get_payment_method_title() ),
			'shipping_method'                 => self::clean( (string) $order->get_shipping_method() ),
			'coupon_used'                     => array() !== $order->get_coupon_codes(),
			'discount_percent'                => $subtotal > 0 && $discount > 0 ? (int) round( 100 * $discount / $subtotal ) : null,
			'orders_same_ip_24h'              => $this->recent( $order, 'customer_ip_address', (string) $order->get_customer_ip_address(), array() ),
			'failed_orders_same_customer_24h' => $this->recent( $order, 'billing_email', (string) $order->get_billing_email(), array( 'failed', 'cancelled' ) ),
			'has_customer_note'               => $note ? null : '' !== trim( (string) $order->get_customer_note() ),
			'customer_note'                   => $note ? self::masked_note( $order ) : null,
			'local_hour'                      => null === $created ? null : (int) $created->date_i18n( 'G' ),
			'channel'                         => (string) $order->get_created_via(),
		);

		/**
		 * Filters the signals sent about an order. Add derived signals only:
		 * never a name, an address, an e-mail address, a phone number or an
		 * IP address.
		 *
		 * @param array<string, mixed> $state Signals.
		 * @param WC_Order             $order Order.
		 */
		$state = (array) apply_filters( 'sortcapy/orders/state', $state, $order );
		return array_filter( $state, static fn ( $value ): bool => null !== $value && '' !== $value && array() !== $value );
	}

	/**
	 * Short phrases for the order note: the signals that usually go with
	 * fraud, read from the state (the model's reasons stay its own).
	 *
	 * @param array<string, mixed> $state State.
	 * @return list<string>
	 */
	public static function flags( array $state ): array {
		$flags = array();
		if ( 'disposable' === ( $state['email_domain'] ?? '' ) ) {
			$flags[] = __( 'throwaway e-mail domain', 'sortcapy' );
		}
		if ( false === ( $state['countries_match'] ?? null ) ) {
			$flags[] = __( 'countries differ', 'sortcapy' );
		}
		$ratio = $state['total_vs_store_average'] ?? null;
		if ( is_float( $ratio ) && $ratio >= 3.0 ) {
			/* translators: %s: how many times the store's average order, e.g. 4.2. */
			$flags[] = sprintf( __( '%s × the average order', 'sortcapy' ), number_format_i18n( $ratio, 1 ) );
		}
		$same_ip = $state['orders_same_ip_24h'] ?? 0;
		if ( is_int( $same_ip ) && $same_ip >= 3 ) {
			/* translators: %d: number of orders. */
			$flags[] = sprintf( _n( '%d other order from the same IP address today', '%d other orders from the same IP address today', $same_ip, 'sortcapy' ), $same_ip );
		}
		$failed = $state['failed_orders_same_customer_24h'] ?? 0;
		if ( is_int( $failed ) && $failed >= 2 ) {
			/* translators: %d: number of orders. */
			$flags[] = sprintf( _n( '%d failed order today', '%d failed orders today', $failed, 'sortcapy' ), $failed );
		}
		if ( false === ( $state['shipping_same_as_billing'] ?? null ) ) {
			$flags[] = __( 'shipped to another address', 'sortcapy' );
		}
		return $flags;
	}

	/**
	 * Type of an e-mail address's domain: `disposable`, `free webmail` or
	 * `other` ('' without an address). The domain itself is never sent: a
	 * company's domain names the company.
	 *
	 * @param string $email E-mail address.
	 */
	public static function email_domain_type( string $email ): string {
		$at = strrpos( $email, '@' );
		if ( false === $at ) {
			return '';
		}
		$domain = strtolower( trim( substr( $email, $at + 1 ) ) );
		/**
		 * Throwaway e-mail domains.
		 *
		 * @param list<string> $domains Domains, lowercase.
		 */
		$disposable = (array) apply_filters( 'sortcapy/orders/disposable_domains', self::DISPOSABLE );
		if ( self::matches( $domain, $disposable ) ) {
			return 'disposable';
		}
		/**
		 * Free webmail domains.
		 *
		 * @param list<string> $domains Domains, lowercase.
		 */
		$webmail = (array) apply_filters( 'sortcapy/orders/webmail_domains', self::WEBMAIL );
		return self::matches( $domain, $webmail ) ? 'free webmail' : 'other';
	}

	/**
	 * How many times the store's average order this total is (one decimal),
	 * null without an average.
	 *
	 * @param float $total   Order total.
	 * @param float $average Store average.
	 */
	public static function ratio( float $total, float $average ): ?float {
		return $average > 0 ? round( $total / $average, 1 ) : null;
	}

	/**
	 * Whether two postal addresses are the same, ignoring case, spaces and
	 * punctuation.
	 *
	 * @param array<string, string> $first  Address parts.
	 * @param array<string, string> $second Address parts.
	 */
	public static function same_address( array $first, array $second ): bool {
		$normal = static fn ( array $parts ): string => (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', mb_strtolower( implode( '|', $parts ) ) );
		return $normal( $first ) === $normal( $second );
	}

	/**
	 * Remembers the country of the customer's IP address, during the checkout
	 * request (the headers of a CDN are only there then). Nothing is stored
	 * when WooCommerce cannot geolocate it without an outside service.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function remember_ip_country( WC_Order $order ): void {
		if ( ! class_exists( 'WC_Geolocation' ) ) {
			return;
		}
		// No IP fallback and no API: the CDN's headers or the local database only.
		$location = \WC_Geolocation::geolocate_ip( '', false, false );
		$country  = is_array( $location ) && is_string( $location['country'] ?? null ) ? strtoupper( $location['country'] ) : '';
		if ( 1 === preg_match( '/^[A-Z]{2}$/', $country ) ) {
			$order->update_meta_data( self::IP_COUNTRY, $country );
			$order->save_meta_data();
		}
	}

	/**
	 * The customer: guest or account, paid orders before this one, age of the
	 * account in days.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, mixed>
	 */
	private function customer( WC_Order $order ): array {
		$user_id = (int) $order->get_customer_id();
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
		$key     = $user_id > 0 ? $user_id : (string) $order->get_billing_email();
		$paid    = '' === $key ? 0 : self::others(
			$order,
			array(
				'customer' => $key,
				'type'     => 'shop_order',
				'status'   => wc_get_is_paid_statuses(),
			)
		);
		$age     = false === $user ? null : (int) floor( max( 0, time() - (int) strtotime( (string) $user->user_registered . ' UTC' ) ) / DAY_IN_SECONDS );

		return array_filter(
			array(
				'account'              => false === $user ? 'guest' : 'registered',
				'previous_paid_orders' => $paid,
				'account_age_days'     => $age,
			),
			static fn ( $value ): bool => null !== $value
		);
	}

	/**
	 * Orders with the same value of a field created over the last 24 hours,
	 * this one excluded; null when the value is unknown.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $field    wc_get_orders() argument.
	 * @param string   $value    Value (an IP or e-mail address, compared on the site only).
	 * @param string[] $statuses Statuses, all when empty.
	 */
	private function recent( WC_Order $order, string $field, string $value, array $statuses ): ?int {
		if ( '' === $value ) {
			return null;
		}
		return self::others(
			$order,
			array(
				$field         => $value,
				'type'         => 'shop_order',
				'status'       => array() === $statuses ? 'any' : $statuses,
				'date_created' => '>' . ( time() - DAY_IN_SECONDS ),
			)
		);
	}

	/**
	 * How many orders match a query, this one left out, OTHERS_MAX at most.
	 * The order is left out here rather than by `exclude` (a NOT IN query):
	 * one more identifier is asked for instead.
	 *
	 * @param WC_Order             $order Order.
	 * @param array<string, mixed> $query wc_get_orders() arguments.
	 */
	private static function others( WC_Order $order, array $query ): int {
		$ids    = wc_get_orders(
			array(
				'limit'  => self::OTHERS_MAX + 1,
				'return' => 'ids',
			) + $query
		);
		$others = 0;
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( is_numeric( $id ) && (int) $id !== $order->get_id() ) {
				++$others;
			}
		}
		return min( self::OTHERS_MAX, $others );
	}

	/**
	 * Average total of the paid orders of the last AVERAGE_DAYS days, cached
	 * 12 hours.
	 */
	private function average(): float {
		$cached = get_transient( self::AVERAGE_CACHE );
		if ( is_numeric( $cached ) ) {
			return (float) $cached;
		}
		$average = $this->tables->average_total( array_values( wc_get_is_paid_statuses() ), gmdate( 'Y-m-d H:i:s', time() - self::AVERAGE_DAYS * DAY_IN_SECONDS ) );
		set_transient( self::AVERAGE_CACHE, (string) $average, 12 * HOUR_IN_SECONDS );
		return $average;
	}

	/**
	 * The parts of an address that locate it.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $kind  billing or shipping.
	 * @return array<string, string>
	 */
	private static function address( WC_Order $order, string $kind ): array {
		$parts = array();
		foreach ( array( 'address_1', 'address_2', 'postcode', 'city', 'country' ) as $part ) {
			$getter         = 'get_' . $kind . '_' . $part;
			$parts[ $part ] = is_callable( array( $order, $getter ) ) ? (string) $order->$getter() : '';
		}
		return $parts;
	}

	/**
	 * First product category of a product, '' when none.
	 *
	 * @param WC_Product|false|null $product Product.
	 */
	private static function category( $product ): string {
		if ( ! $product instanceof WC_Product ) {
			return '';
		}
		$id    = $product->get_parent_id() > 0 ? $product->get_parent_id() : $product->get_id();
		$names = wp_get_post_terms( $id, 'product_cat', array( 'fields' => 'names' ) );
		return is_array( $names ) && isset( $names[0] ) ? self::clean( (string) $names[0] ) : '';
	}

	/**
	 * Whether a domain is one of the list or below one of them.
	 *
	 * @param string       $domain Domain.
	 * @param array<mixed> $domains Domains.
	 */
	private static function matches( string $domain, array $domains ): bool {
		foreach ( $domains as $entry ) {
			if ( is_string( $entry ) && '' !== $entry && ( $domain === $entry || str_ends_with( $domain, '.' . $entry ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Plain text, at most 120 characters, without e-mail addresses or phone
	 * numbers.
	 *
	 * @param string $text Text.
	 */
	private static function clean( string $text ): string {
		return mb_substr( PersonalData::scrub( CommentsSource::normalize( $text ) ), 0, 120 );
	}
}
