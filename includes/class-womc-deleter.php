<?php
defined( 'ABSPATH' ) || exit;

/**
 * Batched permanent deletion through WooCommerce CRUD ($order->delete(true)). No direct SQL.
 */
class WOMC_Deleter {

	const BATCH       = 25;
	const LOCK_OPTION = 'womc_delete_lock';
	const RUN_OPTION  = 'womc_delete_run';
	const LOCK_TTL    = 120; // seconds without a heartbeat before a lock is considered stale.
	const MAX_FAILED  = 200;

	public static function init() {
		add_action( 'wp_ajax_womc_delete_start', array( __CLASS__, 'ajax_start' ) );
		add_action( 'wp_ajax_womc_delete_batch', array( __CLASS__, 'ajax_batch' ) );
	}

	/* ---------------- lock ---------------- */

	private static function acquire_lock( $token ) {
		$lock = array( 'time' => time(), 'user' => get_current_user_id(), 'token' => $token );
		if ( add_option( self::LOCK_OPTION, $lock, '', 'no' ) ) { // atomic: fails if it exists.
			return true;
		}
		$existing = get_option( self::LOCK_OPTION );
		if ( ! is_array( $existing ) || empty( $existing['time'] ) || $existing['time'] < time() - self::LOCK_TTL ) {
			delete_option( self::LOCK_OPTION );
			return (bool) add_option( self::LOCK_OPTION, $lock, '', 'no' );
		}
		return false;
	}

	private static function refresh_lock( $token ) {
		$lock = get_option( self::LOCK_OPTION );
		if ( ! is_array( $lock ) || empty( $lock['token'] ) || ! hash_equals( $lock['token'], $token ) ) {
			return false;
		}
		$lock['time'] = time();
		update_option( self::LOCK_OPTION, $lock, false );
		return true;
	}

	private static function release_lock() {
		delete_option( self::LOCK_OPTION );
		delete_option( self::RUN_OPTION );
	}

	/* ---------------- ajax ---------------- */

	public static function ajax_start() {
		WOMC_Security::ajax_guard();
		$months = WOMC_Security::get_months_from_request();
		$cutoff = WOMC_Query::cutoff_timestamp( $months );

		$confirm = isset( $_POST['confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) : '';
		if ( 'DELETE' !== $confirm ) {
			wp_send_json_error( array( 'message' => 'Confirmation text must be exactly DELETE.' ) );
		}
		if ( ! WOMC_Exporter::has_valid_export( $cutoff ) ) {
			wp_send_json_error( array( 'message' => 'Deletion blocked: run a successful Export for this exact period first.' ) );
		}
		$total = WOMC_Query::count_old( $cutoff );
		if ( 0 === $total ) {
			wp_send_json_error( array( 'message' => 'There are no old orders to delete.' ) );
		}

		$token = strtolower( wp_generate_password( 20, false, false ) );
		if ( ! self::acquire_lock( $token ) ) {
			wp_send_json_error( array( 'message' => 'Another deletion is already running. Wait for it to finish.' ) );
		}
		update_option(
			self::RUN_OPTION,
			array(
				'token'      => $token,
				'cutoff'     => $cutoff,
				'months'     => $months,
				'total'      => $total,
				'deleted'    => 0,
				'failed'     => 0,
				'failed_ids' => array(),
			),
			false
		);
		WOMC_Logger::add( 'delete_start', "Deletion started: {$total} orders older than " . WOMC_Query::cutoff_label( $cutoff ) . '.' );
		wp_send_json_success( array( 'token' => $token, 'total' => $total ) );
	}

	public static function ajax_batch() {
		WOMC_Security::ajax_guard();
		$token = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
		$run   = get_option( self::RUN_OPTION );

		if ( ! is_array( $run ) || empty( $run['token'] ) || ! hash_equals( $run['token'], $token ) || ! self::refresh_lock( $token ) ) {
			wp_send_json_error( array( 'message' => 'Invalid or expired deletion session.' ) );
		}
		// Re-verify the export gate on every batch.
		if ( ! WOMC_Exporter::has_valid_export( $run['cutoff'] ) ) {
			self::release_lock();
			wp_send_json_error( array( 'message' => 'Export record missing. Deletion aborted.' ) );
		}

		$orders = WOMC_Query::get_batch( $run['cutoff'], self::BATCH, 0, $run['failed_ids'] );
		foreach ( $orders as $order ) {
			$id = $order->get_id();
			try {
				$created = $order->get_date_created();
				// Hard safety: never touch an order that is not strictly older than the cutoff.
				if ( ! $created || $created->getTimestamp() >= $run['cutoff'] || ! ( $order instanceof WC_Order ) || 'shop_order' !== $order->get_type() ) {
					throw new Exception( 'Order not eligible.' );
				}
				if ( $order->delete( true ) ) {
					$run['deleted']++;
				} else {
					throw new Exception( 'delete() returned false.' );
				}
			} catch ( Throwable $e ) {
				$run['failed']++;
				$run['failed_ids'][] = $id;
			}
		}

		$done = empty( $orders );
		$run['failed_ids'] = array_values( array_unique( $run['failed_ids'] ) );

		if ( $done ) {
			$failed_sample = array_slice( $run['failed_ids'], 0, self::MAX_FAILED );
			WOMC_Logger::add(
				'delete_done',
				"Deletion finished: {$run['deleted']} deleted, {$run['failed']} failed.",
				array( 'deleted' => $run['deleted'], 'failed' => $run['failed'], 'failed_ids' => $failed_sample )
			);
			self::release_lock();
			wp_send_json_success(
				array(
					'done'       => true,
					'deleted'    => $run['deleted'],
					'failed'     => $run['failed'],
					'total'      => $run['total'],
					'failed_ids' => $failed_sample,
				)
			);
		}

		update_option( self::RUN_OPTION, $run, false );
		wp_send_json_success(
			array(
				'done'    => false,
				'deleted' => $run['deleted'],
				'failed'  => $run['failed'],
				'total'   => $run['total'],
			)
		);
	}
}
