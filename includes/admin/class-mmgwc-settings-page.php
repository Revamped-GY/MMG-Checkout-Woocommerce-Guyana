<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * MMG Checkout → Settings.
 *
 * Fields come from WC_Gateway_MMGWC::$form_fields. With JavaScript the page
 * saves only the fields that changed. Without it the whole form is posted.
 */
final class MMGWC_Settings_Page {
	private const SLUG = 'mmgwc-settings';
	private const NONCE = 'mmgwc_save_settings';

	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'redirect_woocommerce_section' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_form_post' ) );
		add_action( 'wp_ajax_mmgwc_save_settings', array( __CLASS__, 'ajax_save' ) );
	}

	public static function url( string $section = '' ): string {
		return admin_url( 'admin.php?page=' . self::SLUG ) . ( $section === '' ? '' : '#' . $section );
	}

	private static function user_can_manage(): bool {
		return current_user_can( MMGWC_Features::cap_for( 'settings' ) );
	}

	/**
	 * "Manage" under WooCommerce → Settings → Payments opens this page, so the
	 * settings are edited in one place.
	 */
	public static function redirect_woocommerce_section(): void {
		if ( wp_doing_ajax() || ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) !== 'GET' ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		if ( $page !== 'wc-settings' || ! in_array( $section, array( 'mmg_checkout', 'mmg_initiated' ), true ) || ! self::user_can_manage() ) {
			return;
		}
		wp_safe_redirect( self::url( $section === 'mmg_initiated' ? 'approval' : '' ) );
		exit;
	}

	public static function enqueue_assets(): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( $page !== self::SLUG ) {
			return;
		}
		wp_enqueue_script( 'mmgwc-admin-settings', MMGWC_PLUGIN_URL . 'assets/js/admin-settings.js', array(), MMGWC_VERSION, true );
		wp_localize_script(
			'mmgwc-admin-settings',
			'mmgwcSettings',
			array( 'ajaxUrl' => admin_url( 'admin-ajax.php' ) )
		);
	}

	private static function gateway(): WC_Gateway_MMGWC {
		return new WC_Gateway_MMGWC();
	}

	// ---------------------------------------------------------------------
	// Saving
	// ---------------------------------------------------------------------

	public static function ajax_save(): void {
		check_ajax_referer( self::NONCE, 'mmgwc_nonce' );
		if ( ! self::user_can_manage() ) {
			wp_send_json_error( array( 'message' => 'You do not have permission to change these settings.' ), 403 );
		}
		$keys = isset( $_POST['mmgwc_changed'] ) ? explode( ',', sanitize_text_field( wp_unslash( $_POST['mmgwc_changed'] ) ) ) : array();
		$result = self::save( self::gateway(), $_POST, $keys );
		if ( ! empty( $result['errors'] ) ) {
			wp_send_json_error(
				array(
					'message' => 'Nothing was saved. Check the marked fields.',
					'errors'  => $result['errors'],
				),
				422
			);
		}
		wp_send_json_success( array( 'message' => 'Settings saved.', 'state' => self::state() ) );
	}

	/**
	 * The same save for browsers without JavaScript.
	 */
	public static function handle_form_post(): void {
		if ( ! isset( $_POST['mmgwc_save_settings'] ) || wp_doing_ajax() ) {
			return;
		}
		check_admin_referer( self::NONCE, 'mmgwc_nonce' );
		if ( ! self::user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'mmg-checkout-woocommerce' ) );
		}
		$gateway = self::gateway();
		$result = self::save( $gateway, $_POST, array_keys( $gateway->form_fields ) );
		set_transient( 'mmgwc_settings_result_' . get_current_user_id(), $result['errors'], MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Validate the named fields and store them together. Nothing is stored when
	 * any of them is rejected.
	 *
	 * @param array    $post Slashed request data, as WooCommerce field validators expect.
	 * @param string[] $keys Field keys to save.
	 * @return array{errors: array<string,string>}
	 */
	public static function save( WC_Payment_Gateway $gateway, array $post, array $keys ): array {
		$changes = array();
		$errors = array();
		foreach ( array_unique( $keys ) as $key ) {
			$field = $gateway->form_fields[ $key ] ?? null;
			if ( ! is_array( $field ) || ( $field['type'] ?? '' ) === 'title' || MMGWC_Settings::is_set_in_config( $key ) ) {
				continue;
			}
			$admin_only = MMGWC_Settings::lock_reason( $key ) === 'admin';
			if ( $admin_only && ! isset( $post[ $gateway->get_field_key( $key ) ] ) ) {
				continue;
			}
			try {
				$value = $gateway->get_field_value( $key, $field, $post );
			} catch ( Exception $e ) {
				$errors[ $key ] = $e->getMessage();
				continue;
			}
			$value = is_string( $value ) ? trim( $value ) : '';
			if ( ! self::is_secret( $key ) ) {
				$value = self::plain_ampersands( $value );
			}
			if ( $value === '' && ! empty( $field['default'] ) && in_array( $field['type'], array( 'text', 'select' ), true ) ) {
				$value = (string) $field['default'];
			}
			if ( $admin_only ) {
				// The page shows these read-only. Refuse anything sent anyway.
				if ( ( self::is_secret( $key ) && $value === '' ) || ( ! self::is_secret( $key ) && $value === self::value( $gateway, $key ) ) ) {
					continue;
				}
				$errors[ $key ] = 'Only an administrator can change MMG account details.';
				continue;
			}
			$error = self::field_error( $key, $field, $value, self::value( $gateway, $key ) );
			if ( $error !== '' ) {
				$errors[ $key ] = $error;
				continue;
			}
			$changes[ $key ] = $value;
		}

		if ( empty( $errors ) && ! empty( $changes ) && ! MMGWC_Settings::update_partial_checked( $changes ) ) {
			$storage_errors = MMGWC_Secure_Store::operation_errors();
			$errors['_form'] = $storage_errors[0] ?? 'The settings could not be written to the database. Try again.';
		}

		if ( empty( $errors ) ) {
			MMGWC_Logger::info( 'MMG gateway settings saved', array( 'user_id' => get_current_user_id(), 'fields' => array_keys( $changes ) ) );
		}
		return array( 'errors' => $errors );
	}

	private static function field_error( string $key, array $field, string $value, string $current ): string {
		if ( ( $field['type'] ?? '' ) === 'select' && $value !== $current && ! array_key_exists( $value, $field['options'] ) ) {
			return 'Choose one of the listed options.';
		}
		// A blank secret keeps the stored one, so there is nothing to check.
		if ( $value === '' ) {
			return '';
		}
		$mode = strpos( $key, 'live_' ) === 0 ? 'live' : 'sandbox';
		if ( substr( $key, -13 ) === '_checkout_url' ) {
			$missing = MMGWC_Payment_Context::missing_hosted_fields( array( 'mode' => $mode, 'checkout_url' => $value ) );
			return in_array( 'valid checkout_url', $missing, true )
				? 'This is not an MMG ' . ( $mode === 'live' ? 'Live' : 'Sandbox' ) . ' address. Clear the field to use the standard one.'
				: '';
		}
		if ( substr( $key, -17 ) === '_mwallet_base_url' && ! MMGWC_API::is_valid_base_url( $value, array( 'mode' => $mode ) ) ) {
			return 'This is not an MMG API address. Copy it exactly as MMG sent it, starting with https://.';
		}
		if ( substr( $key, -11 ) === '_public_key' && ! self::is_key( $value, false ) ) {
			return 'This is not a complete public key. Copy the whole file, including the BEGIN and END lines.';
		}
		if ( substr( $key, -12 ) === '_private_key' && ! self::is_key( $value, true ) ) {
			return 'This is not a complete private key. Copy the whole file, including the BEGIN and END lines.';
		}
		return '';
	}

	private static function is_key( string $pem, bool $private ): bool {
		// Pasted storage text is refused by the secure store with its own message.
		if ( $private && MMGWC_Secure_Store::is_encrypted( $pem ) ) {
			return true;
		}
		return MMGWC_Settings::is_readable_key( $pem, $private );
	}

	// ---------------------------------------------------------------------
	// State sent to the page
	// ---------------------------------------------------------------------

	/**
	 * Current values for the page. Secrets are reported as a state, never a value.
	 */
	public static function state(): array {
		$gateway = self::gateway();
		$values = array();
		$secrets = array();
		foreach ( $gateway->form_fields as $key => $field ) {
			if ( ( $field['type'] ?? '' ) === 'title' ) {
				continue;
			}
			if ( self::is_secret( $key ) ) {
				$secrets[ $key ] = MMGWC_Settings::protected_value_state( $key );
			} else {
				$values[ $key ] = self::value( $gateway, $key );
			}
		}
		ob_start();
		self::render_status( $gateway );
		return array( 'values' => $values, 'secrets' => $secrets, 'statusHtml' => (string) ob_get_clean() );
	}

	private static function is_secret( string $key ): bool {
		return in_array( $key, MMGWC_Secure_Store::protected_keys(), true );
	}

	private static function value( WC_Payment_Gateway $gateway, string $key ): string {
		if ( $key === 'debug' ) {
			return MMGWC_Settings::is_debug_enabled() ? 'yes' : 'no';
		}
		return self::plain_ampersands( (string) $gateway->get_option( $key, $gateway->form_fields[ $key ]['default'] ?? '' ) );
	}

	/**
	 * WooCommerce stores "&" in text fields as "&amp;", which MMG and the page
	 * would then show as typed.
	 */
	private static function plain_ampersands( string $value ): string {
		return strpos( $value, '<' ) === false ? str_replace( '&amp;', '&', $value ) : $value;
	}

	/**
	 * What stops customers from seeing MMG at checkout, in plain words.
	 *
	 * @return array<int,array{text:string,section:string}>
	 */
	public static function problems( string $mode ): array {
		$problems = array();
		$config = MMGWC_Settings::get_config( $mode );
		$labels = array(
			'checkout_url' => 'MMG checkout address',
			'merchant_id' => 'merchant ID',
			'client_id' => 'client ID',
			'merchant_name' => 'merchant name',
			'secret_key' => 'secret key',
			'public_key' => 'public key',
			'private_key' => 'private key',
		);
		$missing = MMGWC_Payment_Context::missing_hosted_fields( $config );
		$missing_labels = array_values( array_intersect_key( $labels, array_flip( $missing ) ) );
		$name = $mode === 'live' ? 'Live' : 'Test';
		if ( count( $missing_labels ) >= 5 ) {
			$problems[] = array( 'text' => 'Add your ' . $name . ' account details from MMG.', 'section' => 'account' );
		} elseif ( ! empty( $missing_labels ) ) {
			$problems[] = array( 'text' => $name . ' account is missing: ' . implode( ', ', $missing_labels ) . '.', 'section' => 'account' );
		}
		if ( in_array( 'valid checkout_url', $missing, true ) ) {
			$problems[] = array( 'text' => 'The ' . $name . ' MMG checkout address is not an MMG address.', 'section' => 'account' );
		}
		foreach ( array( 'public_key' => false, 'private_key' => true ) as $key => $private ) {
			if ( trim( (string) $config[ $key ] ) !== '' && ! self::is_key( (string) $config[ $key ], $private ) ) {
				$problems[] = array( 'text' => 'The ' . $name . ' ' . $labels[ $key ] . ' is not valid.', 'section' => 'account' );
			}
		}
		$currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
		if ( ! MMGWC_Payment_Context::can_process_currency( $currency ) ) {
			$problems[] = array( 'text' => 'Your store uses ' . $currency . '. MMG takes GYD, so turn on conversion.', 'section' => 'currency' );
		}
		return array_merge( $problems, self::blocking_rate() );
	}

	/** @return array<int,array{text:string,section:string}> */
	private static function blocking_rate(): array {
		$rate = self::rate_problem();
		return $rate !== null && $rate['blocked'] ? array( array( 'text' => $rate['text'], 'section' => 'currency' ) ) : array();
	}

	/**
	 * The state of the exchange rate, when the store converts to GYD and the last update failed.
	 *
	 * @return array{blocked:bool,text:string}|null
	 */
	public static function rate_problem(): ?array {
		$currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
		return $currency !== 'GYD' && MMGWC_Payment_Context::can_process_currency( $currency ) ? MMGWC_FX::problem( $currency ) : null;
	}

	/**
	 * The same for app approval, which uses the Merchant Initiated API details.
	 *
	 * @return array<int,array{text:string,section:string}>
	 */
	public static function approval_problems( string $mode ): array {
		$config = MMGWC_Settings::get_config( $mode );
		$missing = MMGWC_Payment_Verifier::missing_api_fields( $config );
		if ( empty( $missing ) && trim( (string) $config['credit_account_id'] ) !== '' ) {
			$refused = MMGWC_API::refused_sign_in( $config );
			if ( $refused === '' ) {
				return self::blocking_rate();
			}
			$text = $refused === 'mmgwc_initiated_account_locked'
				? 'At the last try, MMG had locked the API account. Ask MMG to unlock it.'
				: 'At the last try, MMG refused the API sign-in. Check the API password with MMG.';
			return array( array( 'text' => $text, 'section' => 'approval' ) );
		}
		return array( array( 'text' => 'Complete the ' . ( $mode === 'live' ? 'Live' : 'Test' ) . ' Merchant Initiated API details for app approval.', 'section' => 'approval' ) );
	}

	// ---------------------------------------------------------------------
	// Page
	// ---------------------------------------------------------------------

	private static function sections(): array {
		return array(
			'payments' => array( 'Payments', 'dashicons-money-alt' ),
			'account'  => array( 'MMG account', 'dashicons-admin-network' ),
			'checkout' => array( 'Checkout page', 'dashicons-cart' ),
			'approval' => array( 'App approval', 'dashicons-smartphone' ),
			'currency' => array( 'Currency', 'dashicons-update' ),
			'orders'   => array( 'Orders and logs', 'dashicons-clipboard' ),
		);
	}

	public static function render(): void {
		if ( ! self::user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'mmg-checkout-woocommerce' ) );
		}
		$gateway = self::gateway();
		$mode = MMGWC_Settings::get_mode();

		echo '<div class="wrap mmgwc-wrap mmgwc-settings">';
		MMGWC_Admin_UI::brandbar( 'Settings' );
		self::render_post_result( $gateway );

		echo '<form method="post" id="mmgwc-settings-form" novalidate data-mode="' . esc_attr( $mode ) . '">';
		wp_nonce_field( self::NONCE, 'mmgwc_nonce' );
		echo '<input type="hidden" name="mmgwc_save_settings" value="1">';

		echo '<div class="mmgwc-settings-layout">';
		echo '<nav class="mmgwc-settings-nav" aria-label="Settings sections"><ul>';
		foreach ( self::sections() as $id => $section ) {
			echo '<li><a href="#' . esc_attr( $id ) . '"><span class="dashicons ' . esc_attr( $section[1] ) . '" aria-hidden="true"></span>' . esc_html( $section[0] ) . '</a></li>';
		}
		echo '</ul></nav>';

		echo '<div class="mmgwc-settings-panels">';
		foreach ( self::sections() as $id => $section ) {
			echo '<section class="mmgwc-panel" id="mmgwc-panel-' . esc_attr( $id ) . '" data-section="' . esc_attr( $id ) . '" aria-labelledby="mmgwc-heading-' . esc_attr( $id ) . '">';
			echo '<h2 id="mmgwc-heading-' . esc_attr( $id ) . '" tabindex="-1">' . esc_html( $section[0] ) . '</h2>';
			call_user_func( array( __CLASS__, 'panel_' . $id ), $gateway, $mode );
			echo '</section>';
		}

		echo '<div class="mmgwc-savebar"><p class="mmgwc-savebar-text" id="mmgwc-savebar-text">Unsaved changes</p>';
		echo '<div class="mmgwc-savebar-actions">';
		echo '<button type="button" class="button mmgwc-discard">Discard</button>';
		echo '<button type="submit" class="button button-primary mmgwc-save">Save changes</button>';
		echo '</div></div>';
		echo '<p class="mmgwc-toast" role="status" aria-live="polite"></p>';
		echo '</div></div></form></div>';
	}

	private static function render_post_result( WC_Payment_Gateway $gateway ): void {
		$key = 'mmgwc_settings_result_' . get_current_user_id();
		$errors = get_transient( $key );
		if ( ! is_array( $errors ) ) {
			return;
		}
		delete_transient( $key );
		if ( empty( $errors ) ) {
			echo '<div class="notice notice-success inline"><p>Settings saved.</p></div>';
			return;
		}
		echo '<div class="notice notice-error inline"><p>Nothing was saved.</p><ul>';
		foreach ( $errors as $field => $message ) {
			$title = isset( $gateway->form_fields[ $field ]['title'] ) ? $gateway->form_fields[ $field ]['title'] . ': ' : '';
			echo '<li>' . esc_html( $title . $message ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * The payment status card, linking to the Settings page from other pages.
	 */
	public static function render_status_card(): void {
		self::render_status( self::gateway(), self::url() );
	}

	private static function render_status( WC_Payment_Gateway $gateway, string $link_base = '' ): void {
		$mode = MMGWC_Settings::get_mode();
		$enabled = self::value( $gateway, 'enabled' ) === 'yes';
		$problems = self::problems( $mode );

		if ( ! $enabled ) {
			$tone = 'off';
			$transfer = get_option( 'woocommerce_mmg_transfer_settings', array() );
			$others = array_filter( array(
				self::value( $gateway, 'initiated_enabled' ) === 'yes' ? 'app approval' : '',
				is_array( $transfer ) && ( $transfer['enabled'] ?? '' ) === 'yes' ? 'MMG transfer' : '',
			) );
			$title = empty( $others ) ? 'MMG is off' : 'The MMG payment page is off';
			$text = empty( $others ) ? 'Customers do not see MMG at checkout.' : 'Still turned on: ' . implode( ' and ', $others ) . '.';
		} elseif ( ! empty( $problems ) ) {
			$tone = 'warning';
			$title = 'MMG is on but not ready';
			$text = 'Customers cannot pay with MMG until this is fixed:';
		} elseif ( $mode === 'live' ) {
			$tone = 'live';
			$title = 'Taking live payments';
			$text = 'Customers can pay with MMG at checkout.';
		} else {
			$tone = 'test';
			$title = 'Test mode';
			$text = 'MMG shows at checkout, but no real money moves. Switch to Live when your test orders work.';
		}

		echo '<div class="mmgwc-status is-' . esc_attr( $tone ) . '">';
		echo '<p class="mmgwc-status-title"><span class="mmgwc-status-dot" aria-hidden="true"></span>' . esc_html( $title ) . '</p>';
		echo '<p>' . esc_html( $text ) . '</p>';
		if ( ! empty( $problems ) ) {
			if ( ! $enabled ) {
				echo '<p>Before you turn it on:</p>';
			}
			echo '<ul>';
			foreach ( $problems as $problem ) {
				echo '<li><a href="' . esc_url( $link_base . '#' . $problem['section'] ) . '">' . esc_html( $problem['text'] ) . '</a></li>';
			}
			echo '</ul>';
		}
		echo '</div>';

		$approval_enabled = self::value( $gateway, 'initiated_enabled' ) === 'yes';
		$approval = $approval_enabled ? self::approval_problems( $mode ) : array();
		if ( ! empty( $approval ) ) {
			echo '<div class="mmgwc-status is-warning"><p class="mmgwc-status-title"><span class="mmgwc-status-dot" aria-hidden="true"></span>App approval is on but not ready</p>';
			echo '<ul><li><a href="' . esc_url( $link_base . '#' . $approval[0]['section'] ) . '">' . esc_html( $approval[0]['text'] ) . '</a></li></ul></div>';
		}

		$rate = $enabled || $approval_enabled ? self::rate_problem() : null;
		if ( $rate !== null && ! $rate['blocked'] ) {
			echo '<div class="mmgwc-status is-warning"><p class="mmgwc-status-title"><span class="mmgwc-status-dot" aria-hidden="true"></span>The exchange rate is not up to date</p>';
			echo '<ul><li><a href="' . esc_url( admin_url( 'admin.php?page=mmgwc-diagnostics' ) ) . '">' . esc_html( $rate['text'] ) . '</a></li></ul></div>';
		}

		$orphans = get_option( 'mmgwc_payments_without_order', array() );
		$orphans = is_array( $orphans ) ? array_filter( $orphans, static function ( $row ): bool {
			return is_array( $row ) && (int) ( $row['at'] ?? 0 ) > time() - 30 * DAY_IN_SECONDS;
		} ) : array();
		if ( ! empty( $orphans ) ) {
			echo '<div class="mmgwc-status is-warning"><p class="mmgwc-status-title"><span class="mmgwc-status-dot" aria-hidden="true"></span>MMG took a payment for a deleted order</p>';
			echo '<p>Find the transaction in the MMG merchant portal, then contact the customer or refund it there.</p><ul>';
			foreach ( $orphans as $row ) {
				echo '<li>' . esc_html( sprintf( 'Order #%1$d, MMG transaction ID %2$s, %3$s', (int) ( $row['order_id'] ?? 0 ), (string) ( $row['transaction_id'] ?? '' ), wp_date( 'j M Y', (int) $row['at'] ) ) ) . '</li>';
			}
			echo '</ul></div>';
		}

		// MMG's payment response does not state the amount. Only Transaction Lookup confirms it with MMG.
		if ( $enabled && $mode === 'live' && empty( $problems ) && ! empty( MMGWC_Payment_Verifier::missing_lookup_fields( MMGWC_Settings::get_config( 'live' ) ) ) ) {
			echo '<div class="mmgwc-status is-warning"><p class="mmgwc-status-title"><span class="mmgwc-status-dot" aria-hidden="true"></span>Payment amounts are not checked with MMG</p>';
			echo '<p>MMG&#8217;s payment response does not state the amount paid. Until the Live Merchant Initiated API details are added, check each MMG order in the MMG merchant portal before you send it.</p>';
			echo '<ul><li><a href="' . esc_url( $link_base . '#approval' ) . '">Add the Live Merchant Initiated API details</a></li></ul></div>';
		}
	}

	private static function panel_payments( WC_Payment_Gateway $gateway, string $mode ): void {
		echo '<div data-mmgwc-status>';
		self::render_status( $gateway );
		echo '</div>';

		echo '<div class="mmgwc-group">';
		self::field( $gateway, 'enabled' );
		$locked = MMGWC_Settings::lock_reason( 'mode' );
		$field_name = $gateway->get_field_key( 'mode' );
		$choices = array(
			'live' => array( 'Live', 'Real payments from customers.' ),
			'sandbox' => array( 'Test', 'Practice orders with your MMG Sandbox account.' ),
		);
		echo '<fieldset class="mmgwc-field mmgwc-choice" data-field="mode"><legend>Payment mode</legend><div class="mmgwc-choice-options">';
		foreach ( $choices as $value => $choice ) {
			echo '<label><input type="radio" name="' . esc_attr( $field_name ) . '" value="' . esc_attr( $value ) . '" ' . checked( $mode, $value, false ) . disabled( $locked !== '', true, false ) . '>';
			echo '<span><strong>' . esc_html( $choice[0] ) . '</strong> ' . esc_html( $choice[1] ) . '</span></label>';
		}
		echo '</div>';
		self::field_footer( 'mode', $locked === 'admin' ? 'Only an administrator can change the payment mode.' : '', $locked );
		echo '</fieldset>';
		echo '</div>';

		$callback = WC()->api_request_url( MMGWC_WC_API_ENDPOINT );
		echo '<div class="mmgwc-group">';
		echo '<h3>Response URL for MMG</h3>';
		echo '<p>Send this address to MMG Merchant Services when you ask for your account files. MMG uses it to tell your store about each payment.</p>';
		echo '<div class="mmgwc-copyfield"><input type="text" readonly value="' . esc_attr( $callback ) . '" aria-label="Response URL for MMG" id="mmgwc-callback"><button type="button" class="button" data-copy="mmgwc-callback">Copy</button></div>';
		echo '</div>';
	}

	private static function panel_account( WC_Payment_Gateway $gateway, string $mode ): void {
		$can_import = MMGWC_Importer::user_can_import();
		echo '<p class="mmgwc-lead">MMG sends a ZIP file for your Test account and another for your Live account. ' . ( $can_import ? 'Upload it here and the details fill themselves in.' : ( MMGWC_Settings::can_change_account() ? 'Copy the details from it.' : '' ) ) . '</p>';
		self::admin_only_notice();
		self::mode_tabs( 'account', $mode );
		foreach ( array( 'live', 'sandbox' ) as $account ) {
			self::open_mode_pane( 'account', $account, $mode );
			if ( $can_import ) {
				$label = $account === 'live' ? 'Upload the Live ZIP file' : 'Upload the Test (UAT) ZIP file';
				echo '<div class="mmgwc-group mmgwc-upload" data-import="' . esc_attr( $account ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'mmgwc_import_files' ) ) . '">';
				echo '<input type="file" accept=".zip,application/zip" id="mmgwc-zip-' . esc_attr( $account ) . '">';
				echo '<label for="mmgwc-zip-' . esc_attr( $account ) . '"><span class="dashicons dashicons-upload" aria-hidden="true"></span><strong>' . esc_html( $label ) . '</strong><span>Choose the file or drop it here</span></label>';
				echo '<p class="mmgwc-upload-message" role="status" aria-live="polite"></p>';
				echo '<p class="mmgwc-hint">Files sent separately? <a href="' . esc_url( admin_url( 'admin.php?page=mmgwc-import' ) ) . '">Upload them one by one</a>.</p>';
				echo '</div>';
			}
			echo '<div class="mmgwc-group"><h3>' . esc_html( $gateway->form_fields[ $account . '_section' ]['title'] ) . '</h3><div class="mmgwc-grid">';
			foreach ( array( 'merchant_name', 'merchant_id', 'client_id', 'secret_key' ) as $name ) {
				self::field( $gateway, $account . '_' . $name );
			}
			echo '</div>';
			self::field( $gateway, $account . '_public_key' );
			self::field( $gateway, $account . '_private_key' );
			echo '<details class="mmgwc-more"><summary>Change the MMG checkout address</summary>';
			self::field( $gateway, $account . '_checkout_url' );
			echo '</details></div></div>';
		}
	}

	private static function panel_checkout( WC_Payment_Gateway $gateway ): void {
		echo '<div class="mmgwc-group">';
		self::field( $gateway, 'title' );
		self::field( $gateway, 'description' );
		self::field( $gateway, 'checkout_guide_enabled' );
		echo '</div>';
		echo '<div class="mmgwc-group"><h3>Preview</h3><p>Your theme sets the fonts and colours.</p>';
		echo '<div class="mmgwc-preview"><p class="mmgwc-preview-name"><img src="' . esc_url( WC_Gateway_MMGWC::get_gateway_icon_url() ) . '" alt="" width="24" height="24"><span data-preview="title">' . esc_html( self::value( $gateway, 'title' ) ) . '</span></p>';
		echo '<p data-preview="description">' . esc_html( wp_strip_all_tags( self::value( $gateway, 'description' ) ) ) . '</p>';
		echo '<p class="mmgwc-preview-guide" data-preview="checkout_guide_enabled"' . ( self::value( $gateway, 'checkout_guide_enabled' ) === 'yes' ? '' : ' hidden' ) . '>How to pay on the MMG page</p></div></div>';
	}

	private static function panel_approval( WC_Payment_Gateway $gateway, string $mode ): void {
		echo '<p class="mmgwc-lead">Optional. Most stores do not need this. It uses a separate set of details from MMG, called the Merchant Initiated API.</p>';
		echo '<div class="mmgwc-group">';
		self::field( $gateway, 'initiated_enabled' );
		self::field( $gateway, 'initiated_title' );
		self::field( $gateway, 'initiated_description' );
		echo '</div>';
		self::admin_only_notice();
		self::mode_tabs( 'approval', $mode );
		foreach ( array( 'live', 'sandbox' ) as $account ) {
			self::open_mode_pane( 'approval', $account, $mode );
			echo '<div class="mmgwc-group"><h3>' . esc_html( $gateway->form_fields[ $account . '_api_section' ]['title'] ) . '</h3>';
			echo '<p>The same details let MMG Checkout confirm the amount of each payment with MMG, and let Verify payment on an order ask MMG for the result. Normal MMG checkout works without them.</p><div class="mmgwc-grid">';
			foreach ( array( 'api_key', 'api_wss_mid', 'api_password', 'api_wss_msecret', 'api_wss_mkey', 'api_credit_account_id' ) as $name ) {
				self::field( $gateway, $account . '_' . $name );
			}
			echo '</div>';
			self::field( $gateway, $account . '_api_mwallet_base_url' );
			echo '</div></div>';
		}
	}

	private static function panel_currency( WC_Payment_Gateway $gateway ): void {
		$currency = (string) get_woocommerce_currency();
		echo '<p class="mmgwc-lead">' . esc_html( $currency === 'GYD' ? 'Your store uses Guyana dollars, so no conversion is needed.' : 'Your store uses ' . $currency . '. MMG takes Guyana dollars only.' ) . '</p>';
		echo '<div class="mmgwc-group">';
		self::field( $gateway, 'currency_conversion' );
		self::field( $gateway, 'fx_cache_hours' );
		echo '</div>';
	}

	private static function panel_orders( WC_Payment_Gateway $gateway ): void {
		echo '<div class="mmgwc-group"><h3>Order status after payment</h3><p>The standard choices suit most stores.</p><div class="mmgwc-grid">';
		foreach ( array( 'status_success_physical', 'status_success_virtual', 'status_cancelled', 'status_failed', 'status_timeout' ) as $key ) {
			self::field( $gateway, $key );
		}
		echo '</div></div>';
		echo '<div class="mmgwc-group"><h3>Logs</h3>';
		self::field( $gateway, 'debug' );
		self::field( $gateway, 'log_retention_days' );
		if ( MMGWC_Features::is_enabled( 'logs' ) && MMGWC_Features::user_can( 'logs' ) ) {
			echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=mmgwc-logs' ) ) . '">View logs</a></p>';
		}
		echo '</div>';
	}

	private static function admin_only_notice(): void {
		if ( ! MMGWC_Settings::can_change_account() ) {
			echo '<div class="notice notice-info inline"><p>Only an administrator can change the MMG account details below.</p></div>';
		}
	}

	private static function mode_tabs( string $group, string $mode ): void {
		echo '<div class="mmgwc-tabs" role="tablist" aria-label="Account">';
		foreach ( array( 'live' => 'Live', 'sandbox' => 'Test (Sandbox)' ) as $account => $label ) {
			$selected = $account === $mode;
			echo '<button type="button" role="tab" id="mmgwc-tab-' . esc_attr( $group . '-' . $account ) . '" aria-controls="mmgwc-pane-' . esc_attr( $group . '-' . $account ) . '" aria-selected="' . ( $selected ? 'true' : 'false' ) . '" tabindex="' . ( $selected ? '0' : '-1' ) . '">' . esc_html( $label ) . '</button>';
		}
		echo '</div>';
	}

	private static function open_mode_pane( string $group, string $account, string $mode ): void {
		echo '<div class="mmgwc-pane' . ( $account === $mode ? ' is-active' : '' ) . '" role="tabpanel" id="mmgwc-pane-' . esc_attr( $group . '-' . $account ) . '" aria-labelledby="mmgwc-tab-' . esc_attr( $group . '-' . $account ) . '">';
	}

	// ---------------------------------------------------------------------
	// Fields
	// ---------------------------------------------------------------------

	private static function field( WC_Payment_Gateway $gateway, string $key ): void {
		$field = $gateway->form_fields[ $key ];
		$type = (string) $field['type'];
		$id = $gateway->get_field_key( $key );
		$secret = self::is_secret( $key );
		$locked = MMGWC_Settings::lock_reason( $key );
		// Instructions such as "Paste the whole file" do not apply to a read-only field.
		$help = $locked === 'admin' ? '' : (string) ( $field['help'] ?? $field['description'] ?? '' );
		$described = ' aria-describedby="' . esc_attr( 'mmgwc-help-' . $key . ' mmgwc-error-' . $key ) . '"' . disabled( $locked !== '', true, false );
		$value = $secret ? '' : self::value( $gateway, $key );

		if ( $type === 'checkbox' ) {
			echo '<div class="mmgwc-field mmgwc-toggle" data-field="' . esc_attr( $key ) . '"><label for="' . esc_attr( $id ) . '"><span class="mmgwc-label">' . esc_html( $field['label'] ) . '</span>';
			echo '<input type="checkbox" role="switch" id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '" value="1" ' . checked( $value, 'yes', false ) . $described . '></label>';
			self::field_footer( $key, $help, $locked );
			echo '</div>';
			return;
		}

		$state = $secret ? MMGWC_Settings::protected_value_state( $key ) : '';
		echo '<div class="mmgwc-field" data-field="' . esc_attr( $key ) . '"' . ( $secret ? ' data-secret="' . esc_attr( $state ) . '"' : '' ) . '>';
		echo '<label class="mmgwc-label" for="' . esc_attr( $id ) . '">' . esc_html( $field['title'] ) . '</label>';
		if ( $secret ) {
			echo '<div class="mmgwc-stored"><span><span class="dashicons dashicons-lock" aria-hidden="true"></span> Saved securely</span>';
			if ( $locked === '' ) {
				echo '<button type="button" class="button" data-replace="' . esc_attr( $id ) . '" aria-label="Replace ' . esc_attr( $field['title'] ) . '">Replace</button>';
			}
			echo '</div>';
		}
		if ( $type === 'textarea' ) {
			$pem = substr( $key, -4 ) === '_key';
			echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '" rows="' . ( $pem ? 5 : 3 ) . '"' . ( $pem ? ' class="code" spellcheck="false" autocomplete="off"' : '' ) . $described . '>' . esc_textarea( $value ) . '</textarea>';
		} elseif ( $type === 'select' ) {
			echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '"' . $described . '>';
			$options = $field['options'];
			if ( ! array_key_exists( $value, $options ) ) {
				$options[ $value ] = $locked !== '' ? $value : $value . ' (no longer available)';
			}
			foreach ( $options as $option => $label ) {
				echo '<option value="' . esc_attr( (string) $option ) . '" ' . selected( $value, (string) $option, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
		} else {
			$attributes = $secret ? ' autocomplete="new-password"' : ' autocomplete="off"';
			if ( substr( $key, -4 ) === '_url' ) {
				$attributes .= ' inputmode="url" spellcheck="false"';
			}
			echo '<input type="' . ( $secret ? 'password' : 'text' ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '" value="' . esc_attr( $value ) . '"' . $attributes . $described . '>';
		}
		if ( $secret ) {
			echo '<p class="mmgwc-unreadable">The saved value cannot be read on this site. Enter it again.</p>';
		}
		self::field_footer( $key, $help, $locked );
		echo '</div>';
	}

	private static function field_footer( string $key, string $help, string $locked ): void {
		if ( $locked === 'config' ) {
			$help = 'Set in wp-config.php, so it cannot be changed here.';
		}
		echo '<p class="mmgwc-hint" id="' . esc_attr( 'mmgwc-help-' . $key ) . '">' . esc_html( $help ) . '</p>';
		echo '<p class="mmgwc-error" id="' . esc_attr( 'mmgwc-error-' . $key ) . '" hidden></p>';
	}
}
