<?php
defined( 'ABSPATH' ) || exit;

class WOMC_Logger {

	const OPTION = 'womc_log';
	const MAX    = 100;

	public static function add( $type, $message, $context = array() ) {
		$log = get_option( self::OPTION, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$user = wp_get_current_user();
		array_unshift(
			$log,
			array(
				'time'    => time(),
				'type'    => sanitize_key( $type ),
				'user'    => $user && $user->ID ? $user->user_login : 'system',
				'message' => sanitize_text_field( $message ),
				'context' => $context,
			)
		);
		update_option( self::OPTION, array_slice( $log, 0, self::MAX ), false );
	}

	public static function all() {
		$log = get_option( self::OPTION, array() );
		return is_array( $log ) ? $log : array();
	}
}
