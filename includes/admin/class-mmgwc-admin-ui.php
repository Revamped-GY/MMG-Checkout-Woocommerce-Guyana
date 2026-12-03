<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin UI helpers: styles, the shared header and small parts used on every page.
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
		wp_enqueue_script(
			self::STYLE_HANDLE,
			MMGWC_PLUGIN_URL . 'assets/js/admin-ui.js',
			array(),
			MMGWC_VERSION,
			true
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
	 * Header used on every MMG Checkout admin page.
	 *
	 * @param array{lead?:string,actions?:array<int,array{label:string,url:string,primary?:bool,icon?:string}>} $args
	 */
	public static function brandbar( string $page_title, array $args = array() ): void {
		$logo = apply_filters( 'mmgwc_brandbar_logo_url', MMGWC_PLUGIN_URL . 'assets/images/revamped-gy-logo.webp' );
		echo '<div class="mmgwc-brandbar">';
		echo '<img class="mmgwc-brand-mark" src="' . esc_url( MMGWC_GATEWAY_ICON_URL ) . '" alt="" width="40" height="40">';
		echo '<div class="mmgwc-brand-text"><h1>' . esc_html( $page_title ) . '</h1>';
		if ( ! empty( $args['lead'] ) ) {
			echo '<p class="mmgwc-brand-lead">' . esc_html( (string) $args['lead'] ) . '</p>';
		}
		echo '</div>';
		echo '<div class="mmgwc-brand-actions">';
		foreach ( (array) ( $args['actions'] ?? array() ) as $action ) {
			$class = ! empty( $action['primary'] ) ? 'button button-primary' : 'button';
			echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( (string) $action['url'] ) . '">';
			if ( ! empty( $action['icon'] ) ) {
				echo '<span class="dashicons ' . esc_attr( (string) $action['icon'] ) . '" aria-hidden="true"></span>';
			}
			echo esc_html( (string) $action['label'] ) . '</a>';
		}
		if ( MMGWC_Features::is_enabled( 'help' ) && MMGWC_Features::user_can( 'help' ) && $page_title !== 'Help' ) {
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=mmgwc-help' ) ) . '">Help</a>';
		}
		echo '<a class="mmgwc-brand-logo" href="https://revamped.gy" target="_blank" rel="noopener"><img src="' . esc_url( $logo ) . '" alt="Revamped GY" width="93" height="24"></a>';
		// WordPress moves admin notices to below this line.
		echo '</div></div><hr class="wp-header-end">';
	}

	/**
	 * A small status label. Tones: good, warn, bad, info or neutral.
	 */
	public static function badge( string $text, string $tone = 'neutral' ): string {
		$tone = in_array( $tone, array( 'good', 'warn', 'bad', 'info' ), true ) ? ' is-' . $tone : '';
		return '<span class="mmgwc-badge' . $tone . '">' . esc_html( $text ) . '</span>';
	}

	/**
	 * Badge for a WooCommerce order status.
	 */
	public static function order_status_badge( string $status ): string {
		$status = str_replace( 'wc-', '', $status );
		$tones = array(
			'completed'  => 'good',
			'processing' => 'good',
			'pending'    => 'warn',
			'on-hold'    => 'warn',
			'failed'     => 'bad',
		);
		$label = function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $status ) : ucfirst( $status );
		return self::badge( (string) $label, $tones[ $status ] ?? 'neutral' );
	}

	/**
	 * Message shown where a list has nothing in it.
	 */
	public static function empty_state( string $icon, string $title, string $text, string $action_html = '' ): void {
		echo '<div class="mmgwc-empty">';
		echo '<span class="dashicons ' . esc_attr( $icon ) . '" aria-hidden="true"></span>';
		echo '<h3>' . esc_html( $title ) . '</h3>';
		if ( $text !== '' ) {
			echo '<p>' . esc_html( $text ) . '</p>';
		}
		echo $action_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by callers from escaped parts.
		echo '</div>';
	}

	/**
	 * Footer under a list: the number shown and links to the other pages.
	 *
	 * @param array<string,string|int> $query Arguments kept on the page links.
	 */
	public static function table_foot( string $summary, int $paged, int $total_pages, string $base_url, array $query = array() ): void {
		echo '<div class="mmgwc-table-foot"><span>' . esc_html( $summary ) . '</span>';
		if ( $total_pages > 1 ) {
			$query = array_filter( $query, static function ( $value ): bool {
				return (string) $value !== '';
			} );
			echo '<nav class="mmgwc-pages" aria-label="Pages">';
			if ( $paged > 1 ) {
				echo '<a class="button" href="' . esc_url( add_query_arg( array_merge( $query, array( 'paged' => $paged - 1 ) ), $base_url ) ) . '">Previous</a>';
			}
			echo '<span>Page ' . esc_html( (string) $paged ) . ' of ' . esc_html( (string) $total_pages ) . '</span>';
			if ( $paged < $total_pages ) {
				echo '<a class="button" href="' . esc_url( add_query_arg( array_merge( $query, array( 'paged' => $paged + 1 ) ), $base_url ) ) . '">Next</a>';
			}
			echo '</nav>';
		}
		echo '</div>';
	}
}
