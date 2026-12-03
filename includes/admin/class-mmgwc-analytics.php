<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MMGWC_Analytics {
	private const CAP = 'mmgwc_access_analytics';

	// Safety cap so the analytics page stays bounded even on very large stores.
	private const MAX_ORDERS_SCANNED = 5000;
	private const CHUNK_SIZE         = 500;

	public static function init(): void {
		// Reserved for future hooks.
	}

	public static function render_page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'mmg-checkout-woocommerce' ) );
		}

		$range = isset( $_GET['range'] ) && sanitize_key( wp_unslash( $_GET['range'] ) ) === 'week' ? 'week' : 'month';
		$ranges = array(
			'week'  => array( 'label' => 'Last 7 days', 'days' => 7 ),
			'month' => array( 'label' => 'Last 30 days', 'days' => 30 ),
		);

		echo '<div class="wrap mmgwc-wrap">';
		$actions = array();
		if ( MMGWC_Features::is_enabled( 'exports' ) && MMGWC_Features::user_can( 'exports' ) ) {
			$actions[] = array( 'label' => 'Export orders', 'url' => admin_url( 'admin.php?page=mmgwc-exports' ), 'icon' => 'dashicons-download' );
		}
		MMGWC_Admin_UI::brandbar( 'Analytics', array(
			'lead'    => 'Totals for WooCommerce orders paid with MMG Checkout.',
			'actions' => $actions,
		) );

		if ( ! function_exists( 'wc_get_orders' ) ) {
			echo '<div class="notice notice-warning"><p>WooCommerce is not active.</p></div></div>';
			return;
		}

		$stats = self::compute_stats( gmdate( 'Y-m-d H:i:s', time() - ( $ranges[ $range ]['days'] * DAY_IN_SECONDS ) ) );

		if ( ! empty( $stats['truncated'] ) ) {
			echo '<div class="notice notice-warning"><p>More than ' . esc_html( number_format_i18n( self::MAX_ORDERS_SCANNED ) ) . ' MMG orders exist in this period. These figures cover the most recent ' . esc_html( number_format_i18n( self::MAX_ORDERS_SCANNED ) ) . ' only. Use Exports for a full report.</p></div>';
		}

		echo '<div class="mmgwc-toolbar is-bare"><ul class="mmgwc-segments" aria-label="Period">';
		foreach ( $ranges as $key => $info ) {
			$url = add_query_arg( 'range', $key, admin_url( 'admin.php?page=mmgwc-analytics' ) );
			echo '<li><a href="' . esc_url( $url ) . '"' . ( $range === $key ? ' aria-current="page"' : '' ) . '>' . esc_html( $info['label'] ) . '</a></li>';
		}
		echo '</ul></div>';

		self::render_stats_block( $stats );

		echo '<div class="mmgwc-columns">';
		self::render_results( $stats );
		self::render_top_products( $stats['top_products'] ?? array() );
		echo '</div>';

		echo '</div>';
	}

	private static function compute_stats( string $created_after_mysql ): array {
		$totals = array(
			'count'        => 0,
			'success'      => 0,
			'failed'       => 0,
			'cancelled'    => 0,
			'pending'      => 0,
			'other'        => 0,
			'total_store'  => 0.0,
			'total_gyd'    => 0.0,
			'top_products' => array(),
			'truncated'    => false,
		);

		$success_statuses = array( 'processing', 'completed' );
		$failed_statuses  = array( 'failed' );
		$cancel_statuses  = array( 'cancelled' );
		$pending_statuses = array( 'pending', 'on-hold' );

		$offset  = 0;
		$scanned = 0;

		while ( $scanned < self::MAX_ORDERS_SCANNED ) {
			$args = array(
				'limit'          => self::CHUNK_SIZE,
				'offset'         => $offset,
				'return'         => 'ids',
				'payment_method' => 'mmg_checkout',
				'date_created'   => '>' . $created_after_mysql,
				'orderby'        => 'date',
				'order'          => 'DESC',
			);
			$ids = wc_get_orders( $args );
			if ( empty( $ids ) ) {
				break;
			}

			foreach ( $ids as $oid ) {
				$scanned++;
				$order = wc_get_order( $oid );
				if ( ! $order ) {
					continue;
				}

				$totals['count']++;
				$totals['total_store'] += (float) $order->get_total();

				$gyd = $order->get_meta( MMGWC_META_MMG_AMOUNT_GYD );
				if ( $gyd !== '' ) {
					$totals['total_gyd'] += (float) $gyd;
				}

				$st = $order->get_status();
				if ( in_array( $st, $success_statuses, true ) ) {
					$totals['success']++;
					foreach ( $order->get_items( 'line_item' ) as $item ) {
						if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
							continue;
						}
						$pid = absint( $item->get_product_id() );
						if ( $pid <= 0 ) {
							continue;
						}
						$name = $item->get_name();
						if ( ! isset( $totals['top_products'][ $pid ] ) ) {
							$totals['top_products'][ $pid ] = array( 'name' => $name, 'qty' => 0 );
						}
						$totals['top_products'][ $pid ]['qty'] += (int) $item->get_quantity();
					}
				} elseif ( in_array( $st, $failed_statuses, true ) ) {
					$totals['failed']++;
				} elseif ( in_array( $st, $cancel_statuses, true ) ) {
					$totals['cancelled']++;
				} elseif ( in_array( $st, $pending_statuses, true ) ) {
					$totals['pending']++;
				} else {
					$totals['other']++;
				}
			}

			$offset += self::CHUNK_SIZE;
			if ( count( $ids ) < self::CHUNK_SIZE ) {
				break;
			}
		}

		if ( $scanned >= self::MAX_ORDERS_SCANNED ) {
			$totals['truncated'] = true;
		}

		// Sort top products by qty desc and keep top 10.
		if ( ! empty( $totals['top_products'] ) ) {
			usort( $totals['top_products'], function( $a, $b ) {
				return ( $b['qty'] ?? 0 ) <=> ( $a['qty'] ?? 0 );
			} );
			$totals['top_products'] = array_slice( $totals['top_products'], 0, 10 );
		}

		$denom = max( 1, (int) $totals['count'] );
		$totals['success_rate'] = round( ( (int) $totals['success'] / $denom ) * 100, 2 );

		return $totals;
	}

	private static function render_stats_block( array $s ): void {
		$count        = absint( $s['count'] ?? 0 );
		$success      = absint( $s['success'] ?? 0 );
		$success_rate = isset( $s['success_rate'] ) ? (float) $s['success_rate'] : 0.0;
		$store_total  = isset( $s['total_store'] ) ? (float) $s['total_store'] : 0.0;
		$gyd_total    = isset( $s['total_gyd'] ) ? (float) $s['total_gyd'] : 0.0;

		$tiles = array(
			array( 'MMG orders', number_format_i18n( $count ), '' ),
			array( 'Paid', number_format_i18n( $success ), $count > 0 ? number_format_i18n( $success_rate, 1 ) . '% of orders' : '' ),
			array( 'Order total', wp_strip_all_tags( wc_price( $store_total ) ), 'Store currency, all statuses' ),
			array( 'Charged through MMG', 'GYD ' . number_format_i18n( $gyd_total, 0 ), 'All statuses' ),
		);
		echo '<div class="mmgwc-stats">';
		foreach ( $tiles as $tile ) {
			echo '<div class="mmgwc-stat"><p class="mmgwc-stat-label">' . esc_html( $tile[0] ) . '</p><p class="mmgwc-stat-value">' . esc_html( $tile[1] ) . '</p>';
			if ( $tile[2] !== '' ) {
				echo '<p class="mmgwc-stat-note">' . esc_html( $tile[2] ) . '</p>';
			}
			echo '</div>';
		}
		echo '</div>';
	}

	private static function render_results( array $s ): void {
		$count = absint( $s['count'] ?? 0 );
		$rows  = array(
			array( 'Paid', absint( $s['success'] ?? 0 ), 'good' ),
			array( 'Waiting for payment', absint( $s['pending'] ?? 0 ), 'warn' ),
			array( 'Failed', absint( $s['failed'] ?? 0 ), 'bad' ),
			array( 'Cancelled', absint( $s['cancelled'] ?? 0 ), 'neutral' ),
		);
		if ( absint( $s['other'] ?? 0 ) > 0 ) {
			$rows[] = array( 'Other statuses', absint( $s['other'] ), 'neutral' );
		}

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Order results</h2><p>What happened to each MMG order.</p></div></div>';
		if ( $count === 0 ) {
			MMGWC_Admin_UI::empty_state( 'dashicons-chart-bar', 'No MMG orders in this period', '' );
			echo '</section>';
			return;
		}
		echo '<ul class="mmgwc-bars">';
		foreach ( $rows as $row ) {
			$share = round( ( $row[1] / $count ) * 100 );
			echo '<li class="is-' . esc_attr( $row[2] ) . '"><span>' . esc_html( $row[0] ) . '</span><strong>' . esc_html( number_format_i18n( $row[1] ) ) . '</strong>';
			echo '<span class="mmgwc-bar" aria-hidden="true"><span style="inline-size:' . esc_attr( (string) $share ) . '%"></span></span></li>';
		}
		echo '</ul></section>';
	}

	private static function render_top_products( array $rows ): void {
		echo '<section class="mmgwc-card is-flush"><div class="mmgwc-card-head is-padded"><div><h2>Top products</h2><p>By quantity sold in MMG orders.</p></div></div>';
		if ( empty( $rows ) ) {
			MMGWC_Admin_UI::empty_state( 'dashicons-products', 'No products sold yet', '' );
			echo '</section>';
			return;
		}
		echo '<div class="mmgwc-table-scroll"><table class="mmgwc-table"><thead><tr><th scope="col">Product</th><th scope="col" class="is-num">Quantity</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$name = isset( $r['name'] ) ? (string) $r['name'] : '';
			$qty  = absint( $r['qty'] ?? 0 );
			echo '<tr><td>' . esc_html( $name ) . '</td><td class="is-num">' . esc_html( number_format_i18n( $qty ) ) . '</td></tr>';
		}
		echo '</tbody></table></div></section>';
	}
}
