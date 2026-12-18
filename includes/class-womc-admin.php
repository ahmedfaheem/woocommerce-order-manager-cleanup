<?php
defined( 'ABSPATH' ) || exit;

class WOMC_Admin {

	const PAGE_SLUG     = 'womc-order-manager';
	const MONTHS_OPTION = 'womc_months';

	private static $hook = '';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_womc_summary', array( __CLASS__, 'ajax_summary' ) );
	}

	public static function menu() {
		if ( ! WOMC_Security::user_can_manage() ) {
			return; // menu entry is not even registered for other roles.
		}
		self::$hook = add_management_page(
			'Order Manager & Cleanup',
			'Order Manager & Cleanup',
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render' )
		);
	}

	public static function assets( $hook ) {
		if ( ! self::$hook || $hook !== self::$hook || ! WOMC_Security::user_can_manage() ) {
			return;
		}
		wp_enqueue_style( 'womc-admin', WOMC_URL . 'assets/admin.css', array(), filemtime( WOMC_DIR . 'assets/admin.css' ) );
		wp_enqueue_script( 'womc-admin', WOMC_URL . 'assets/admin.js', array( 'jquery' ), filemtime( WOMC_DIR . 'assets/admin.js' ), true );
		wp_localize_script(
			'womc-admin',
			'WOMC',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( WOMC_Security::NONCE_ACTION ),
			)
		);
	}

	public static function saved_months() {
		$m = absint( get_option( self::MONTHS_OPTION, 3 ) );
		return ( $m >= 1 && $m <= 120 ) ? $m : 3;
	}

	/** Summary for the selected period; also persists the chosen value. */
	public static function ajax_summary() {
		WOMC_Security::ajax_guard();
		$months = WOMC_Security::get_months_from_request();
		update_option( self::MONTHS_OPTION, $months, false );
		$cutoff = WOMC_Query::cutoff_timestamp( $months );
		try {
			$total = WOMC_Query::count_old( $cutoff );
			$data  = array(
				'cutoff'       => WOMC_Query::cutoff_label( $cutoff ),
				'total'        => $total,
				'by_status'    => WOMC_Query::counts_by_status( $cutoff ),
				'export_ready' => WOMC_Exporter::has_valid_export( $cutoff ),
			);
		} catch ( Throwable $e ) {
			wp_send_json_error( array( 'message' => 'Error: ' . $e->getMessage() ) );
		}
		wp_send_json_success( $data );
	}

	public static function render() {
		if ( ! WOMC_Security::user_can_manage() ) {
			wp_die( 'You do not have permission to access this page.', 403 );
		}
		$months  = self::saved_months();
		$presets = array( 1, 2, 3, 6, 9, 12 );
		$custom  = ! in_array( $months, $presets, true );
		$last    = WOMC_Exporter::last_export();
		?>
		<div class="wrap womc" data-months="<?php echo esc_attr( $months ); ?>">
			<h1>Order Manager &amp; Cleanup</h1>

			<div class="womc-card">
				<h2>1. Date Filter</h2>
				<label for="womc-months"><strong>Handle orders older than:</strong></label>
				<select id="womc-months">
					<?php foreach ( $presets as $p ) : ?>
						<option value="<?php echo esc_attr( $p ); ?>" <?php selected( ! $custom && $p === $months ); ?>><?php echo esc_html( $p . ( 1 === $p ? ' Month' : ' Months' ) ); ?></option>
					<?php endforeach; ?>
					<option value="custom" <?php selected( $custom ); ?>>Custom Number of Months</option>
				</select>
				<input type="number" id="womc-custom" min="1" max="120" value="<?php echo esc_attr( $months ); ?>" style="width:80px;<?php echo $custom ? '' : 'display:none;'; ?>">
				<p>Cutoff date (site timezone <?php echo esc_html( wp_timezone_string() ); ?>): <strong id="womc-cutoff">â€¦</strong></p>
				<p class="description">Only orders created <em>before</em> this date are affected.</p>
			</div>

			<div class="womc-card">
				<h2>2. Orders Summary</h2>
				<p>Total old orders: <strong id="womc-total">â€¦</strong></p>
				<table class="widefat striped" id="womc-status-table" style="max-width:420px"><thead><tr><th>Status</th><th>Count</th></tr></thead><tbody></tbody></table>
				<p>Orders to be exported / deleted: <strong id="womc-affected">â€¦</strong></p>
			</div>

			<div class="womc-card">
				<h2>3. Export</h2>
				<p>Downloads a UTF-8 CSV (Excel-ready, one row per order item). Nothing is modified or deleted.</p>
				<button class="button button-primary" id="womc-export-btn">Export Old Orders</button>
				<div class="womc-bar" id="womc-export-bar" style="display:none"><span></span></div>
				<div id="womc-export-result">
					<?php if ( $last ) : ?>
						<p class="description">Last export: <?php echo esc_html( (int) $last['count'] ); ?> orders, <?php echo esc_html( $last['months'] ); ?> months, cutoff <?php echo esc_html( WOMC_Query::cutoff_label( $last['cutoff'] ) ); ?>, on <?php echo esc_html( wp_date( 'Y-m-d H:i', $last['time'] ) ); ?>.
						<a href="<?php echo esc_url( WOMC_Exporter::download_url( $last['token'] ) ); ?>">Download again</a></p>
					<?php endif; ?>
				</div>
			</div>

			<div class="womc-card womc-danger">
				<h2>4. Delete</h2>
				<p>Permanently deletes all old orders in batches. Allowed only after a successful export for the <strong>same</strong> period.</p>
				<p id="womc-delete-gate" class="description"></p>
				<button class="button button-link-delete" id="womc-delete-btn" disabled>Delete Old Orders</button>

				<div id="womc-confirm" style="display:none">
					<div class="notice notice-error inline"><p>
						<strong>You are about to permanently delete <span id="womc-confirm-count"></span> orders created before <span id="womc-confirm-cutoff"></span>.</strong><br>
						This is final and <strong>cannot be undone from within this plugin</strong>.
					</p></div>
					<p><label><input type="checkbox" id="womc-confirm-check"> I have downloaded and verified the export file and understand deletion is permanent.</label></p>
					<p><label>Type <code>DELETE</code> to confirm: <input type="text" id="womc-confirm-text" autocomplete="off"></label></p>
					<button class="button button-primary" id="womc-confirm-btn" disabled>Confirm Permanent Delete</button>
					<button class="button" id="womc-cancel-btn">Cancel</button>
				</div>

				<div class="womc-bar" id="womc-delete-bar" style="display:none"><span></span></div>
				<p id="womc-delete-progress"></p>
				<div id="womc-delete-result"></div>
			</div>

			<div class="womc-card">
				<h2>Activity Log</h2>
				<table class="widefat striped">
					<thead><tr><th>Time</th><th>User</th><th>Event</th><th>Details</th></tr></thead>
					<tbody>
					<?php foreach ( array_slice( WOMC_Logger::all(), 0, 50 ) as $row ) : ?>
						<tr>
							<td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', $row['time'] ) ); ?></td>
							<td><?php echo esc_html( $row['user'] ); ?></td>
							<td><?php echo esc_html( $row['type'] ); ?></td>
							<td><?php echo esc_html( $row['message'] ); ?>
								<?php if ( ! empty( $row['context']['failed_ids'] ) ) : ?>
									<br><small>Failed IDs: <?php echo esc_html( implode( ', ', array_map( 'absint', $row['context']['failed_ids'] ) ) ); ?></small>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}
}
