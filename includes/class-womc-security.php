<?php
defined( 'ABSPATH' ) || exit;

class WOMC_Security {

	const NONCE_ACTION = 'womc_nonce';

	/** Administrator only: manage_options AND administrator role (or network super admin). */
	public static function user_can_manage() {
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		$user = wp_get_current_user();
		return in_array( 'administrator', (array) $user->roles, true ) || is_super_admin( $user->ID );
	}

	/** Guard for AJAX handlers: nonce + capability, else JSON error. */
	public static function ajax_guard() {
		if ( ! self::user_can_manage() ) {
			wp_send_json_error( array( 'message' => 'Unauthorized.' ), 403 );
		}
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed. Reload the page.' ), 403 );
		}
	}

	/** Validated number of months (1-120), default 3. */
	public static function get_months_from_request() {
		$months = isset( $_POST['months'] ) ? absint( wp_unslash( $_POST['months'] ) ) : 3; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $months < 1 || $months > 120 ) {
			wp_send_json_error( array( 'message' => 'Months must be between 1 and 120.' ) );
		}
		return $months;
	}
}
