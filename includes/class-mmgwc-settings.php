<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings helper.
 *
 * Users can override settings using constants in wp-config.php.
 * This keeps secrets out of the database.
 *
 * Sensitive values (private keys, secret keys, API creds) are transparently
 * encrypted at rest via MMGWC_Secure_Store. Callers always see plaintext.
 */
final class MMGWC_Settings {
	public const DEFAULT_CHECKOUT_URLS = array(
		'live'    => 'https://mmgpg.mymmg.gy/mmg-pg/web/payments',
		'sandbox' => 'https://mmgpg.mmgtest.net/mmg-pg/web/payments',
	);
	public const DEFAULT_SANDBOX_API_BASE = 'https://mwallet.mmgtest.net/olive/publisher/v1';
	private const LEGACY_SANDBOX_API_BASE = 'https://mwallet.mmgtest.net/mwallet/v1';

	public static function get_all(): array {
		$settings = get_option( MMGWC_SETTINGS_OPTION_KEY, array() );
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Persist settings. Large/sensitive options are stored with autoload=no,
	 * and protected keys are encrypted before write.
	 */
	public static function update_all( array $settings ): void {
		$settings = self::encrypt_protected( $settings );
		update_option( MMGWC_SETTINGS_OPTION_KEY, $settings, false );
	}

	/**
	 * Merge new values into the existing settings option and save.
	 */
	public static function update_partial( array $changes ): void {
		$existing = self::get_all();
		$merged   = array_merge( $existing, $changes );
		self::update_all( $merged );
	}

	/**
	 * Save a partial update atomically with respect to protected-value errors.
	 * Importers use this path so a rejected secret cannot produce a misleading
	 * success message or a partial credential update.
	 */
	public static function update_partial_checked( array $changes ): bool {
		if ( class_exists( 'MMGWC_Secure_Store' ) ) {
			MMGWC_Secure_Store::reset_operation_errors();
		}
		$existing = self::get_all();
		$prepared = self::encrypt_protected( array_merge( $existing, $changes ) );
		if ( class_exists( 'MMGWC_Secure_Store' ) && ! empty( MMGWC_Secure_Store::operation_errors() ) ) {
			return false;
		}
		$updated = update_option( MMGWC_SETTINGS_OPTION_KEY, $prepared, false );
		if ( $updated ) {
			return true;
		}

		// WordPress also returns false when the stored value is already identical.
		// Confirm that state explicitly so a database write failure cannot be
		// reported as a successful credential import.
		return self::get_all() === $prepared;
	}

	public static function is_debug_enabled(): bool {
		$override = self::get_constant_override( 'debug' );
		if ( $override !== null ) {
			return (bool) $override;
		}
		$all = self::get_all();
		return isset( $all['debug'] ) && $all['debug'] === 'yes';
	}

	public static function get_mode(): string {
		$override = self::get_constant_override( 'mode' );
		if ( is_string( $override ) && $override !== '' ) {
			return $override === 'live' ? 'live' : 'sandbox';
		}
		$all = self::get_all();
		$mode = isset( $all['mode'] ) ? (string) $all['mode'] : 'sandbox';
		return $mode === 'live' ? 'live' : 'sandbox';
	}

	/**
	 * Get a single gateway setting with optional constant override.
	 * Decrypts protected keys transparently.
	 *
	 * @param string $key Gateway setting key, for example live_merchant_id.
	 * @param mixed $default Default value.
	 */
	public static function get( string $key, $default = '' ) {
		$override = self::get_constant_override( $key );
		if ( $override !== null ) {
			return self::normalise_setting_value( $key, $override );
		}
		$all = self::get_all();
		if ( ! array_key_exists( $key, $all ) ) {
			$legacy_key = self::legacy_sandbox_api_key( $key );
			if ( $legacy_key !== '' ) {
				return self::normalise_setting_value( $key, self::get( $legacy_key, $default ) );
			}
			return self::normalise_setting_value( $key, $default );
		}
		$value = $all[ $key ];
		if ( class_exists( 'MMGWC_Secure_Store' ) && in_array( $key, MMGWC_Secure_Store::protected_keys(), true ) ) {
			$value = MMGWC_Secure_Store::decrypt( $value );
		}
		return self::normalise_setting_value( $key, $value );
	}

	/**
	 * Build a config array for the given mode (plaintext secrets).
	 */
	public static function get_config( string $mode ): array {
		$mode = $mode === 'live' ? 'live' : 'sandbox';
		$prefix = $mode === 'live' ? 'live_' : 'sandbox_';
		$api_wss_mid = trim( (string) self::get( $prefix . 'api_wss_mid', '' ) );
		$api_credit_account_id = trim( (string) self::get( $prefix . 'api_credit_account_id', '' ) );
		if ( $api_credit_account_id === '' ) {
			$api_credit_account_id = $api_wss_mid;
		}

		// An imported account has no saved address, so it uses MMG's standard one.
		$checkout_url = trim( (string) self::get( $prefix . 'checkout_url', '' ) );
		if ( $checkout_url === '' ) {
			$checkout_url = self::DEFAULT_CHECKOUT_URLS[ $mode ];
		}

		return array(
			'mode' => $mode,
			'checkout_url' => $checkout_url,
			'merchant_id' => trim( (string) self::get( $prefix . 'merchant_id', '' ) ),
			'client_id' => trim( (string) self::get( $prefix . 'client_id', '' ) ),
			'merchant_name' => trim( (string) self::get( $prefix . 'merchant_name', '' ) ),
			'secret_key' => trim( (string) self::get( $prefix . 'secret_key', '' ) ),
			'public_key' => (string) self::get( $prefix . 'public_key', '' ),
			'private_key' => (string) self::get( $prefix . 'private_key', '' ),

			// Shared Merchant Initiated API details are environment-specific and
			// also support optional Transaction Lookup. Legacy global
			// values are Sandbox fallbacks because the former endpoint was MMG UAT.
			'mwallet_base_url' => trim( (string) self::get( $prefix . 'api_mwallet_base_url', $mode === 'sandbox' ? self::DEFAULT_SANDBOX_API_BASE : '' ) ),
			'api_key' => trim( (string) self::get( $prefix . 'api_key', '' ) ),
			'wss_mid' => $api_wss_mid,
			'wss_mkey' => trim( (string) self::get( $prefix . 'api_wss_mkey', '' ) ),
			'wss_msecret' => trim( (string) self::get( $prefix . 'api_wss_msecret', '' ) ),
			'password' => trim( (string) self::get( $prefix . 'api_password', '' ) ),
			'credit_account_id' => $api_credit_account_id,

			// Status mapping.
			'status_success_virtual'  => (string) self::get( 'status_success_virtual', '' ),
			'status_success_physical' => (string) self::get( 'status_success_physical', '' ),
			'status_cancelled'        => (string) self::get( 'status_cancelled', 'cancelled' ),
			'status_failed'           => (string) self::get( 'status_failed', 'failed' ),
			'status_timeout'          => (string) self::get( 'status_timeout', 'failed' ),
			'log_retention_days'      => (string) self::get( 'log_retention_days', '14' ),

			// Currency conversion.
			'currency_conversion' => (string) self::get( 'currency_conversion', 'no' ),
			'fx_cache_hours'      => (string) self::get( 'fx_cache_hours', '12' ),
		);
	}

	/**
	 * Encrypt any protected keys inside an array before saving to the DB.
	 */
	public static function encrypt_protected( array $settings ): array {
		if ( ! class_exists( 'MMGWC_Secure_Store' ) ) {
			return $settings;
		}
		$existing = self::get_all();
		foreach ( MMGWC_Secure_Store::protected_keys() as $k ) {
			if ( array_key_exists( $k, $settings ) && is_string( $settings[ $k ] ) ) {
				$existing_value = isset( $existing[ $k ] ) && is_string( $existing[ $k ] ) ? $existing[ $k ] : '';
				$replacement = MMGWC_Secure_Store::encrypt_preserving_existing( $settings[ $k ], $existing_value );
				if ( $replacement === '' && $existing_value === '' ) {
					unset( $settings[ $k ] );
					continue;
				}
				$settings[ $k ] = $replacement;
			}
		}
		return $settings;
	}

	/**
	 * Report safe storage metadata for a protected setting without returning its value.
	 */
	public static function protected_value_state( string $key ): string {
		if ( ! class_exists( 'MMGWC_Secure_Store' ) || ! in_array( $key, MMGWC_Secure_Store::protected_keys(), true ) ) {
			return 'not_protected';
		}

		$override = self::get_constant_override( $key );
		if ( is_scalar( $override ) && trim( (string) $override ) !== '' ) {
			return 'constant';
		}

		$settings = self::get_all();
		if ( ! isset( $settings[ $key ] ) || ! is_string( $settings[ $key ] ) || $settings[ $key ] === '' ) {
			return 'missing';
		}

		if ( ! MMGWC_Secure_Store::is_encrypted( $settings[ $key ] ) ) {
			return 'legacy_plaintext';
		}

		return MMGWC_Secure_Store::can_decrypt( $settings[ $key ] ) ? 'stored' : 'unreadable';
	}

	/**
	 * Return protected setting names that are encrypted but unreadable on this site.
	 */
	public static function unreadable_protected_keys(): array {
		$unreadable = array();
		if ( ! class_exists( 'MMGWC_Secure_Store' ) ) {
			return $unreadable;
		}
		foreach ( MMGWC_Secure_Store::protected_keys() as $key ) {
			if ( self::protected_value_state( $key ) === 'unreadable' ) {
				$unreadable[] = $key;
			}
		}
		return $unreadable;
	}

	/**
	 * Convert the former global API fields into read-only Sandbox fallbacks.
	 * New values are saved under mode-specific keys on the next settings save.
	 */
	private static function legacy_sandbox_api_key( string $key ): string {
		$map = array(
			'sandbox_api_mwallet_base_url' => 'api_mwallet_base_url',
			'sandbox_api_key' => 'api_key',
			'sandbox_api_wss_mid' => 'api_wss_mid',
			'sandbox_api_wss_mkey' => 'api_wss_mkey',
			'sandbox_api_wss_msecret' => 'api_wss_msecret',
			'sandbox_api_password' => 'api_password',
		);
		return isset( $map[ $key ] ) ? $map[ $key ] : '';
	}

	/**
	 * Migrate the stale built-in UAT API base without rewriting custom URLs.
	 */
	private static function normalise_setting_value( string $key, $value ) {
		if ( ! is_string( $value ) ) {
			return $value;
		}
		if ( in_array( $key, array( 'api_mwallet_base_url', 'sandbox_api_mwallet_base_url' ), true ) ) {
			$trimmed = rtrim( trim( $value ), '/' );
			if ( $trimmed === '' || hash_equals( self::LEGACY_SANDBOX_API_BASE, $trimmed ) ) {
				return self::DEFAULT_SANDBOX_API_BASE;
			}
		}
		// WooCommerce stores "&" as "&amp;" in text fields. MMG needs the real name.
		if ( in_array( $key, array( 'live_merchant_name', 'sandbox_merchant_name' ), true ) ) {
			return str_replace( '&amp;', '&', $value );
		}
		return $value;
	}

	/**
	 * Whether wp-config.php sets this value, which the settings page cannot change.
	 */
	public static function is_set_in_config( string $key ): bool {
		return self::get_constant_override( $key ) !== null;
	}

	/**
	 * Whether OpenSSL can read a pasted or imported key. A file that only has the
	 * BEGIN and END lines would be saved but break every checkout.
	 */
	public static function is_readable_key( string $pem, bool $private ): bool {
		// OpenSSL would read a file:// value from the server.
		if ( stripos( ltrim( $pem ), 'file:' ) === 0 || strpos( $pem, '-----BEGIN ' ) === false ) {
			return false;
		}
		if ( ! function_exists( 'openssl_pkey_get_private' ) ) {
			return true;
		}
		$key = $private ? openssl_pkey_get_private( $pem ) : openssl_pkey_get_public( $pem );
		return $key !== false;
	}

	/**
	 * Account details decide which MMG account is paid and which key proves that
	 * a payment happened. Anyone who can replace them can mark orders paid without
	 * a payment, so only an administrator may change them, whatever other MMG
	 * access a role has.
	 */
	public static function is_account_field( string $key ): bool {
		return $key === 'mode'
			|| strpos( $key, 'live_' ) === 0
			|| strpos( $key, 'sandbox_' ) === 0
			|| ( class_exists( 'MMGWC_Secure_Store' ) && in_array( $key, MMGWC_Secure_Store::protected_keys(), true ) );
	}

	public static function can_change_account(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Why the current user cannot change a field: 'config' (set in wp-config.php),
	 * 'admin' (account details, for administrators only) or '' when they can.
	 */
	public static function lock_reason( string $key ): string {
		if ( self::is_set_in_config( $key ) ) {
			return 'config';
		}
		return self::is_account_field( $key ) && ! self::can_change_account() ? 'admin' : '';
	}

	/**
	 * Put back the stored value of every field the current user may not change.
	 *
	 * WooCommerce's own Payments screen and its REST API save gateway settings for
	 * anyone who can manage WooCommerce. Without MMG Settings access only the
	 * on/off switch may change there, and account details only by an administrator.
	 */
	public static function keep_locked_fields( array $settings, array $stored ): array {
		$can_settings = class_exists( 'MMGWC_Features' ) && MMGWC_Features::user_can( 'settings' );
		$can_account = self::can_change_account();
		foreach ( array_unique( array_merge( array_keys( $settings ), array_keys( $stored ) ) ) as $key ) {
			$key = (string) $key;
			// WooCommerce lets its staff turn payment methods on and off. MMG
			// Initiated keeps its switch in this option too.
			$locked = $can_settings ? ( ! $can_account && self::is_account_field( $key ) ) : ! in_array( $key, array( 'enabled', 'initiated_enabled' ), true );
			if ( ! $locked ) {
				continue;
			}
			if ( array_key_exists( $key, $stored ) ) {
				$settings[ $key ] = $stored[ $key ];
			} else {
				unset( $settings[ $key ] );
			}
		}
		return $settings;
	}

	/**
	 * WooCommerce's newer settings API (REST v4 and the new Payments page) saves
	 * gateway settings without the filter the older routes use. While one of
	 * those requests runs, the option filter applies the same field locks.
	 */
	private static $guard_rest_save = false;

	public static function watch_rest_request( $response, $handler = null, $request = null ) {
		if ( $request instanceof WP_REST_Request
			&& strtoupper( (string) $request->get_method() ) !== 'GET'
			&& preg_match( '#^/+(wc/v4/settings/payment-gateways|wc-admin/settings/payments)(/|$)#i', (string) $request->get_route() ) === 1 ) {
			self::$guard_rest_save = true;
		}
		return $response;
	}

	/**
	 * Option filter: keep locked fields when a WooCommerce settings API request
	 * writes the settings directly.
	 */
	public static function guard_direct_save( $value ) {
		return self::$guard_rest_save && is_array( $value ) ? self::keep_locked_fields( $value, self::get_all() ) : $value;
	}

	/**
	 * Final step of every save made through WooCommerce (its Payments screen and
	 * REST API): keep locked fields and encrypt protected values.
	 */
	public static function filter_woocommerce_save( $settings, $gateway = null ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}
		$settings = self::encrypt_protected( self::keep_locked_fields( $settings, self::get_all() ) );
		// The REST API has already copied the request onto the gateway and answers
		// from that copy. Make it show what is actually saved.
		if ( $gateway instanceof WC_Payment_Gateway ) {
			$gateway->settings = $settings;
		}
		return $settings;
	}

	/**
	 * Constant mapping (wp-config.php overrides).
	 */
	private static function get_constant_override( string $key ) {
		$map = array(
			// General.
			'mode'  => 'MMGWC_MODE',
			'debug' => 'MMGWC_DEBUG',

			// Sandbox.
			'sandbox_checkout_url'  => 'MMGWC_SANDBOX_CHECKOUT_URL',
			'sandbox_merchant_id'   => 'MMGWC_SANDBOX_MERCHANT_ID',
			'sandbox_client_id'     => 'MMGWC_SANDBOX_CLIENT_ID',
			'sandbox_merchant_name' => 'MMGWC_SANDBOX_MERCHANT_NAME',
			'sandbox_secret_key'    => 'MMGWC_SANDBOX_SECRET_KEY',
			'sandbox_public_key'    => 'MMGWC_SANDBOX_PUBLIC_KEY',
			'sandbox_private_key'   => 'MMGWC_SANDBOX_PRIVATE_KEY',

			// Live.
			'live_checkout_url'  => 'MMGWC_LIVE_CHECKOUT_URL',
			'live_merchant_id'   => 'MMGWC_LIVE_MERCHANT_ID',
			'live_client_id'     => 'MMGWC_LIVE_CLIENT_ID',
			'live_merchant_name' => 'MMGWC_LIVE_MERCHANT_NAME',
			'live_secret_key'    => 'MMGWC_LIVE_SECRET_KEY',
			'live_public_key'    => 'MMGWC_LIVE_PUBLIC_KEY',
			'live_private_key'   => 'MMGWC_LIVE_PRIVATE_KEY',

			// Legacy global Merchant Initiated API overrides.
			'api_mwallet_base_url' => 'MMGWC_MWALLET_BASE_URL',
			'api_key'              => 'MMGWC_API_KEY',
			'api_wss_mid'          => 'MMGWC_WSS_MID',
			'api_wss_mkey'         => 'MMGWC_WSS_MKEY',
			'api_wss_msecret'      => 'MMGWC_WSS_MSECRET',
			'api_password'         => 'MMGWC_API_PASSWORD',

			// Environment-specific Merchant Initiated API overrides.
			'sandbox_api_mwallet_base_url' => 'MMGWC_SANDBOX_MWALLET_BASE_URL',
			'sandbox_api_key'              => 'MMGWC_SANDBOX_API_KEY',
			'sandbox_api_wss_mid'          => 'MMGWC_SANDBOX_WSS_MID',
			'sandbox_api_wss_mkey'         => 'MMGWC_SANDBOX_WSS_MKEY',
			'sandbox_api_wss_msecret'      => 'MMGWC_SANDBOX_WSS_MSECRET',
			'sandbox_api_password'         => 'MMGWC_SANDBOX_API_PASSWORD',
			'sandbox_api_credit_account_id' => 'MMGWC_SANDBOX_API_CREDIT_ACCOUNT_ID',
			'live_api_mwallet_base_url' => 'MMGWC_LIVE_MWALLET_BASE_URL',
			'live_api_key'              => 'MMGWC_LIVE_API_KEY',
			'live_api_wss_mid'          => 'MMGWC_LIVE_WSS_MID',
			'live_api_wss_mkey'         => 'MMGWC_LIVE_WSS_MKEY',
			'live_api_wss_msecret'      => 'MMGWC_LIVE_WSS_MSECRET',
			'live_api_password'         => 'MMGWC_LIVE_API_PASSWORD',
			'live_api_credit_account_id' => 'MMGWC_LIVE_API_CREDIT_ACCOUNT_ID',

			// Status mapping.
			'status_success_virtual'  => 'MMGWC_STATUS_SUCCESS_VIRTUAL',
			'status_success_physical' => 'MMGWC_STATUS_SUCCESS_PHYSICAL',
			'status_cancelled'        => 'MMGWC_STATUS_CANCELLED',
			'status_failed'           => 'MMGWC_STATUS_FAILED',
			'status_timeout'          => 'MMGWC_STATUS_TIMEOUT',
			'log_retention_days'      => 'MMGWC_LOG_RETENTION_DAYS',

			// Currency conversion.
			'currency_conversion' => 'MMGWC_ENABLE_CURRENCY_CONVERSION',
			'fx_cache_hours'      => 'MMGWC_FX_CACHE_HOURS',
		);

		if ( ! isset( $map[ $key ] ) ) {
			return null;
		}

		$const = $map[ $key ];
		if ( defined( $const ) ) {
			return constant( $const );
		}
		return null;
	}
}
