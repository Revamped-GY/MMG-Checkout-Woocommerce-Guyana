<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MMGWC_Diagnostics {
	private const CAP = 'mmgwc_access_diagnostics';
	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_post_mmgwc_refresh_fx', array( __CLASS__, 'handle_refresh_fx' ) );
	}

	public static function handle_refresh_fx(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'mmgwc_refresh_fx', 'mmgwc_nonce' );

		$currency = isset( $_POST['currency'] ) ? sanitize_text_field( wp_unslash( $_POST['currency'] ) ) : '';
		$currency = strtoupper( trim( (string) $currency ) );

		// Only accept ISO-4217-looking codes. Anything else is dropped before it can reach the HTTP call.
		if ( $currency !== '' && ! preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-diagnostics&fx_refresh=invalid' ) );
			exit;
		}

		if ( $currency !== '' && $currency !== 'GYD' ) {
			try {
				MMGWC_FX::get_rate_to_gyd( $currency, true );
			} catch ( Exception $e ) {
				MMGWC_Logger::error( 'FX refresh failed', array( 'currency' => $currency ) );
				wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-diagnostics&fx_refresh=failed' ) );
				exit;
			}
		}

		wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-diagnostics&fx_refresh=ok' ) );
		exit;
	}

	public static function register_menu(): void {
		if ( ! function_exists( 'add_submenu_page' ) ) {
			return;
		}
		// Under WooCommerce menu.
		add_submenu_page(
			'woocommerce',
			'MMG Diagnostics',
			'MMG Diagnostics',
			self::CAP,
			'mmgwc-diagnostics',
			array( __CLASS__, 'render_page' )
		);
	}

	public static function render_page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed.' );
		}

		$wc_version = defined( 'WC_VERSION' ) ? WC_VERSION : 'Unknown';
		$wp_version = get_bloginfo( 'version' );
		$php_version = PHP_VERSION;

		$permalink_structure = (string) get_option( 'permalink_structure', '' );
		$has_openssl = extension_loaded( 'openssl' );
		$mode = MMGWC_Settings::get_mode();
		$debug = MMGWC_Settings::is_debug_enabled() ? 'Enabled' : 'Disabled';

		$callback = function_exists( 'WC' ) ? WC()->api_request_url( MMGWC_WC_API_ENDPOINT ) : home_url( '/?wc-api=' . MMGWC_WC_API_ENDPOINT );
		$callback_pretty = home_url( '/wc-api/' . MMGWC_WC_API_ENDPOINT . '/' );

		$logs_url = admin_url( 'admin.php?page=wc-status&tab=logs' );
		$store_currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
		$store_currency = strtoupper( trim( $store_currency ) );
		$conversion_enabled = (string) MMGWC_Settings::get( 'currency_conversion', 'no' ) === 'yes';

		echo '<div class="wrap mmgwc-wrap">';
		$actions = array();
		if ( MMGWC_Features::is_enabled( 'support_bundle' ) && MMGWC_Features::user_can( 'support_bundle' ) ) {
			$actions[] = array( 'label' => 'Create support bundle', 'url' => admin_url( 'admin.php?page=mmgwc-support-bundle' ), 'icon' => 'dashicons-download' );
		}
		MMGWC_Admin_UI::brandbar( 'Diagnostics', array(
			'lead'    => 'Checks on this server and the MMG setup. Share this page with support when something does not work.',
			'actions' => $actions,
		) );

		$fx_notices = array(
			'ok'      => array( 'success', 'Exchange rate refreshed.' ),
			'failed'  => array( 'error', 'The exchange rate could not be refreshed. Try again later or check the logs.' ),
			'invalid' => array( 'error', 'The exchange rate could not be refreshed for this currency.' ),
		);
		$fx_result = isset( $_GET['fx_refresh'] ) ? sanitize_key( wp_unslash( $_GET['fx_refresh'] ) ) : '';
		if ( isset( $fx_notices[ $fx_result ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $fx_notices[ $fx_result ][0] ) . '"><p>' . esc_html( $fx_notices[ $fx_result ][1] ) . '</p></div>';
		}

		$active = MMGWC_Settings::get_config( $mode );
		$labels = array(
			'checkout_url'  => 'Checkout address',
			'merchant_id'   => 'Merchant ID',
			'client_id'     => 'Client ID',
			'merchant_name' => 'Merchant name',
			'secret_key'    => 'Secret key',
			'public_key'    => 'Public key',
			'private_key'   => 'Private key',
		);
		$missing = array();
		foreach ( $labels as $k => $label ) {
			if ( empty( $active[ $k ] ) ) {
				$missing[] = $label;
			}
		}
		$mode_name = $mode === 'live' ? 'Live' : 'Test';

		$checks = array();
		$checks[] = empty( $missing )
			? array( 'good', $mode_name . ' account details are complete', 'MMG checkout uses the ' . $mode_name . ' account.' )
			: array( 'bad', $mode_name . ' account details are missing', 'Missing: ' . implode( ', ', $missing ) . '.' );
		$checks[] = $has_openssl
			? array( 'good', 'OpenSSL is available', 'Needed to protect payment data sent to MMG.' )
			: array( 'bad', 'OpenSSL is missing', 'Ask your host to enable the PHP OpenSSL extension. MMG checkout cannot work without it.' );
		$checks[] = $permalink_structure !== ''
			? array( 'good', 'Pretty permalinks are on', 'MMG can reach the store with either address format.' )
			: array( 'warn', 'Plain permalinks are in use', 'MMG checkout still works with the first response address. Pretty permalinks are recommended.' );
		$checks[] = array( 'good', 'Debug logging is ' . strtolower( $debug ), 'Log source: ' . MMGWC_LOG_SOURCE . '.' );

		echo '<div class="mmgwc-columns is-wide-start">';
		echo '<div class="mmgwc-stack">';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Checks</h2></div>';
		if ( ! empty( $missing ) && MMGWC_Features::user_can( 'settings' ) ) {
			echo '<a class="button" href="' . esc_url( MMGWC_Settings_Page::url( 'account' ) ) . '">Complete account details</a>';
		}
		echo '</div><ul class="mmgwc-checks">';
		$icons = array( 'good' => 'dashicons-yes-alt', 'warn' => 'dashicons-warning', 'bad' => 'dashicons-dismiss' );
		foreach ( $checks as $check ) {
			echo '<li class="is-' . esc_attr( $check[0] ) . '"><span class="dashicons ' . esc_attr( $icons[ $check[0] ] ) . '" aria-hidden="true"></span><span><strong>' . esc_html( $check[1] ) . '</strong>' . esc_html( $check[2] ) . '</span></li>';
		}
		echo '</ul></section>';

		$addresses = $callback === $callback_pretty ? array( 'Address' => $callback ) : array( 'Standard' => $callback, 'Pretty format' => $callback_pretty );
		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>' . ( count( $addresses ) > 1 ? 'Response addresses' : 'Response address' ) . '</h2><p>MMG sends payment results to this store.' . ( count( $addresses ) > 1 ? ' Both addresses work. Give MMG the first unless they ask for the other format.' : '' ) . '</p></div></div>';
		foreach ( $addresses as $label => $url ) {
			echo '<div class="mmgwc-field"><span class="mmgwc-label">' . esc_html( $label ) . '</span><div class="mmgwc-copyline"><code>' . esc_html( $url ) . '</code>';
			echo '<button type="button" class="button" data-mmgwc-copy="' . esc_attr( $url ) . '" hidden>Copy</button></div></div>';
		}
		echo '</section>';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Currency conversion</h2></div>';
		if ( $store_currency !== '' && $store_currency !== 'GYD' ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="mmgwc_refresh_fx">';
			echo '<input type="hidden" name="currency" value="' . esc_attr( $store_currency ) . '">';
			wp_nonce_field( 'mmgwc_refresh_fx', 'mmgwc_nonce' );
			echo '<button type="submit" class="button"><span class="dashicons dashicons-update" aria-hidden="true"></span>Refresh exchange rate</button>';
			echo '</form>';
		}
		echo '</div><dl class="mmgwc-rows">';
		echo '<div><dt>Store currency</dt><dd>' . esc_html( $store_currency !== '' ? $store_currency : 'Unknown' ) . '</dd></div>';
		if ( $store_currency !== '' && $store_currency !== 'GYD' ) {
			echo '<div><dt>Conversion to GYD</dt><dd>' . MMGWC_Admin_UI::badge( $conversion_enabled ? 'On' : 'Off', $conversion_enabled ? 'good' : 'bad' ) . '</dd></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge escapes.
			try {
				$info = MMGWC_FX::get_rate_to_gyd( $store_currency, false );
				echo '<div><dt>Latest rate</dt><dd>1 ' . esc_html( $store_currency ) . ' = ' . esc_html( (string) $info['rate'] ) . ' GYD';
				$meta = ( $info['date'] !== '' ? 'Dated ' . (string) $info['date'] . '. ' : '' ) . 'Source: ' . (string) $info['source'] . ( ! empty( $info['cached'] ) ? ' (saved copy)' : '' ) . '.';
				echo '<p class="mmgwc-hint">' . esc_html( $meta ) . '</p></dd></div>';
			} catch ( Exception $e ) {
				echo '<div><dt>Latest rate</dt><dd>' . MMGWC_Admin_UI::badge( 'Could not fetch the rate', 'bad' ) . '<p class="mmgwc-hint">' . esc_html( $e->getMessage() ) . '</p></dd></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge escapes.
			}
			echo '<div><dt>Rounding</dt><dd>The converted amount is rounded to the nearest 100 GYD before it is sent to MMG.</dd></div>';
		} else {
			echo '<div><dt>Conversion to GYD</dt><dd>Not needed. The store already uses GYD.</dd></div>';
		}
		echo '</dl></section>';

		echo '</div>';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>This server</h2></div></div><dl class="mmgwc-rows">';
		echo '<div><dt>MMG Checkout</dt><dd>' . esc_html( MMGWC_VERSION ) . '</dd></div>';
		echo '<div><dt>WordPress</dt><dd>' . esc_html( $wp_version ) . '</dd></div>';
		echo '<div><dt>WooCommerce</dt><dd>' . esc_html( $wc_version ) . '</dd></div>';
		echo '<div><dt>PHP</dt><dd>' . esc_html( $php_version ) . '</dd></div>';
		echo '<div><dt>Account in use</dt><dd>' . MMGWC_Admin_UI::badge( $mode_name, $mode === 'live' ? 'good' : 'info' ) . '</dd></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge escapes.
		echo '<div><dt>Logs</dt><dd><a href="' . esc_url( $logs_url ) . '">WooCommerce logs</a></dd></div>';
		echo '</dl></section>';

		echo '</div>';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Keep the keys in wp-config.php instead</h2><p>Optional. A constant defined in <code>wp-config.php</code> replaces the matching setting, so the secret never goes into the database.</p></div></div>';
		echo '<pre class="mmgwc-code">';
		echo esc_html(
			"// General\n" .
			"define('MMGWC_MODE', 'sandbox'); // or 'live'\n" .
			"define('MMGWC_DEBUG', false);\n\n" .
			"// Sandbox\n" .
			"define('MMGWC_SANDBOX_CHECKOUT_URL', 'https://mmgpg.mmgtest.net/mmg-pg/web/payments');\n" .
			"define('MMGWC_SANDBOX_MERCHANT_ID', '...');\n" .
			"define('MMGWC_SANDBOX_CLIENT_ID', '...');\n" .
			"define('MMGWC_SANDBOX_MERCHANT_NAME', '...');\n" .
			"define('MMGWC_SANDBOX_SECRET_KEY', '...');\n" .
			"define('MMGWC_SANDBOX_PUBLIC_KEY', " . '"' . "-----BEGIN PUBLIC KEY-----\\n...\\n-----END PUBLIC KEY-----" . '"' . ");\n" .
			"define('MMGWC_SANDBOX_PRIVATE_KEY', " . '"' . "-----BEGIN PRIVATE KEY-----\\n...\\n-----END PRIVATE KEY-----" . '"' . ");\n\n" .
			"// Live\n" .
			"define('MMGWC_LIVE_CHECKOUT_URL', 'https://mmgpg.mymmg.gy/mmg-pg/web/payments');\n" .
			"define('MMGWC_LIVE_MERCHANT_ID', '...');\n" .
			"define('MMGWC_LIVE_CLIENT_ID', '...');\n" .
			"define('MMGWC_LIVE_MERCHANT_NAME', '...');\n" .
			"define('MMGWC_LIVE_SECRET_KEY', '...');\n" .
			"define('MMGWC_LIVE_PUBLIC_KEY', " . '"' . "-----BEGIN PUBLIC KEY-----\\n...\\n-----END PUBLIC KEY-----" . '"' . ");\n" .
			"define('MMGWC_LIVE_PRIVATE_KEY', " . '"' . "-----BEGIN PRIVATE KEY-----\\n...\\n-----END PRIVATE KEY-----" . '"' . ");\n\n" .
			"// Optional Sandbox Merchant Initiated API and Transaction Lookup\n" .
			"define('MMGWC_SANDBOX_MWALLET_BASE_URL', 'https://mwallet.mmgtest.net/olive/publisher/v1');\n" .
			"define('MMGWC_SANDBOX_API_KEY', '...');\n" .
			"define('MMGWC_SANDBOX_WSS_MID', '...');\n" .
			"define('MMGWC_SANDBOX_WSS_MKEY', '...');\n" .
			"define('MMGWC_SANDBOX_WSS_MSECRET', '...');\n" .
			"define('MMGWC_SANDBOX_API_PASSWORD', '...');\n" .
			"define('MMGWC_SANDBOX_API_CREDIT_ACCOUNT_ID', '...');\n\n" .
			"// Optional Live Merchant Initiated API and Transaction Lookup\n" .
			"define('MMGWC_LIVE_MWALLET_BASE_URL', '...');\n" .
			"define('MMGWC_LIVE_API_KEY', '...');\n" .
			"define('MMGWC_LIVE_WSS_MID', '...');\n" .
			"define('MMGWC_LIVE_WSS_MKEY', '...');\n" .
			"define('MMGWC_LIVE_WSS_MSECRET', '...');\n" .
			"define('MMGWC_LIVE_API_PASSWORD', '...');\n" .
			"define('MMGWC_LIVE_API_CREDIT_ACCOUNT_ID', '...');\n"
		);
		echo '</pre></section>';

		echo '</div>';
	}
}
