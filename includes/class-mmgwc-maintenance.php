<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MMGWC_Maintenance {
	public static function init(): void {
		add_action( 'mmgwc_rotate_logs', array( __CLASS__, 'rotate_logs' ) );
		add_action( 'mmgwc_rotate_logs', array( __CLASS__, 'delete_old_checkout_sessions' ) );
		add_action( 'mmgwc_rotate_logs', array( __CLASS__, 'delete_expired_links' ) );
		add_action( 'mmgwc_rotate_logs', array( __CLASS__, 'retry_open_work' ) );
	}

	public static function activate(): void {
		self::schedule();
	}

	public static function deactivate(): void {
		$ts = wp_next_scheduled( 'mmgwc_rotate_logs' );
		if ( $ts ) {
			wp_unschedule_event( $ts, 'mmgwc_rotate_logs' );
		}
	}

	private static function schedule(): void {
		if ( ! wp_next_scheduled( 'mmgwc_rotate_logs' ) ) {
			// Run shortly after activation, then daily.
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'daily', 'mmgwc_rotate_logs' );
		}
	}

	public static function get_log_dir(): string {
		$logging = '\\Automattic\\WooCommerce\\Utilities\\LoggingUtil';
		if ( method_exists( $logging, 'get_log_directory' ) ) {
			return trailingslashit( (string) $logging::get_log_directory() );
		}
		$upload = wp_upload_dir();
		$basedir = isset( $upload['basedir'] ) ? (string) $upload['basedir'] : '';
		if ( $basedir === '' ) {
			return '';
		}
		return trailingslashit( $basedir ) . 'wc-logs/';
	}

	public static function delete_old_checkout_sessions(): void {
		if ( class_exists( 'WC_Gateway_MMGWC' ) ) {
			WC_Gateway_MMGWC::delete_old_checkout_sessions();
		}
	}

	public static function delete_expired_links(): void {
		if ( class_exists( 'MMGWC_QR_Payments' ) ) {
			MMGWC_QR_Payments::delete_expired_links();
		}
	}

	/** A store without customers for a while has nobody else who tries these again. */
	public static function retry_open_work(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		MMGWC_Transaction_Claim::finish_open_takeovers();
		MMGWC_FX::retry_failed( (string) get_woocommerce_currency() );
	}

	public static function rotate_logs(): void {
		$log_dir = self::get_log_dir();
		if ( $log_dir === '' || ! is_dir( $log_dir ) ) {
			return;
		}

		$log_dir_real = realpath( $log_dir );
		if ( $log_dir_real === false ) {
			return;
		}
		$log_dir_real = rtrim( $log_dir_real, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;

		$days = MMGWC_Settings::get( 'log_retention_days', '14' );
		$days = is_scalar( $days ) && (int) $days > 0 ? (int) $days : 14;

		$cutoff = time() - ( $days * DAY_IN_SECONDS );
		$pattern = $log_dir . '*' . MMGWC_LOG_SOURCE . '*.log';

		$files = glob( $pattern );
		if ( ! is_array( $files ) ) {
			return;
		}

		foreach ( $files as $file ) {
			if ( ! is_string( $file ) || ! is_file( $file ) ) {
				continue;
			}
			// Symlink guard: ensure the resolved file is actually inside the log dir.
			$real = realpath( $file );
			if ( $real === false || strpos( $real, $log_dir_real ) !== 0 ) {
				continue;
			}
			$mtime = @filemtime( $real );
			if ( ! $mtime || $mtime >= $cutoff ) {
				continue;
			}
			@unlink( $real );
		}
	}
}
