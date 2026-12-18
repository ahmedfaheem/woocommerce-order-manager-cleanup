<?php
defined( 'ABSPATH' ) || exit;

/**
 * Batched CSV export (read-only). One CSV row per order line item (orders without items get one row),
 * so every product row keeps its link to the parent order.
 */
class WOMC_Exporter {

	const BATCH       = 200;
	const RUN_OPTION  = 'womc_export_run';
	const LAST_OPTION = 'womc_last_export';

	public static function init() {
		add_action( 'wp_ajax_womc_export_start', array( __CLASS__, 'ajax_start' ) );
		add_action( 'wp_ajax_womc_export_batch', array( __CLASS__, 'ajax_batch' ) );
		add_action( 'admin_post_womc_download', array( __CLASS__, 'download' ) );
	}

	public static function export_dir() {
		$u = wp_upload_dir();
		return trailingslashit( $u['basedir'] ) . 'womc-exports/';
	}

	private static function prepare_dir() {
		$dir = self::export_dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		if ( ! file_exists( $dir . 'index.php' ) ) {
			file_put_contents( $dir . 'index.php', "<?php\n// Silence is golden.\n" );
		}
		if ( ! file_exists( $dir . '.htaccess' ) ) {
			file_put_contents( $dir . '.htaccess', "Order deny,allow\nDeny from all\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n" );
		}
		// Purge exports older than 7 days (keep the one referenced by last export).
		$last = get_option( self::LAST_OPTION, array() );
		foreach ( (array) glob( $dir . 'orders-*.csv' ) as $f ) {
			if ( ( empty( $last['file'] ) || basename( $f ) !== $last['file'] ) && filemtime( $f ) < time() - WEEK_IN_SECONDS ) {
				@unlink( $f ); // phpcs:ignore
			}
		}
		return $dir;
	}

	public static function columns() {
		return array(
			'Order ID', 'Order Number', 'Date Created', 'Order Status', 'Customer ID', 'Customer Name',
			'Customer Email', 'Customer Phone', 'Billing Address', 'Shipping Address',
			'Products (Summary)', 'Line Item ID', 'Product ID', 'Variation ID', 'Product SKU', 'Product Name',
			'Quantity', 'Item Subtotal', 'Item Total',
			'Shipping Cost', 'Shipping Tax', 'Total Tax', 'Tax Lines', 'Fees', 'Coupons', 'Discount Total',
			'Payment Method', 'Payment Method Title', 'Order Total', 'Currency', 'CommissionState',
			'Order Metadata (JSON)',
		);
	}

	public static function ajax_start() {
		WOMC_Security::ajax_guard();
		$months = WOMC_Security::get_months_from_request();
		$cutoff = WOMC_Query::cutoff_timestamp( $months );
		$total  = WOMC_Query::count_old( $cutoff );

		if ( 0 === $total ) {
			wp_send_json_error( array( 'message' => 'There are no old orders to export for this period.' ) );
		}
		$dir = self::prepare_dir();
		if ( ! $dir ) {
			wp_send_json_error( array( 'message' => 'Could not create the export directory in uploads.' ) );
		}

		$token = strtolower( wp_generate_password( 20, false, false ) );
		$file  = 'orders-' . gmdate( 'Ymd-His' ) . '-' . $token . '.csv';
		$fh    = fopen( $dir . $file, 'wb' );
		if ( ! $fh ) {
			wp_send_json_error( array( 'message' => 'Could not create the export file.' ) );
		}
		fwrite( $fh, "\xEF\xBB\xBF" ); // UTF-8 BOM for Excel.
		self::put_row( $fh, self::columns() );
		fclose( $fh );

		update_option(
			self::RUN_OPTION,
			array(
				'token'     => $token,
				'file'      => $file,
				'months'    => $months,
				'cutoff'    => $cutoff,
				'total'     => $total,
				'processed' => 0,
				'user'      => get_current_user_id(),
			),
			false
		);
		WOMC_Logger::add( 'export_start', "Export started ({$total} orders, older than " . WOMC_Query::cutoff_label( $cutoff ) . ').' );
		wp_send_json_success( array( 'token' => $token, 'total' => $total ) );
	}

	public static function ajax_batch() {
		WOMC_Security::ajax_guard();
		$token = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
		$run   = get_option( self::RUN_OPTION );
		if ( ! is_array( $run ) || empty( $run['token'] ) || ! hash_equals( $run['token'], $token ) || (int) $run['user'] !== get_current_user_id() ) {
			wp_send_json_error( array( 'message' => 'Invalid export session.' ) );
		}
		$path = self::export_dir() . $run['file'];
		$fh   = fopen( $path, 'ab' );
		if ( ! $fh ) {
			wp_send_json_error( array( 'message' => 'Cannot write to export file.' ) );
		}

		$orders = WOMC_Query::get_batch( $run['cutoff'], self::BATCH, $run['processed'] );
		foreach ( $orders as $order ) {
			foreach ( self::order_rows( $order ) as $row ) {
				self::put_row( $fh, $row );
			}
		}
		fclose( $fh );
		$run['processed'] += count( $orders );
		$done              = empty( $orders ) || $run['processed'] >= $run['total'];

		if ( ! $done ) {
			update_option( self::RUN_OPTION, $run, false );
			wp_send_json_success( array( 'done' => false, 'processed' => $run['processed'], 'total' => $run['total'] ) );
		}

		// Success: record it so deletion is allowed for this exact cutoff.
		update_option(
			self::LAST_OPTION,
			array(
				'token'  => $run['token'],
				'file'   => $run['file'],
				'months' => $run['months'],
				'cutoff' => $run['cutoff'],
				'count'  => $run['processed'],
				'time'   => time(),
				'user'   => $run['user'],
			),
			false
		);
		delete_option( self::RUN_OPTION );
		WOMC_Logger::add( 'export_done', "Export finished: {$run['processed']} orders.", array( 'file' => $run['file'] ) );

		wp_send_json_success(
			array(
				'done'      => true,
				'processed' => $run['processed'],
				'total'     => $run['total'],
				'download'  => self::download_url( $run['token'] ),
			)
		);
	}

