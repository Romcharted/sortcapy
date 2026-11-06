<?php
/**
 * Keeps held accounts out.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Registrations;

use WP_Error;
use WP_User;

/**
 * An account SortCapy holds for approval, or that a reviewer refused, cannot
 * log in:
 *
 * - `wp_authenticate_user` (wp-includes/user.php, wp_authenticate_username_password()
 *   and wp_authenticate_email_password()) returns an error for it;
 * - `woocommerce_registration_auth_new_customer` (WC_Form_Handler::process_registration())
 *   stops WooCommerce from signing the new customer in.
 *
 * The account stays: an administrator approves it from the Users screen
 * ("Approve") or by correcting its SortCapy label.
 */
final class AccountGate {

	/**
	 * Callback of wp_authenticate_user.
	 *
	 * @param mixed $user User or error (filter value).
	 * @return mixed
	 */
	public function authenticate( mixed $user ): mixed {
		if ( ! $user instanceof WP_User || RegistrationsSource::can_log_in( (int) $user->ID ) ) {
			return $user;
		}
		$blocked = RegistrationsSource::STATE_BLOCKED === get_user_meta( (int) $user->ID, RegistrationsSource::ACCOUNT, true );
		return new WP_Error(
			$blocked ? 'sortcapy_account_blocked' : 'sortcapy_account_awaiting_approval',
			'<strong>' . esc_html__( 'Error:', 'sortcapy' ) . '</strong> ' . ( $blocked
				? esc_html__( 'This account has been disabled. Contact the site owner if you think this is a mistake.', 'sortcapy' )
				: esc_html__( 'Your account is waiting for approval by the site owner. You will be able to log in once it is approved.', 'sortcapy' ) )
		);
	}

	/**
	 * Callback of woocommerce_registration_auth_new_customer.
	 *
	 * @param mixed $authenticate Whether WooCommerce signs the customer in.
	 * @param mixed $customer_id  New customer.
	 * @return mixed
	 */
	public function wc_auth_new_customer( mixed $authenticate, mixed $customer_id ): mixed {
		if ( is_numeric( $customer_id ) && ! RegistrationsSource::can_log_in( (int) $customer_id ) ) {
			return false;
		}
		return $authenticate;
	}
}
