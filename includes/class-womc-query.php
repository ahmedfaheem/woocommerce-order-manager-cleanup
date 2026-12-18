<?php
defined( 'ABSPATH' ) || exit;

/**
 * Order lookups. Uses wc_get_orders() only (HPOS and legacy storage both work).
 */
class WOMC_Query {

	/** Cutoff = today 00:00 in the WordPress timezone minus N months. Stable during the whole day. */
	public static function cutoff_timestamp( $months ) {
		$today = new DateTimeImmutable( 'today', wp_timezone() );
		return $today->modify( '-' . (int) $months . ' months' )->getTimestamp();
	}

	public static function cutoff_label( $ts ) {
		return wp_date( 'Y-m-d H:i:s T', $ts, wp_timezone() );
	}

	/** All order statuses incl. trash. */
	public static function all_statuses() {
		return array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) );
	}

	public static function base_args( $cutoff, $statuses = null ) {
		return array(
			'type'         => 'shop_order', // excludes refunds.
			'status'       => $statuses ? $statuses : self::all_statuses(),
			'date_created' => '<' . (int) $cutoff,
			'orderby'      => 'ID',
			'order'        => 'ASC',
		);
	}

	public static function count_old( $cutoff, $statuses = null ) {
		$args             = self::base_args( $cutoff, $statuses );
		$args['limit']    = 1;
		$args['paginate'] = true;
		$args['return']   = 'ids';
		$res              = wc_get_orders( $args );
		return (int) $res->total;
	}

	public static function counts_by_status( $cutoff ) {
		$out    = array();
		$labels = wc_get_order_statuses();
		$labels['trash'] = 'Trash';
		foreach ( self::all_statuses() as $status ) {
			$n = self::count_old( $cutoff, array( $status ) );
			if ( $n > 0 ) {
				$out[] = array(
					'status' => $status,
					'label'  => isset( $labels[ $status ] ) ? $labels[ $status ] : $status,
					'count'  => $n,
				);
			}
		}
		return $out;
	}

	public static function get_batch( $cutoff, $limit, $offset = 0, $exclude = array(), $objects = true ) {
		$args           = self::base_args( $cutoff );
		$args['limit']  = (int) $limit;
		$args['offset'] = (int) $offset;
		$args['return'] = $objects ? 'objects' : 'ids';
		if ( $exclude ) {
			$args['exclude'] = array_map( 'absint', $exclude );
		}
		return wc_get_orders( $args );
	}
}