	public static function download_url( $token ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=womc_download&token=' . rawurlencode( $token ) ), 'womc_download' );
	}

	public static function download() {
		if ( ! WOMC_Security::user_can_manage() ) {
			wp_die( 'Unauthorized.', 403 );
		}
		check_admin_referer( 'womc_download' );
		$token = isset( $_GET['token'] ) ? sanitize_key( wp_unslash( $_GET['token'] ) ) : '';
		$last  = get_option( self::LAST_OPTION );
		if ( ! is_array( $last ) || empty( $last['token'] ) || ! hash_equals( $last['token'], $token ) ) {
			wp_die( 'Export not found.', 404 );
		}
		$path = self::export_dir() . basename( $last['file'] );
		if ( ! file_exists( $path ) ) {
			wp_die( 'Export file no longer exists.', 404 );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="old-orders-' . gmdate( 'Y-m-d' ) . '.csv"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore
		exit;
	}

	/** Last successful export record, or null. */
	public static function last_export() {
		$last = get_option( self::LAST_OPTION );
		return is_array( $last ) && ! empty( $last['cutoff'] ) ? $last : null;
	}

	/** Is there a successful export (existing file) for exactly this cutoff? */
	public static function has_valid_export( $cutoff ) {
		$last = self::last_export();
		return $last && (int) $last['cutoff'] === (int) $cutoff && file_exists( self::export_dir() . basename( $last['file'] ) );
	}

	/* ------------------------------------------------------------------ */

	private static function put_row( $fh, array $row ) {
		fputcsv( $fh, array_map( array( __CLASS__, 'safe' ), $row ), ',', '"', '\\' );
	}

	/** Neutralise CSV/Excel formula injection (keeps plain phone numbers/negatives intact). */
	private static function safe( $v ) {
		$v = (string) $v;
		if ( '' === $v ) {
			return $v;
		}
		$c = $v[0];
		if ( in_array( $c, array( '=', '@', "\t", "\r" ), true ) ) {
			return "'" . $v;
		}
		if ( ( '+' === $c || '-' === $c ) && ! preg_match( '/^[+-]?[\d\s().,-]+$/', $v ) ) {
			return "'" . $v;
		}
		return $v;
	}

	private static function addr( $html ) {
		return trim( wp_strip_all_tags( str_replace( array( '<br/>', '<br>', '<br />' ), ', ', (string) $html ) ) );
	}

	private static function order_rows( WC_Order $order ) {
		$date = $order->get_date_created();
		$date = $date ? $date->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' ) : '';

		$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		if ( '' === $name ) {
			$name = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
		}

		$items   = $order->get_items( 'line_item' );
		$summary = array();
		foreach ( $items as $item ) {
			$summary[] = $item->get_name() . ' x' . $item->get_quantity();
		}

		$tax_lines = array();
		foreach ( $order->get_items( 'tax' ) as $t ) {
			$tax_lines[] = $t->get_label() . ': ' . ( (float) $t->get_tax_total() + (float) $t->get_shipping_tax_total() );
		}
		$fees = array();
		foreach ( $order->get_items( 'fee' ) as $f ) {
			$fees[] = $f->get_name() . ': ' . $f->get_total();
		}
		$coupons = array();
		foreach ( $order->get_items( 'coupon' ) as $c ) {
			$coupons[] = $c->get_code() . ': ' . $c->get_discount();
		}

		$meta = array();
		$commission = '';
		foreach ( $order->get_meta_data() as $m ) {
			$d   = $m->get_data();
			$val = is_scalar( $d['value'] ) ? (string) $d['value'] : wp_json_encode( $d['value'] );
			$meta[ $d['key'] ] = $val;
			if ( '' === $commission && in_array( strtolower( ltrim( $d['key'], '_' ) ), array( 'commissionstate', 'commission_state' ), true ) ) {
				$commission = $val;
			}
		}

		$common_head = array(
			$order->get_id(), $order->get_order_number(), $date, $order->get_status(),
			$order->get_customer_id(), $name, $order->get_billing_email(), $order->get_billing_phone(),
			self::addr( $order->get_formatted_billing_address( '' ) ),
			self::addr( $order->get_formatted_shipping_address( '' ) ),
			implode( ' | ', $summary ),
		);
		$common_tail = array(
			$order->get_shipping_total(), $order->get_shipping_tax(), $order->get_total_tax(),
			implode( ' | ', $tax_lines ), implode( ' | ', $fees ), implode( ' | ', $coupons ), $order->get_discount_total(),
			$order->get_payment_method(), $order->get_payment_method_title(), $order->get_total(), $order->get_currency(),
			$commission, wp_json_encode( $meta, JSON_UNESCAPED_UNICODE ),
		);

		$rows = array();
		foreach ( $items as $item_id => $item ) {
			$product = $item->get_product();
			$rows[]  = array_merge(
				$common_head,
				array(
					$item_id, $item->get_product_id(), $item->get_variation_id(),
					$product ? $product->get_sku() : '', $item->get_name(), $item->get_quantity(),
					$item->get_subtotal(), $item->get_total(),
				),
				$common_tail
			);
		}
		if ( ! $rows ) {
			$rows[] = array_merge( $common_head, array( '', '', '', '', '', '', '', '' ), $common_tail );
		}
		return $rows;
	}
}
