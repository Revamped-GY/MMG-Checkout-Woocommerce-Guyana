<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin UI helpers (styles + shared header)
 */
final class MMGWC_Admin_UI {
	private const STYLE_HANDLE = 'mmgwc-admin-ui';

	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	public static function enqueue_assets( string $hook = '' ): void {
		if ( ! self::is_mmgwc_page() ) {
			return;
		}
		wp_enqueue_style(
			self::STYLE_HANDLE,
			MMGWC_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			MMGWC_VERSION
		);
	}

	/**
	 * Only load assets on our admin pages.
	 */
	private static function is_mmgwc_page(): bool {
		if ( ! is_admin() ) {
			return false;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( $page !== '' && strpos( $page, 'mmgwc' ) === 0 ) {
			return true;
		}
		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( $screen && isset( $screen->id ) ) {
				$id = (string) $screen->id;
				if ( strpos( $id, 'mmgwc' ) !== false ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Header with the page title, used on every MMG Checkout admin page.
	 */
	public static function brandbar( string $page_title ): void {
		$logo = apply_filters( 'mmgwc_brandbar_logo_url', MMGWC_PLUGIN_URL . 'assets/images/revamped-gy-logo.webp' );
		echo '<div class="mmgwc-brandbar">';
		echo '<img class="mmgwc-brand-mark" src="' . esc_url( MMGWC_GATEWAY_ICON_URL ) . '" alt="" width="40" height="40">';
		echo '<h1>' . esc_html( $page_title ) . '</h1>';
		echo '<div class="mmgwc-brand-actions">';
		if ( MMGWC_Features::is_enabled( 'help' ) && MMGWC_Features::user_can( 'help' ) ) {
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=mmgwc-help' ) ) . '">Help</a>';
		}
		echo '<a class="mmgwc-brand-logo" href="https://revamped.gy" target="_blank" rel="noopener"><img src="' . esc_url( $logo ) . '" alt="Revamped GY" width="93" height="24"></a>';
		// WordPress moves admin notices to below this line.
		echo '</div></div><hr class="wp-header-end">';
	}
}
