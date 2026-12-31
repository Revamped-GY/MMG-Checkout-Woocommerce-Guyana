<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WC_Gateway_MMGWC extends WC_Payment_Gateway {
	private const HOSTED_SESSION_PREFIX = 'mmgwc_checkout_session_';
	private const HOSTED_CALLBACK_PREFIX = 'mmgwc_hosted_callback_';
	private const HOSTED_CALLBACK_PROCESSING_PREFIX = 'mmgwc_hosted_processing_';
	private const HOSTED_CALLBACK_QUEUE_MARKER = 'mmgwc_hosted_callback_queue_present';
	private const HOSTED_CALLBACK_RECOVERY_CURSOR = 'mmgwc_hosted_callback_recovery_cursor';
	private const HOSTED_CALLBACK_HOOK = 'mmgwc_process_hosted_callback';
	private const HOSTED_CALLBACK_MAX_PROCESSING_FAILURES = 8;
	private const HOSTED_CALLBACK_MAX_AGE = DAY_IN_SECONDS;
	private const HOSTED_CALLBACK_PROCESSING_LOCK_TTL = 1200;
	private $rendering_settings_html = false;

	public function __construct() {
		$this->id = 'mmg_checkout';
		$this->method_title = 'MMG Checkout';
		$this->method_description = 'Accept MMG payments. Customers pay on the MMG page and return to your store.';
		$this->has_fields = true;

		$this->supports = array( 'products', 'pay_for_order' );

		$this->init_form_fields();
		$this->init_settings();
		$this->maybe_migrate_checkout_urls();


		$this->title = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->enabled = $this->get_option( 'enabled' );

		// Frontend presentation. The title stays plain text: WooCommerce saves it on the order, and booking plugins
		// such as Amelia refuse a payment name longer than 255 characters. The logo is the gateway icon instead.
		$this->icon = self::get_gateway_icon_url();
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_frontend_assets' ) );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );

		// Encrypt protected keys before they hit the database on save.
		add_filter( 'woocommerce_settings_api_sanitized_fields_' . $this->id, array( $this, 'filter_sanitize_sensitive_fields' ) );
		// WooCommerce's REST API saves gateway settings for anyone who can manage WooCommerce.
		add_filter( 'woocommerce_gateway_' . $this->id . '_settings_values', array( 'MMGWC_Settings', 'filter_woocommerce_save' ), 10, 2 );

	}

	/**
	 * Gateway icon URL (filterable).
	 */
	public static function get_gateway_icon_url() {
		$default = defined( 'MMGWC_GATEWAY_ICON_URL' ) ? MMGWC_GATEWAY_ICON_URL : '';
		return apply_filters( 'mmgwc_gateway_icon_url', $default );
	}

	/**
	 * Enqueue lightweight frontend styles for checkout label alignment.
	 */
	public static function enqueue_frontend_assets() {
		if ( is_admin() ) {
			return;
		}
		if ( ! function_exists( 'is_checkout' ) ) {
			return;
		}
		if ( ! is_checkout() && ! is_checkout_pay_page() ) {
			return;
		}
		wp_enqueue_style( 'mmgwc-gateway-frontend', MMGWC_PLUGIN_URL . 'assets/css/gateway.css', array(), MMGWC_VERSION );
		wp_enqueue_script( 'mmgwc-checkout-guide', MMGWC_PLUGIN_URL . 'assets/js/checkout-guide.js', array(), MMGWC_VERSION, true );
	}

	/**
	 * Render the hosted-checkout explanation only while MMG is selected.
	 */
	public function payment_fields() {
		echo wp_kses_post(
			self::get_checkout_content_html(
				(string) $this->description,
				(string) $this->get_option( 'checkout_guide_enabled', 'yes' ) === 'yes'
			)
		);
	}

	/**
	 * Build shared Classic Checkout and Checkout Blocks content.
	 */
	public static function get_checkout_content_html( string $description, bool $show_guide ): string {
		$options_image_url = MMGWC_PLUGIN_URL . 'assets/images/mmg-hosted-login-options.png';
		$fields_image_url = MMGWC_PLUGIN_URL . 'assets/images/mmg-hosted-login-fields.png';
		ob_start();
		if ( trim( $description ) !== '' ) {
			echo '<div class="mmgwc-gateway-description">' . wpautop( wp_kses_post( $description ) ) . '</div>';
		}
		if ( $show_guide ) {
			?>
			<details class="mmgwc-checkout-guide">
				<summary>How to pay on the MMG page</summary>
				<p><strong>Username means the phone number registered to your MMG account.</strong></p>
				<ol>
					<li>Choose <strong>Login</strong>.</li>
					<li>Enter your MMG phone number and password, then select <strong>Continue</strong>.</li>
					<li>MMG will then show an OTP form. Enter the code sent to that phone number to approve the payment.</li>
				</ol>
				<p>Use <strong>Pay with QR</strong> only when you can scan the code with the MMG app on another device.</p>
				<div class="mmgwc-guide-images" aria-label="MMG checkout examples">
					<a class="mmgwc-guide-image" href="<?php echo esc_url( $options_image_url ); ?>" data-mmgwc-lightbox aria-label="Open a larger preview showing the Login and Pay with QR choices">
						<img src="<?php echo esc_url( $options_image_url ); ?>" alt="MMG checkout with Login and Pay with QR choices" loading="lazy" decoding="async" width="1195" height="636">
						<span>1. Choose Login</span>
					</a>
					<a class="mmgwc-guide-image mmgwc-guide-image-fields" href="<?php echo esc_url( $fields_image_url ); ?>" data-mmgwc-lightbox aria-label="Open a larger preview showing the MMG username and password fields">
						<img src="<?php echo esc_url( $fields_image_url ); ?>" alt="MMG Login form with the username and password entered" loading="lazy" decoding="async" width="1223" height="634">
						<span>2. Enter phone number and password</span>
					</a>
				</div>
				<p class="mmgwc-guide-retry">If the MMG page stops after switching between Login and QR, return to checkout and start again. This opens a fresh MMG session.</p>
			</details>
			<?php
		}
		return (string) ob_get_clean();
	}

	/**
	 * MMG logo beside the gateway name on the classic checkout and pay-for-order screens.
	 */
	public function get_icon() {
		$icon = $this->icon ? '<img class="mmgwc-gateway-icon" src="' . esc_url( WC_HTTPS::force_https_url( $this->icon ) ) . '" alt="" width="20" height="20">' : '';
		return apply_filters( 'woocommerce_gateway_icon', $icon, $this->id );
	}

	/**
	 * Orders placed with 2.19.1 or earlier saved the gateway name with the logo's HTML. Read it as plain text, so
	 * order screens, emails and booking plugins get "MMG Checkout" and not markup.
	 *
	 * @param string   $title Payment method title.
	 * @param WC_Order $order Order.
	 */
	public static function filter_order_payment_method_title( $title, $order ) {
		if ( ! is_string( $title ) || strpos( $title, '<' ) === false || ! is_object( $order ) || ! method_exists( $order, 'get_payment_method' ) ) {
			return $title;
		}
		if ( ! in_array( (string) $order->get_payment_method( 'edit' ), array( 'mmg_checkout', 'mmg_initiated' ), true ) ) {
			return $title;
		}
		return trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $title ) ) );
	}

	/**
	 * Allow optional wp-config.php constant overrides.
	 *
	 * MMGWC_Settings::get handles decryption transparently for protected keys,
	 * so callers always see plaintext.
	 */
	public function get_option( $key, $empty_value = null ) {
		$default = parent::get_option( $key, $empty_value );
		if (
			$this->rendering_settings_html
			&& class_exists( 'MMGWC_Secure_Store' )
			&& in_array( (string) $key, MMGWC_Secure_Store::protected_keys(), true )
		) {
			return '';
		}
		return MMGWC_Settings::get( (string) $key, $default );
	}

	/**
	 * Render protected fields as empty replacement inputs. Existing values are
	 * preserved when the administrator leaves these fields blank.
	 */
	public function generate_settings_html( $form_fields = array(), $echo = true ) {
		$this->rendering_settings_html = true;
		try {
			return parent::generate_settings_html( $form_fields, $echo );
		} finally {
			$this->rendering_settings_html = false;
		}
	}

	/**
	 * The standard hosted method requires only the credentials documented for
	 * Merchant Checkout. Merchant Initiated API fields are optional here.
	 */
	public function is_available() {
		if ( ! parent::is_available() ) {
			return false;
		}
		$config = $this->get_active_config();
		return empty( MMGWC_Payment_Context::missing_hosted_fields( $config ) )
			&& MMGWC_Payment_Context::can_process_currency( MMGWC_Payment_Context::current_checkout_currency() );
	}

	/**
	 * WooCommerce's Payments screen saves through here: keep fields the user may
	 * not change and encrypt protected values before they reach the database.
	 */
	public function filter_sanitize_sensitive_fields( $sanitized ) {
		return MMGWC_Settings::filter_woocommerce_save( $sanitized );
	}

	/**
	 * Save one value through the plugin's own storage. WooCommerce's version would
	 * load all stored credentials on every page of the site.
	 */
	public function update_option( $key, $value = '' ) {
		if ( empty( $this->settings ) ) {
			$this->init_settings();
		}
		$this->settings[ $key ] = $value;
		if ( $key === 'enabled' ) {
			$this->enabled = $value === 'yes' ? 'yes' : 'no';
		}
		return MMGWC_Settings::update_partial_checked( array( $key => $value ) );
	}

	/**
	 * Keep large credential fields out of the autoloaded option set when the
	 * installed WordPress version supports changing autoload safely.
	 */
	public function process_admin_options() {
		// WooCommerce's Payments screen saves for anyone who can manage WooCommerce.
		if ( ! MMGWC_Features::user_can( 'settings' ) ) {
			if ( class_exists( 'WC_Admin_Settings' ) ) {
				WC_Admin_Settings::add_error( 'You do not have permission to change MMG settings.' );
			}
			return false;
		}
		$result = parent::process_admin_options();
		if ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( $this->get_option_key(), false );
		}
		return $result;
	}

	public function init_form_fields() {
		// Order status options for advanced mapping.
		$wc_statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
		$paid_statuses = function_exists( 'wc_get_is_paid_statuses' ) ? (array) wc_get_is_paid_statuses() : array( 'processing', 'completed' );
		$status_options_paid = array( '' => 'WooCommerce default' );
		$status_options_unpaid = array();
		$protected_unpaid_statuses = array( 'refunded', 'trash', 'auto-draft', 'checkout-draft', 'draft', 'inherit', 'future', 'private', 'publish' );
		foreach ( $wc_statuses as $key => $label ) {
			$slug = str_replace( 'wc-', '', (string) $key );
			if ( in_array( $slug, $paid_statuses, true ) ) {
				$status_options_paid[ $slug ] = $label;
			} elseif ( ! in_array( $slug, $protected_unpaid_statuses, true ) ) {
				$status_options_unpaid[ $slug ] = $label;
			}
		}
		if ( count( $status_options_paid ) === 1 ) {
			$status_options_paid['processing'] = 'Processing';
			$status_options_paid['completed'] = 'Completed';
		}
		if ( empty( $status_options_unpaid ) ) {
			$status_options_unpaid = array( 'pending' => 'Pending payment', 'on-hold' => 'On hold', 'cancelled' => 'Cancelled', 'failed' => 'Failed' );
		}

		$this->form_fields = array_merge(
			array(
				'enabled' => array(
					'title' => 'Accept MMG payments',
					'label' => 'Accept MMG payments',
					'type' => 'checkbox',
					'default' => 'no',
					'description' => 'Shows MMG as a payment method at checkout.',
				),
				'mode' => array(
					'title' => 'Payment mode',
					'type' => 'select',
					'default' => 'sandbox',
					'options' => array(
						'live' => 'Live',
						'sandbox' => 'Test (Sandbox)',
					),
				),
				'title' => array(
					'title' => 'Name at checkout',
					'type' => 'text',
					'default' => 'MMG',
					'description' => 'The payment method name customers choose.',
				),
				'description' => array(
					'title' => 'Text under the name',
					'type' => 'textarea',
					'default' => 'You will be redirected to MMG. On the MMG page, Username means your MMG phone number.',
					'description' => 'Shown when the customer selects MMG.',
				),
				'checkout_guide_enabled' => array(
					'title' => 'How to pay guide',
					'label' => 'How to pay guide',
					'type' => 'checkbox',
					'default' => 'yes',
					'description' => 'Adds a short guide to the MMG login page, with pictures. It opens only when the customer selects it.',
				),
			),
			self::account_fields( 'live' ),
			self::account_fields( 'sandbox' ),
			array(
				'initiated_enabled' => array(
					'title' => 'Offer app approval',
					'label' => 'Offer app approval',
					'type' => 'checkbox',
					'default' => 'no',
					'description' => 'Adds a second MMG option. The customer enters a phone number and approves the payment in the MMG app.',
				),
				'initiated_title' => array(
					'title' => 'Name at checkout',
					'type' => 'text',
					'default' => 'Approve in the MMG app',
				),
				'initiated_description' => array(
					'title' => 'Text under the name',
					'type' => 'textarea',
					'default' => 'Enter the phone number registered to your MMG account. Open the MMG app and approve the payment request before it expires.',
				),
			),
			self::api_fields( 'live' ),
			self::api_fields( 'sandbox' ),
			array(
				'currency_conversion' => array(
					'title' => 'Convert to Guyana dollars',
					'label' => 'Convert to Guyana dollars',
					'type' => 'checkbox',
					'default' => 'no',
					'description' => 'Charges the order in GYD at the current exchange rate, rounded to the nearest 100 GYD. The order keeps its original total in your reports.',
				),
				'fx_cache_hours' => array(
					'title' => 'Update the exchange rate every',
					'type' => 'select',
					'default' => '12',
					'options' => array(
						'1' => '1 hour',
						'6' => '6 hours',
						'12' => '12 hours',
						'24' => '24 hours',
					),
				),
				'status_success_physical' => array(
					'title' => 'Paid, with items to ship',
					'type' => 'select',
					'default' => '',
					'options' => $status_options_paid,
				),
				'status_success_virtual' => array(
					'title' => 'Paid, virtual or downloadable only',
					'type' => 'select',
					'default' => '',
					'options' => $status_options_paid,
				),
				'status_cancelled' => array(
					'title' => 'Customer cancelled',
					'type' => 'select',
					'default' => 'cancelled',
					'options' => $status_options_unpaid,
				),
				'status_failed' => array(
					'title' => 'Payment failed',
					'type' => 'select',
					'default' => 'failed',
					'options' => $status_options_unpaid,
				),
				'status_timeout' => array(
					'title' => 'Payment timed out',
					'type' => 'select',
					'default' => 'failed',
					'options' => $status_options_unpaid,
				),
				'debug' => array(
					'title' => 'Detailed logs',
					'label' => 'Detailed logs',
					'type' => 'checkbox',
					'default' => 'no',
					'description' => 'Turn this on while solving a problem. Keys and passwords are removed from the log.',
				),
				'log_retention_days' => array(
					'title' => 'Keep logs for',
					'type' => 'select',
					'default' => '14',
					'description' => 'Older MMG log files are deleted.',
					'options' => array(
						'7' => '7 days',
						'14' => '14 days',
						'30' => '30 days',
					),
				),
			)
		);

		$this->mark_protected_form_fields();
	}

	/**
	 * Merchant Checkout details for one mode, as listed in MMG's setup.cfg.
	 */
	private static function account_fields( string $mode ): array {
		$live = $mode === 'live';
		return array(
			$mode . '_section' => array(
				'title' => $live ? 'Live account' : 'Test (Sandbox) account',
				'type' => 'title',
			),
			$mode . '_merchant_name' => array(
				'title' => 'Merchant name',
				'type' => 'text',
			),
			$mode . '_merchant_id' => array(
				'title' => 'Merchant ID',
				'type' => 'text',
			),
			$mode . '_client_id' => array(
				'title' => 'Client ID',
				'type' => 'text',
			),
			$mode . '_secret_key' => array(
				'title' => 'Secret key',
				'type' => 'password',
			),
			$mode . '_public_key' => array(
				'title' => 'Public key',
				'type' => 'textarea',
				'description' => 'Paste the whole file, including the BEGIN and END lines.',
			),
			$mode . '_private_key' => array(
				'title' => 'Private key',
				'type' => 'textarea',
				'description' => 'Paste the whole file, including the BEGIN and END lines.',
			),
			$mode . '_checkout_url' => array(
				'title' => 'MMG checkout address',
				'type' => 'text',
				'default' => MMGWC_Settings::DEFAULT_CHECKOUT_URLS[ $mode ],
				'description' => 'Change this only if MMG gives you a different address.',
			),
		);
	}

	/**
	 * Optional Merchant Initiated API details for one mode, in the order of
	 * MMG's Postman environment.
	 */
	private static function api_fields( string $mode ): array {
		$live = $mode === 'live';
		return array(
			$mode . '_api_section' => array(
				'title' => $live ? 'Live Merchant Initiated API' : 'Test (Sandbox) Merchant Initiated API',
				'type' => 'title',
			),
			$mode . '_api_key' => array(
				'title' => 'API key (x-api-key)',
				'type' => 'password',
			),
			$mode . '_api_wss_mid' => array(
				'title' => 'Merchant phone number (x-wss-mid)',
				'type' => 'text',
			),
			$mode . '_api_password' => array(
				'title' => 'API password (PASSWORD)',
				'type' => 'password',
			),
			$mode . '_api_wss_msecret' => array(
				'title' => 'Merchant secret (x-wss-msecret)',
				'type' => 'password',
			),
			$mode . '_api_wss_mkey' => array(
				'title' => 'Merchant key (x-wss-mkey)',
				'type' => 'password',
			),
			$mode . '_api_mwallet_base_url' => array(
				'title' => 'API address (BASE_URL_MWALLET)',
				'type' => 'text',
				'default' => $live ? '' : MMGWC_Settings::DEFAULT_SANDBOX_API_BASE,
			),
			$mode . '_api_credit_account_id' => array(
				'title' => 'Account to credit (creditParty.accountid)',
				'type' => 'text',
				'description' => 'Leave blank to use the merchant phone number.',
			),
		);
	}

	/**
	 * Explain protected replacement fields without exposing plaintext or encrypted values.
	 */
	private function mark_protected_form_fields(): void {
		if ( ! class_exists( 'MMGWC_Secure_Store' ) ) {
			return;
		}
		foreach ( MMGWC_Secure_Store::protected_keys() as $key ) {
			if ( ! isset( $this->form_fields[ $key ] ) || ! is_array( $this->form_fields[ $key ] ) ) {
				continue;
			}
			$state = MMGWC_Settings::protected_value_state( $key );
			$status = '';
			if ( $state === 'constant' ) {
				$status = 'This value is supplied through wp-config.php and is not shown here.';
			} elseif ( $state === 'stored' || $state === 'legacy_plaintext' ) {
				$status = 'A protected value is stored. Leave this field blank to keep it.';
			} elseif ( $state === 'unreadable' ) {
				$status = '<strong>The stored value cannot be decrypted on this site. Re-enter the original credential to replace it.</strong>';
			}
			if ( $status === '' ) {
				continue;
			}
			$description = isset( $this->form_fields[ $key ]['description'] )
				? trim( (string) $this->form_fields[ $key ]['description'] )
				: '';
			$this->form_fields[ $key ]['help'] = $description;
			$this->form_fields[ $key ]['description'] = $description === '' ? $status : $description . ' ' . $status;
			$this->form_fields[ $key ]['placeholder'] = $state === 'unreadable'
				? 'Re-enter the original credential'
				: 'Stored securely. Leave blank to keep.';
		}
	}

	private function is_debug_enabled(): bool {
		return MMGWC_Settings::is_debug_enabled();
	}

	private function get_mode(): string {
		$mode = (string) $this->get_option( 'mode', 'sandbox' );
		return $mode === 'live' ? 'live' : 'sandbox';
	}

/**
 * Normalise checkout base URL values for known production hosts.
 */
private function normalize_checkout_url( string $url, string $mode ): string {
	$url = trim( $url );
	if ( $url === '' ) {
		return '';
	}

	$mode = $mode === 'live' ? 'live' : 'sandbox';

	// Some older builds used mmgpg.mmg.gy, which can cause "site can’t be reached".
	if ( $mode === 'live' && strpos( $url, 'mmgpg.mmg.gy' ) !== false ) {
		$url = str_replace( 'mmgpg.mmg.gy', 'mmgpg.mymmg.gy', $url );
	}

	return $url;
}

/**
 * Auto-migrate known bad URLs in saved settings.
 */
private function maybe_migrate_checkout_urls(): void {
	$changed = false;

	if ( isset( $this->settings['live_checkout_url'] ) ) {
		$old = (string) $this->settings['live_checkout_url'];
		$new = $this->normalize_checkout_url( $old, 'live' );
		if ( $new !== '' && $new !== $old ) {
			$this->settings['live_checkout_url'] = $new;
			$changed = true;
		}
	}

	if ( $changed ) {
		update_option( $this->get_option_key(), $this->settings );
	}
}


	public function get_config_for_mode( string $mode ): array {
		$config = MMGWC_Settings::get_config( $mode );
		$config['checkout_url'] = $this->normalize_checkout_url( (string) $config['checkout_url'], (string) $config['mode'] );
		return $config;
	}

	private function get_active_config(): array {
		return $this->get_config_for_mode( $this->get_mode() );
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array( 'result' => 'failure' );
		}

		// If the order is already paid / no longer needs payment, short-circuit safely.
		if ( ! $order->needs_payment() ) {
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		$closed = MMGWC_Payment_Context::closed_link_message( $order );
		if ( $closed !== '' ) {
			wc_add_notice( $closed, 'error' );
			return array( 'result' => 'failure' );
		}

		try {
			$redirect = $this->build_mmg_redirect_url( $order );
		} catch ( Throwable $e ) {
			MMGWC_Logger::error( 'MMG build redirect failed: ' . $e->getMessage(), array( 'order_id' => $order->get_id() ) );
			wc_add_notice( 'Could not start MMG payment. Please try again.', 'error' );
			return array( 'result' => 'failure' );
		}

		return array(
			'result' => 'success',
			'redirect' => $redirect,
		);
	}

	private function new_merchant_transaction_id( WC_Order $order, int $timestamp ): string {
		return (string) $order->get_id() . '-' . (string) $timestamp . '-' . bin2hex( random_bytes( 16 ) );
	}

	private static function hosted_config_fingerprint( array $config ): string {
		$values = array();
		foreach ( array( 'mode', 'checkout_url', 'merchant_id', 'client_id', 'merchant_name', 'secret_key', 'public_key', 'private_key' ) as $key ) {
			$values[ $key ] = isset( $config[ $key ] ) && is_scalar( $config[ $key ] ) ? (string) $config[ $key ] : '';
		}
		$encoded = wp_json_encode( $values, JSON_UNESCAPED_SLASHES );
		return hash( 'sha256', is_string( $encoded ) ? $encoded : '' );
	}

	public function build_mmg_redirect_url( WC_Order $order, bool $force_new = false ): string {
		return (string) $this->with_locked_mmg_redirect_url(
			$order,
			$force_new,
			static function( string $url, WC_Order $locked_order ) {
				return $url;
			}
		);
	}

	/**
	 * Build and consume a hosted checkout URL while the plugin order lock remains
	 * held. Admin delivery uses this to prevent another checkout request from
	 * paying the order between URL generation and email delivery.
	 */
	public function with_locked_mmg_redirect_url( WC_Order $order, bool $force_new, callable $consumer ) {
		$order_id = (int) $order->get_id();
		if ( ! MMGWC_Payment_Verifier::acquire_order_lock( $order_id ) ) {
			throw new RuntimeException( 'An MMG checkout session is already being created for this order.' );
		}

		try {
			$fresh_order = MMGWC_Payment_Context::fresh_order( $order_id );
			if ( ! $fresh_order instanceof WC_Order || $fresh_order->get_payment_method() !== 'mmg_checkout' ) {
				throw new RuntimeException( 'The MMG order is no longer available.' );
			}
			if ( ! $fresh_order->needs_payment() || $fresh_order->is_paid() ) {
				throw new RuntimeException( 'The order no longer accepts payment.' );
			}
			$url = $this->build_mmg_redirect_url_locked( $fresh_order, $force_new );
			if ( ! MMGWC_Payment_Verifier::renew_order_lock( $order_id ) ) {
				throw new RuntimeException( 'The MMG order changed while its payment link was being created.' );
			}
			return $consumer( $url, $fresh_order );
		} finally {
			MMGWC_Payment_Verifier::release_order_lock( $order_id );
		}
	}

	private function build_mmg_redirect_url_locked( WC_Order $order, bool $force_new = false ): string {
		$config = $this->get_active_config();

		$missing_hosted_fields = MMGWC_Payment_Context::missing_hosted_fields( $config );
		if ( ! empty( $missing_hosted_fields ) ) {
			throw new RuntimeException( 'Missing MMG setting: ' . $missing_hosted_fields[0] );
		}
		$public_key = function_exists( 'openssl_pkey_get_public' ) ? @openssl_pkey_get_public( (string) $config['public_key'] ) : false;
		$private_key = function_exists( 'openssl_pkey_get_private' ) ? @openssl_pkey_get_private( (string) $config['private_key'] ) : false;
		if ( $public_key === false || $private_key === false ) {
			throw new RuntimeException( 'The MMG public or private key is not valid key material.' );
		}
		if ( function_exists( 'openssl_pkey_free' ) ) {
			@openssl_pkey_free( $public_key );
			@openssl_pkey_free( $private_key );
		}

		// Reuse a newly created URL briefly so duplicate checkout submissions cannot
		// invalidate each other. A later retry gets a fresh merchant transaction ID
		// because MMG rejects identifiers that have already been submitted. Sites can
		// change the 15-second window with mmgwc_checkout_session_reuse_seconds.
		$now             = time();
		$last_url  = (string) $order->get_meta( '_mmgwc_last_checkout_url' );
		$last_at   = (int) $order->get_meta( '_mmgwc_last_checkout_url_at' );
		$last_mode = (string) $order->get_meta( '_mmgwc_last_checkout_url_mode' );
		$last_merchant_transaction_id = trim( (string) $order->get_meta( MMGWC_META_MERCHANT_TXN_ID ) );
		$last_session = self::hosted_session_context( $last_merchant_transaction_id );

		$reuse_window_seconds = (int) apply_filters( 'mmgwc_checkout_session_reuse_seconds', 15 );
		if ( $reuse_window_seconds < 0 ) {
			$reuse_window_seconds = 0;
		}

		$reuse_snapshot_matches = is_array( $last_session )
			&& hash_equals( (string) $last_session['merchant_transaction_id'], $last_merchant_transaction_id )
			&& hash_equals( (string) $last_session['expected_order_total'], wc_format_decimal( $order->get_total(), 2 ) )
			&& hash_equals( strtoupper( (string) $last_session['expected_order_currency'] ), strtoupper( (string) $order->get_currency() ) )
			&& hash_equals( (string) $last_session['expected_merchant_id'], (string) $config['merchant_id'] )
			&& isset( $last_session['hosted_config_fingerprint'], $last_session['checkout_url_hash'] )
			&& hash_equals( (string) $last_session['hosted_config_fingerprint'], self::hosted_config_fingerprint( $config ) )
			&& hash_equals( (string) $last_session['checkout_url_hash'], hash( 'sha256', $last_url ) );

		if ( ! $force_new && $order->needs_payment() && $reuse_snapshot_matches && $last_url !== '' && $last_at > 0 && ( $now - $last_at ) <= $reuse_window_seconds && $last_mode === (string) $config['mode'] ) {
			MMGWC_Logger::info(
				'MMG redirect reused',
				array(
					'order_id' => $order->get_id(),
					'mode' => $config['mode'],
				)
			);
			return $last_url;
		}

		$merchant_txn_id = $this->new_merchant_transaction_id( $order, $now );
		$payment_context = MMGWC_Payment_Context::prepare( $order, $config, (string) $config['merchant_id'], false );
		$amount = (string) $payment_context['amount_request'];

		$payload = array(
			'secretKey' => $config['secret_key'],
			'amount' => $amount,
			'merchantId' => $config['merchant_id'],
			'merchantName' => $config['merchant_name'],
			'merchantTransactionId' => $merchant_txn_id,
			'productDescription' => sprintf( 'Order #%s', $order->get_order_number() ),
			'requestInitiationTime' => (string) $now,
		);

		$json = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
		if ( function_exists( 'mb_convert_encoding' ) ) {
			$json = mb_convert_encoding( $json, 'ISO-8859-1', 'UTF-8' );
		}

		$cipher = MMGWC_Crypto::encrypt_oaep_sha256( $json, $config['public_key'] );
		$token = MMGWC_Crypto::base64url_encode( $cipher );

		$checkout_url = $config['checkout_url'];
		$checkout_url = add_query_arg(
			array(
				'token' => $token,
				'merchantId' => $config['merchant_id'],
				'X-Client-ID' => $config['client_id'],
			),
			$checkout_url
		);

		$session = array_merge(
			array(
				'version' => 1,
				'order_id' => (int) $order->get_id(),
				'merchant_transaction_id' => $merchant_txn_id,
				'created_at' => $now,
				'hosted_config_fingerprint' => self::hosted_config_fingerprint( $config ),
				'checkout_url_hash' => hash( 'sha256', $checkout_url ),
			),
			(array) $payment_context['snapshot']
		);
		$reservation = $this->reserve_hosted_session_context( $session );

		// Commit the new current session only after its payload and encrypted URL
		// have been created. Earlier session reservations remain independently valid.
		$order->update_meta_data( MMGWC_META_MERCHANT_TXN_ID, $merchant_txn_id );
		$order->update_meta_data( '_mmg_initiated_at', $now );
		$order->update_meta_data( '_mmgwc_last_checkout_url', $checkout_url );
		$order->update_meta_data( '_mmgwc_last_checkout_url_at', $now );
		$order->update_meta_data( '_mmgwc_last_checkout_url_mode', (string) $config['mode'] );
		try {
			$order->save();
		} catch ( Throwable $exception ) {
			$fresh_order = MMGWC_Payment_Context::fresh_order( (int) $order->get_id() );
			$commit_confirmed = $fresh_order instanceof WC_Order
				&& hash_equals( $merchant_txn_id, trim( (string) $fresh_order->get_meta( MMGWC_META_MERCHANT_TXN_ID ) ) )
				&& hash_equals( $checkout_url, (string) $fresh_order->get_meta( '_mmgwc_last_checkout_url' ) )
				&& (int) $fresh_order->get_meta( '_mmgwc_last_checkout_url_at' ) === $now;
			if ( $commit_confirmed ) {
				MMGWC_Logger::warning( 'MMG checkout session save hook failed after the session was committed', array( 'order_id' => (int) $order->get_id() ) );
				$order = $fresh_order;
			} elseif ( $fresh_order instanceof WC_Order ) {
				MMGWC_Atomic_Option::delete_if_owned( $reservation['key'], $reservation['value'] );
				throw $exception;
			} else {
				throw new RuntimeException( 'The MMG payment-link save outcome is uncertain. Do not generate another link until the order can be checked.', 0, $exception );
			}
		}

		MMGWC_Logger::debug(
			'MMG redirect built',
			array(
				'order_id' => $order->get_id(),
				'merchant_transaction_id' => (string) $order->get_meta( MMGWC_META_MERCHANT_TXN_ID ),
				'checkout_url' => $checkout_url,
				'mode' => $config['mode'],
			)
		);

		return $checkout_url;
	}

	private function map_result_code( string $code ): array {
		$code = trim( $code );
		switch ( $code ) {
			case '0':
				return array( 'type' => 'success', 'label' => 'Payment successful' );
			case '1':
				return array( 'type' => 'failed', 'label' => 'Agent not registered' );
			case '2':
				return array( 'type' => 'failed', 'label' => 'Payment failed' );
			case '3':
				return array( 'type' => 'error', 'label' => 'Invalid secret key' );
			case '4':
				return array( 'type' => 'error', 'label' => 'Merchant ID mismatch' );
			case '5':
				return array( 'type' => 'error', 'label' => 'Token decryption failed' );
			case '6':
				return array( 'type' => 'cancelled', 'label' => 'Transaction cancelled' );
			case '7':
				return array( 'type' => 'timeout', 'label' => 'Request timed out' );
			default:
				return array( 'type' => 'failed', 'label' => 'Payment not completed' );
		}
	}

	private function add_customer_notice( string $message, string $type = 'error' ): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			wc_add_notice( $message, $type );
		}
	}

	public function decrypt_mmg_response( string $token ): array {
		$cipher = MMGWC_Crypto::base64url_decode( $token );

		$active_mode = $this->get_mode();
		$modes_to_try = array( $active_mode, $active_mode === 'live' ? 'sandbox' : 'live' );
		$plain = null;
		$succeeded_mode = '';
		foreach ( $modes_to_try as $mode ) {
			$config = $this->get_config_for_mode( $mode );
			if ( empty( $config['private_key'] ) ) {
				continue;
			}
			try {
				$plain = MMGWC_Crypto::decrypt_oaep_sha256( $cipher, $config['private_key'] );
				$succeeded_mode = $mode;
				break;
			} catch ( Throwable $e ) {
				MMGWC_Logger::debug( 'MMG decrypt failed for mode', array( 'mode' => $mode ) );
			}
		}

		if ( ! is_string( $plain ) ) {
			throw new RuntimeException( 'Unable to decrypt token' );
		}

		// Surface a mode mismatch so admins notice if a wrong-env credential was in use.
		if ( $succeeded_mode !== $active_mode ) {
			MMGWC_Logger::warning( 'MMG callback decrypted with non-active mode', array(
				'active_mode'    => $active_mode,
				'succeeded_mode' => $succeeded_mode,
			) );
		}

		if ( function_exists( 'mb_convert_encoding' ) ) {
			$plain = mb_convert_encoding( $plain, 'UTF-8', 'ISO-8859-1' );
		}

		$data = json_decode( $plain, true );
		if ( ! is_array( $data ) ) {
			throw new RuntimeException( 'MMG response is not JSON' );
		}
		// Internal evidence used by the verifier. Override any provider-supplied
		// value with the credential mode that actually decrypted the token.
		$data['_mmgwc_decrypted_mode'] = $succeeded_mode;
		return $data;
	}

	private function clear_checkout_session_meta( WC_Order $order, bool $preserve_verification_snapshot = false ): void {
		$order->delete_meta_data( '_mmgwc_last_checkout_url' );
		$order->delete_meta_data( '_mmgwc_last_checkout_url_at' );
		$order->delete_meta_data( '_mmgwc_last_checkout_url_mode' );
		$order->delete_meta_data( '_mmg_initiated_at' );
		if ( ! $preserve_verification_snapshot ) {
			$order->delete_meta_data( MMGWC_META_MERCHANT_TXN_ID );
			$order->delete_meta_data( MMGWC_META_EXPECTED_AMOUNT );
			$order->delete_meta_data( MMGWC_META_EXPECTED_CURRENCY );
			$order->delete_meta_data( MMGWC_META_EXPECTED_MERCHANT_ID );
			$order->delete_meta_data( MMGWC_META_EXPECTED_ORDER_TOTAL );
			$order->delete_meta_data( MMGWC_META_EXPECTED_ORDER_CURRENCY );
		}
		$order->save();
	}

	private static function hosted_session_key( string $merchant_transaction_id ): string {
		return self::HOSTED_SESSION_PREFIX . hash( 'sha256', $merchant_transaction_id );
	}

	private static function is_valid_hosted_session_context( array $session, string $expected_transaction_id = '' ): bool {
		if ( (int) ( $session['version'] ?? 0 ) !== 1 || (int) ( $session['order_id'] ?? 0 ) <= 0 ) {
			return false;
		}
		$stored_id = isset( $session['merchant_transaction_id'] ) && is_string( $session['merchant_transaction_id'] )
			? trim( $session['merchant_transaction_id'] )
			: '';
		if ( $stored_id === '' || strlen( $stored_id ) > 191 || ( $expected_transaction_id !== '' && ! hash_equals( $stored_id, $expected_transaction_id ) ) ) {
			return false;
		}
		if ( ! in_array( (string) ( $session['mode'] ?? '' ), array( 'sandbox', 'live' ), true ) ) {
			return false;
		}
		foreach ( array( 'expected_amount', 'expected_currency', 'expected_merchant_id', 'expected_order_total', 'expected_order_currency' ) as $key ) {
			if ( ! isset( $session[ $key ] ) || ! is_scalar( $session[ $key ] ) || trim( (string) $session[ $key ] ) === '' ) {
				return false;
			}
		}
		return true;
	}

	private function reserve_hosted_session_context( array $session ): array {
		$merchant_transaction_id = isset( $session['merchant_transaction_id'] ) && is_string( $session['merchant_transaction_id'] )
			? trim( $session['merchant_transaction_id'] )
			: '';
		$value = wp_json_encode( $session, JSON_UNESCAPED_SLASHES );
		if ( ! self::is_valid_hosted_session_context( $session, $merchant_transaction_id ) || ! is_string( $value ) || strlen( $value ) > 4096 ) {
			throw new RuntimeException( 'The MMG checkout session context could not be created.' );
		}
		$key = self::hosted_session_key( $merchant_transaction_id );
		if ( ! MMGWC_Atomic_Option::reserve( $key, $value ) ) {
			throw new RuntimeException( 'The MMG checkout session identifier is already in use.' );
		}
		return array( 'key' => $key, 'value' => $value );
	}

	private static function hosted_session_context( string $merchant_transaction_id ): ?array {
		$merchant_transaction_id = trim( $merchant_transaction_id );
		if ( $merchant_transaction_id === '' || strlen( $merchant_transaction_id ) > 191 ) {
			return null;
		}
		$value = MMGWC_Atomic_Option::reserved_value( self::hosted_session_key( $merchant_transaction_id ) );
		if ( ! is_string( $value ) || $value === '' || strlen( $value ) > 4096 ) {
			return null;
		}
		$session = json_decode( $value, true );
		if ( ! is_array( $session ) || ! self::is_valid_hosted_session_context( $session, $merchant_transaction_id ) ) {
			return null;
		}
		return $session;
	}

	private static function response_merchant_transaction_id( array $response ): string {
		$value = $response['merchantTransactionId'] ?? $response['MerchantTransactionId'] ?? $response['merchantTransactionID'] ?? $response['MerchantTransactionID'] ?? '';
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	public static function init_background_callbacks(): void {
		// Scheduled checks and status polls complete orders without building the gateways.
		add_filter( 'woocommerce_payment_complete_order_status', array( __CLASS__, 'filter_payment_complete_order_status' ), 10, 3 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'admin_display_mmg_meta' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'frontend_display_mmg_meta' ) );
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'email_display_mmg_meta' ), 10, 4 );
		add_filter( 'woocommerce_cancel_unpaid_order', array( __CLASS__, 'keep_order_with_open_callback' ), 20, 2 );
		add_action( self::HOSTED_CALLBACK_HOOK, array( __CLASS__, 'process_queued_callback' ), 10, 1 );
		if ( (string) get_option( self::HOSTED_CALLBACK_QUEUE_MARKER, 'no' ) === 'yes' ) {
			add_action( 'init', array( __CLASS__, 'recover_in_background' ), 1 );
		}
	}

	/**
	 * Scheduled jobs normally do this work. Recovery only replaces lost ones, so
	 * shoppers' page views do not pay for it.
	 */
	public static function recover_in_background(): void {
		if ( MMGWC_Payment_Context::should_recover( 'callbacks' ) ) {
			self::recover_queued_callbacks();
		}
	}

	/**
	 * Remove old checkout session records. MMG cannot return to a checkout this
	 * old, and a busy store would otherwise collect them for ever.
	 */
	public static function delete_old_checkout_sessions(): void {
		$offset = 0;
		for ( $page = 0; $page < 20; $page++ ) {
			$keys = MMGWC_Atomic_Option::keys_with_prefix( self::HOSTED_SESSION_PREFIX, 100, $offset );
			if ( empty( $keys ) ) {
				return;
			}
			foreach ( $keys as $key ) {
				$value = MMGWC_Atomic_Option::reserved_value( $key );
				if ( ! is_string( $value ) ) {
					continue;
				}
				$session = json_decode( $value, true );
				if ( ! is_array( $session ) ) {
					// A damaged record matches no payment. Remove it so it cannot stop the clean-up.
					MMGWC_Atomic_Option::delete_if_owned( $key, $value );
					continue;
				}
				$age = time() - (int) ( $session['created_at'] ?? 0 );
				if ( $age < 90 * DAY_IN_SECONDS ) {
					// Records are in creation order, so the rest are newer.
					return;
				}
				$order = wc_get_order( (int) ( $session['order_id'] ?? 0 ) );
				if ( $age < 180 * DAY_IN_SECONDS && $order instanceof WC_Order && $order->needs_payment() ) {
					$offset++;
					continue;
				}
				MMGWC_Atomic_Option::delete_if_owned( $key, $value );
			}
		}
	}

	/**
	 * Add an order note unless the same note is already the last one of its kind.
	 * Reloading MMG's return address must not fill the order with copies.
	 */
	private static function add_note_once( WC_Order $order, string $note ): void {
		$fingerprint = md5( $note );
		if ( (string) $order->get_meta( '_mmgwc_last_callback_note' ) === $fingerprint ) {
			return;
		}
		$order->update_meta_data( '_mmgwc_last_callback_note', $fingerprint );
		$order->save();
		$order->add_order_note( $note );
	}

	/**
	 * WooCommerce cancels a pending order as unpaid. On hold keeps it and emails the store.
	 */
	private static function hold_for_review( WC_Order $order ): void {
		if ( $order->needs_payment() && $order->get_payment_method() === 'mmg_checkout' ) {
			$order->update_status( 'on-hold', 'MMG reported a payment that the store must check.' );
		}
	}

	/**
	 * Where a customer can try again after a payment that did not complete.
	 */
	private function retry_url( WC_Order $order ): string {
		if ( $order->needs_payment() ) {
			return $order->get_checkout_payment_url();
		}
		$cart = function_exists( 'WC' ) && isset( WC()->cart ) ? WC()->cart : null;
		return is_object( $cart ) && ! $cart->is_empty() ? wc_get_checkout_url() : $this->get_return_url( $order );
	}

	public static function recover_queued_callbacks(): void {
		$limit = 50;
		$cursor = max( 0, (int) get_option( self::HOSTED_CALLBACK_RECOVERY_CURSOR, 0 ) );
		$keys = MMGWC_Atomic_Option::keys_with_prefix( self::HOSTED_CALLBACK_PREFIX, $limit, $cursor );
		if ( ! is_array( $keys ) ) {
			return;
		}
		if ( empty( $keys ) && $cursor > 0 ) {
			$cursor = 0;
			$keys = MMGWC_Atomic_Option::keys_with_prefix( self::HOSTED_CALLBACK_PREFIX, $limit, 0 );
			if ( ! is_array( $keys ) ) {
				return;
			}
		}
		foreach ( $keys as $key ) {
			$delay = 5;
			$value = MMGWC_Atomic_Option::reserved_value( $key );
			$data = is_string( $value ) ? json_decode( $value, true ) : null;
			if ( is_array( $data ) && isset( $data['next_attempt_at'] ) ) {
				$delay = max( 5, (int) $data['next_attempt_at'] - time() );
			}
			self::schedule_queued_callback( $key, $delay );
		}
		$next_cursor = count( $keys ) < $limit ? 0 : $cursor + count( $keys );
		update_option( self::HOSTED_CALLBACK_RECOVERY_CURSOR, $next_cursor, false );
		// The marker is intentionally persistent after first use. Clearing it can
		// race with a concurrent enqueue between its marker write and reservation.
	}

	private static function schedule_queued_callback( string $key, int $delay = 10 ): void {
		if ( preg_match( '/^' . preg_quote( self::HOSTED_CALLBACK_PREFIX, '/' ) . '[a-f0-9]{64}$/', $key ) !== 1 ) {
			return;
		}
		$args = array( $key );
		if ( ! wp_next_scheduled( self::HOSTED_CALLBACK_HOOK, $args ) ) {
			wp_schedule_single_event( time() + max( 5, $delay ), self::HOSTED_CALLBACK_HOOK, $args );
		}
	}

	private static function hosted_callback_retry_delay( int $attempts ): int {
		$delays = array( 30, 60, 120, 300, 600, 1800, 3600, 7200 );
		$index = max( 0, min( count( $delays ) - 1, $attempts - 1 ) );
		return $delays[ $index ];
	}

	private static function maybe_clear_hosted_callback_marker(): void {
		// Kept for call-site clarity. The recovery marker remains until uninstall.
	}

	private static function retain_hosted_callback_for_retry( string $key, string $value, array $data, string $reason ): array {
		// Waiting for an order another request is working on is not a failure. Only
		// real failures count towards moving a callback to manual review; waits are
		// bounded by the callback's age instead.
		$waiting = in_array( $reason, array( 'order_lock_busy', 'order_lock_lost' ), true );
		$counter = $waiting ? 'deferrals' : 'processing_failures';
		$count = max( 0, (int) ( $data[ $counter ] ?? 0 ) ) + 1;
		$delay = $waiting ? min( 300, self::hosted_callback_retry_delay( $count ) ) : self::hosted_callback_retry_delay( $count );
		$data[ $counter ] = $count;
		$failures = max( 0, (int) ( $data['processing_failures'] ?? 0 ) );
		$data['last_error'] = sanitize_key( $reason );
		$data['next_attempt_at'] = time() + $delay;
		$next_value = wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
		$owned_value = $value;
		$retained = false;
		if ( is_string( $next_value ) && strlen( $next_value ) <= 8192 && MMGWC_Atomic_Option::replace_reserved_value( $key, $value, $next_value ) ) {
			$owned_value = $next_value;
			$retained = true;
		} else {
			$current_value = MMGWC_Atomic_Option::reserved_value( $key );
			if ( is_string( $current_value ) ) {
				$owned_value = $current_value;
				$retained = true;
			}
		}
		if ( $retained ) {
			self::schedule_queued_callback( $key, $delay );
		}
		return array(
			'retained' => $retained,
			'failures' => $failures,
			'delay' => $delay,
			'owned_value' => $owned_value,
			'queued_at' => max( 1, (int) ( $data['queued_at'] ?? time() ) ),
		);
	}

	private static function retain_hosted_callback_with_limit( string $key, string $value, array $data, string $reason ): array {
		$retry = self::retain_hosted_callback_for_retry( $key, $value, $data, $reason );
		$exhausted = (int) $retry['failures'] >= self::HOSTED_CALLBACK_MAX_PROCESSING_FAILURES
			|| ( time() - (int) $retry['queued_at'] ) >= self::HOSTED_CALLBACK_MAX_AGE;
		if ( $exhausted && self::mark_hosted_callback_processing_review( (int) ( $data['order_id'] ?? 0 ), is_array( $data['response'] ?? null ) ? $data['response'] : array() ) ) {
			MMGWC_Atomic_Option::delete_if_owned( $key, (string) $retry['owned_value'] );
			self::maybe_clear_hosted_callback_marker();
			$retry['retained'] = false;
			$retry['reviewed'] = true;
		} elseif ( $exhausted && MMGWC_Initiated_Payments::order_is_gone( (int) ( $data['order_id'] ?? 0 ) ) ) {
			$response = is_array( $data['response'] ?? null ) ? $data['response'] : array();
			if ( (string) ( $response['resultCode'] ?? '' ) === '0' && ( $response['_mmgwc_decrypted_mode'] ?? '' ) === 'live' ) {
				$list = get_option( 'mmgwc_payments_without_order', array() );
				$list = is_array( $list ) ? $list : array();
				$list[] = array( 'order_id' => (int) $data['order_id'], 'transaction_id' => (string) ( $response['transactionId'] ?? '' ), 'at' => (int) $retry['queued_at'] );
				update_option( 'mmgwc_payments_without_order', array_slice( $list, -20 ), false );
				MMGWC_Logger::error( 'MMG reported a payment for an order that was deleted', end( $list ) );
			}
			MMGWC_Atomic_Option::delete_if_owned( $key, (string) $retry['owned_value'] );
			wp_clear_scheduled_hook( self::HOSTED_CALLBACK_HOOK, array( $key ) );
			$retry['retained'] = false;
		}
		return $retry;
	}

	private static function mark_hosted_callback_processing_review( int $order_id, array $response = array() ): bool {
		if ( $order_id <= 0 || ! MMGWC_Payment_Verifier::acquire_order_lock( $order_id ) ) {
			return false;
		}
		try {
			$order = MMGWC_Payment_Context::fresh_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				return false;
			}
			$callback_transaction_id = isset( $response['transactionId'] ) && is_scalar( $response['transactionId'] ) ? trim( (string) $response['transactionId'] ) : '';
			$processed_transaction_id = trim( (string) $order->get_meta( MMGWC_META_PROCESSED_TXN_ID ) );
			if ( $order->is_paid() && $callback_transaction_id !== '' && $processed_transaction_id !== '' && hash_equals( $processed_transaction_id, $callback_transaction_id ) ) {
				return true;
			}
			if ( $order->is_paid() || in_array( (string) $order->get_status(), array( 'refunded', 'trash' ), true ) ) {
				$order->add_order_note( 'A durable MMG callback could not finish processing after the order was already paid or closed. Review the merchant records for a possible additional payment.' );
				return true;
			}
			if ( $order->get_payment_method() !== 'mmg_checkout' ) {
				$order->update_meta_data( MMGWC_META_VERIFICATION_STATUS, 'review:payment_method_changed' );
				$order->save();
				$order->add_order_note( 'A durable MMG payment callback was received after the order payment method changed. Review the transaction in the merchant records.' );
				return true;
			}
			$order->update_meta_data( MMGWC_META_VERIFICATION_STATUS, 'review:callback_processing_failed' );
			$order->save();
			$order->add_order_note( 'The durable MMG payment callback could not be processed after bounded retries. Review the merchant records. Do not ask the customer to pay again.' );
			if ( (string) ( $response['resultCode'] ?? '' ) === '0' ) {
				self::hold_for_review( $order );
			}
			return true;
		} catch ( Throwable $exception ) {
			return false;
		} finally {
			MMGWC_Payment_Verifier::release_order_lock( $order_id );
		}
	}

	/**
	 * Store MMG's response for a background check.
	 *
	 * @return string|false The queue key, or false when it could not be stored.
	 */
	private function queue_hosted_callback( int $order_id, array $response, int $delay = 10 ) {
		$record = MMGWC_Payment_Verifier::callback_record( $response );
		$mode = isset( $response['_mmgwc_decrypted_mode'] ) && is_scalar( $response['_mmgwc_decrypted_mode'] )
			? trim( (string) $response['_mmgwc_decrypted_mode'] )
			: '';
		if ( $order_id <= 0 || empty( $record['merchantTransactionId'] ) || ! in_array( $mode, array( 'sandbox', 'live' ), true ) ) {
			return false;
		}
		$record['_mmgwc_decrypted_mode'] = $mode;
		$fingerprint = wp_json_encode( array( $order_id, $record ), JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $fingerprint ) ) {
			return false;
		}
		$key = self::HOSTED_CALLBACK_PREFIX . hash( 'sha256', $fingerprint );
		$value = wp_json_encode(
			array(
				'order_id' => $order_id,
				'response' => $record,
				'queued_at' => time(),
				'processing_failures' => 0,
				'deferrals' => 0,
				'last_error' => '',
				'next_attempt_at' => time() + $delay,
			),
			JSON_UNESCAPED_SLASHES
		);
		if ( ! is_string( $value ) || strlen( $value ) > 8192 ) {
			return false;
		}
		// Write the recovery marker before the durable record. A crash can leave a
		// harmless marker, but it must never leave an undiscoverable callback.
		update_option( self::HOSTED_CALLBACK_QUEUE_MARKER, 'yes', false );
		if ( (string) get_option( self::HOSTED_CALLBACK_QUEUE_MARKER, 'no' ) !== 'yes' ) {
			return false;
		}
		$reserved = MMGWC_Atomic_Option::reserve( $key, $value );
		if ( ! $reserved && MMGWC_Atomic_Option::reserved_value( $key ) === null ) {
			return false;
		}
		self::schedule_queued_callback( $key, $delay );
		return $key;
	}

	/**
	 * Retain a decrypted callback when its immutable session is valid but the
	 * WooCommerce order cannot be loaded during the browser request.
	 */
	public function queue_unresolved_mmg_response( array $response ): bool {
		$merchant_transaction_id = self::response_merchant_transaction_id( $response );
		$session = self::hosted_session_context( $merchant_transaction_id );
		return is_array( $session ) && (int) ( $session['order_id'] ?? 0 ) > 0
			? (bool) $this->queue_hosted_callback( (int) $session['order_id'], $response )
			: false;
	}

	public static function process_queued_callback( $key ): void {
		$key = is_string( $key ) ? trim( $key ) : '';
		if ( preg_match( '/^' . preg_quote( self::HOSTED_CALLBACK_PREFIX, '/' ) . '[a-f0-9]{64}$/', $key ) !== 1 ) {
			return;
		}

		$processing_key = self::HOSTED_CALLBACK_PROCESSING_PREFIX . hash( 'sha256', $key );
		$processing_owner = MMGWC_Atomic_Option::acquire_lock( $processing_key, self::HOSTED_CALLBACK_PROCESSING_LOCK_TTL );
		if ( $processing_owner === '' ) {
			self::schedule_queued_callback( $key, 30 );
			return;
		}

		try {
			$value = MMGWC_Atomic_Option::reserved_value( $key );
			$data = is_string( $value ) ? json_decode( $value, true ) : null;
			if ( ! is_string( $value ) || ! is_array( $data ) || ! is_array( $data['response'] ?? null ) || (int) ( $data['order_id'] ?? 0 ) <= 0 ) {
				if ( is_string( $value ) ) {
					MMGWC_Atomic_Option::delete_if_owned( $key, $value );
				}
				self::maybe_clear_hosted_callback_marker();
				return;
			}

			$order = MMGWC_Payment_Context::fresh_order( (int) $data['order_id'] );
			if ( ! $order instanceof WC_Order ) {
				$retry = self::retain_hosted_callback_with_limit( $key, $value, $data, 'order_load_failed' );
				MMGWC_Logger::warning(
					! empty( $retry['reviewed'] ) ? 'Queued MMG callback order load failed; callback moved to review' : 'Queued MMG callback order load failed; callback retry recorded',
					array( 'order_id' => (int) $data['order_id'], 'retained' => ! empty( $retry['retained'] ) )
				);
				return;
			}

			$processing_state = null;
			$gateway = new self();
			$gateway->handle_mmg_response_for_order( $order, $data['response'], $processing_state, array( 'from_queue' => true ) );
			$renewed_processing_owner = MMGWC_Atomic_Option::renew_lock( $processing_key, $processing_owner );
			if ( $renewed_processing_owner === '' ) {
				return;
			}
			$processing_owner = $renewed_processing_owner;

			if ( is_array( $processing_state ) && ! empty( $processing_state['retry'] ) ) {
				$reason = sanitize_key( (string) ( $processing_state['reason'] ?? 'deferred' ) );
				self::retain_hosted_callback_with_limit( $key, $value, $data, $reason );
				return;
			}

			MMGWC_Atomic_Option::delete_if_owned( $key, $value );
			self::maybe_clear_hosted_callback_marker();
		} catch ( Throwable $exception ) {
			$order_id = (int) ( $data['order_id'] ?? 0 );
			$renewed_processing_owner = MMGWC_Atomic_Option::renew_lock( $processing_key, $processing_owner );
			if ( $renewed_processing_owner !== '' ) {
				$processing_owner = $renewed_processing_owner;
			}
			if ( $renewed_processing_owner !== '' && isset( $value, $data ) && is_string( $value ) && is_array( $data ) ) {
				self::retain_hosted_callback_with_limit( $key, $value, $data, 'processing_exception' );
			}
			MMGWC_Logger::error( 'Queued MMG callback processing failed', array( 'order_id' => $order_id, 'reason' => $exception->getMessage() ) );
		} finally {
			MMGWC_Atomic_Option::release_lock( $processing_key, $processing_owner );
		}
	}

	public function resolve_order_from_mmg_response( array $response ) {
		$merchant_txn_id = self::response_merchant_transaction_id( $response );
		if ( $merchant_txn_id === '' || strlen( $merchant_txn_id ) > 191 ) {
			return null;
		}
		$session = self::hosted_session_context( $merchant_txn_id );
		if ( ! is_array( $session ) ) {
			$decrypted_mode = isset( $response['_mmgwc_decrypted_mode'] ) && is_scalar( $response['_mmgwc_decrypted_mode'] )
				? trim( (string) $response['_mmgwc_decrypted_mode'] )
				: '';
			if ( ! in_array( $decrypted_mode, array( 'sandbox', 'live' ), true ) ) {
				return null;
			}
			// Preserve a checkout page created immediately before this version was
			// installed. The fallback still requires one exact current-meta match and
			// converts that legacy snapshot into the new immutable reservation.
			$orders = wc_get_orders(
				array(
					'limit' => 2,
					'return' => 'objects',
					'payment_method' => 'mmg_checkout',
					'meta_key' => MMGWC_META_MERCHANT_TXN_ID,
					'meta_value' => $merchant_txn_id,
				)
			);
			if ( ! is_array( $orders ) || count( $orders ) !== 1 || ! $orders[0] instanceof WC_Order ) {
				return null;
			}
			$legacy_order = $orders[0];
			$session = MMGWC_Payment_Context::legacy_hosted_snapshot( $legacy_order, $merchant_txn_id );
			if ( ! is_array( $session ) ) {
				return null;
			}
			$legacy_mode = (string) $session['mode'];
			$config = $this->get_config_for_mode( $legacy_mode );
			$config_merchant_id = isset( $config['merchant_id'] ) && is_scalar( $config['merchant_id'] ) ? trim( (string) $config['merchant_id'] ) : '';
			if (
				! hash_equals( $legacy_mode, $decrypted_mode )
				|| $config_merchant_id === ''
				|| ! hash_equals( (string) $session['expected_merchant_id'], $config_merchant_id )
			) {
				return null;
			}
			try {
				$this->reserve_hosted_session_context( $session );
			} catch ( Throwable $exception ) {
				// A concurrent callback may have created the same immutable context.
			}
			$session = self::hosted_session_context( $merchant_txn_id );
			if ( ! is_array( $session ) ) {
				return null;
			}
		}

		// The exact transaction ID hashes to an immutable reservation that contains
		// its order ID and payment snapshot. No order ID is parsed from callback text.
		$order = wc_get_order( (int) $session['order_id'] );
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		return $order;
	}

	private function record_hosted_settlement_after_method_change( WC_Order $order, array $verification, string $fallback_transaction_id ): string {
		$transaction_id = isset( $verification['transaction_id'] ) && is_scalar( $verification['transaction_id'] )
			? trim( (string) $verification['transaction_id'] )
			: trim( $fallback_transaction_id );
		if ( preg_match( '/^\d{1,64}$/', $transaction_id ) === 1 ) {
			$order->update_meta_data( MMGWC_META_REVIEW_TXN_ID, $transaction_id );
		}
		$order->update_meta_data( MMGWC_META_VERIFICATION_STATUS, 'verified:payment_method_changed_review' );
		$order->save();
		$order->add_order_note( 'MMG settlement was authenticated after the order payment method changed. Transaction ID: ' . $transaction_id . '. The current payment method and order status were preserved for manual review.' );
		$this->add_customer_notice( 'MMG confirmed payment after the order payment method changed. Please do not pay again. The store will review it.', 'notice' );
		return $this->get_return_url( $order );
	}

	/** An order whose callback is still queued is not unpaid. */
	public static function keep_order_with_open_callback( $cancel, $order ) {
		if ( ! $cancel || ! $order instanceof WC_Order || (string) get_option( self::HOSTED_CALLBACK_QUEUE_MARKER, 'no' ) !== 'yes' ) {
			return $cancel;
		}
		foreach ( (array) MMGWC_Atomic_Option::keys_with_prefix( self::HOSTED_CALLBACK_PREFIX, 100 ) as $key ) {
			$data = json_decode( (string) MMGWC_Atomic_Option::reserved_value( $key ), true );
			if ( is_array( $data ) && (int) ( $data['order_id'] ?? 0 ) === (int) $order->get_id() ) {
				return false;
			}
		}
		return $cancel;
	}

	/**
	 * Handle MMG's response. A successful one is stored first, so the background check
	 * finishes the payment when this request is cut off.
	 */
	public function handle_mmg_response_for_order( WC_Order $order, array $response, &$processing_state = null, array $processing_context = array() ): string {
		$result = MMGWC_Payment_Verifier::callback_value( $response, array( 'resultCode', 'ResultCode', 'transactionStatus', 'transactionStatusCode' ) );
		$key = empty( $processing_context['from_queue'] ) && ! $order->is_paid() && $this->map_result_code( $result )['type'] === 'success'
			? $this->queue_hosted_callback( (int) $order->get_id(), $response, 120 )
			: false;
		$url = $this->process_mmg_response( $order, $response, $processing_state, $processing_context );
		if ( is_string( $key ) && empty( $processing_state['retry'] ) ) {
			$value = MMGWC_Atomic_Option::reserved_value( $key );
			if ( is_string( $value ) ) {
				MMGWC_Atomic_Option::delete_if_owned( $key, $value );
			}
			wp_clear_scheduled_hook( self::HOSTED_CALLBACK_HOOK, array( $key ) );
		}
		return $url;
	}

	private function process_mmg_response( WC_Order $order, array $response, &$processing_state = null, array $processing_context = array() ): string {
		$processing_state = array( 'retry' => false, 'reason' => '' );
		$from_queue = ! empty( $processing_context['from_queue'] );
		$order_id = (int) $order->get_id();
		// Read the response the same way the verifier does, so both see the same values.
		$txn_id = MMGWC_Payment_Verifier::callback_value( $response, array( 'transactionId', 'TransactionId', 'transactionReference', 'transactionReceipt', 'executionId' ) );
		$result_code = MMGWC_Payment_Verifier::callback_value( $response, array( 'resultCode', 'ResultCode', 'transactionStatus', 'transactionStatusCode' ) );
		$result_message = MMGWC_Payment_Verifier::callback_value( $response, array( 'resultMessage', 'ResultMessage', 'message' ) );
		$mapping = $this->map_result_code( $result_code );
		$label = $mapping['label'];
		$type = $mapping['type'];
		$rm_text = $result_message;

		if ( ! MMGWC_Payment_Verifier::acquire_order_lock( $order_id ) ) {
			$queued = $from_queue || (bool) $this->queue_hosted_callback( $order_id, $response );
			$processing_state = array( 'retry' => $queued, 'reason' => 'order_lock_busy' );
			MMGWC_Logger::info( 'MMG callback handling deferred', array( 'order_id' => $order_id, 'queued' => $queued ) );
			$this->add_customer_notice(
				$queued
					? 'Your MMG payment response was received and is being checked. Please do not pay again.'
					: 'Your MMG payment response needs store review. Please do not pay again.',
				'notice'
			);
			$fresh_order = MMGWC_Payment_Context::fresh_order( $order_id );
			return $fresh_order instanceof WC_Order && $fresh_order->is_paid()
				? $this->get_return_url( $fresh_order )
				: $this->get_return_url( $order );
		}

		try {
			$locked_order = MMGWC_Payment_Context::fresh_order( $order_id );
			if ( ! $locked_order instanceof WC_Order ) {
				$queued = $from_queue || (bool) $this->queue_hosted_callback( $order_id, $response );
				$processing_state = array( 'retry' => $queued, 'reason' => 'order_refresh_failed' );
				$this->add_customer_notice( 'Your MMG payment response is being checked. Please do not pay again.', 'notice' );
				return $this->get_return_url( $order );
			}
			$order = $locked_order;
			$payment_method_changed = $order->get_payment_method() !== 'mmg_checkout';

			$response_merchant_transaction_id = self::response_merchant_transaction_id( $response );
			$session = self::hosted_session_context( $response_merchant_transaction_id );
			$stored_merchant_transaction_id = is_array( $session ) ? (string) $session['merchant_transaction_id'] : '';
			$decrypted_mode = isset( $response['_mmgwc_decrypted_mode'] ) && is_scalar( $response['_mmgwc_decrypted_mode'] ) ? trim( (string) $response['_mmgwc_decrypted_mode'] ) : '';
			$order_mode = is_array( $session ) ? (string) $session['mode'] : '';
			if ( $stored_merchant_transaction_id === '' || $response_merchant_transaction_id === '' || ! hash_equals( $stored_merchant_transaction_id, $response_merchant_transaction_id ) || $decrypted_mode !== $order_mode ) {
				if ( ! $order->is_paid() ) {
					$order->update_meta_data( MMGWC_META_VERIFICATION_STATUS, 'failed:callback_correlation' );
					$order->save();
				}
				self::add_note_once( $order, 'MMG callback was rejected because its order correlation or credential mode did not match.' );
				$this->add_customer_notice( 'The MMG response could not be verified. Please contact the store before trying again.', 'error' );
				return $order->is_paid() || in_array( (string) $order->get_status(), array( 'refunded', 'trash' ), true )
					? $this->get_return_url( $order )
					: $order->get_checkout_payment_url();
			}
			$current_merchant_transaction_id = trim( (string) $order->get_meta( MMGWC_META_MERCHANT_TXN_ID ) );
			$is_current_session = $current_merchant_transaction_id !== '' && hash_equals( $current_merchant_transaction_id, $response_merchant_transaction_id );
			// A late failure, timeout or cancellation must never downgrade an order
			// that another verified callback or trusted workflow already paid.
			$paid_then_held = $order->get_status() === 'on-hold' && MMGWC_Payment_Verifier::was_paid_before( $order );
			$held_for_review = $order->get_status() === 'on-hold' && preg_match( '/^(failed|review):/', (string) $order->get_meta( MMGWC_META_VERIFICATION_STATUS ) ) === 1;
			if ( ( $order->is_paid() || $paid_then_held || $held_for_review || in_array( (string) $order->get_status(), array( 'refunded', 'trash', 'cancelled' ), true ) ) && $type !== 'success' ) {
				self::add_note_once( $order, 'A late MMG ' . sanitize_key( $type ) . ' callback was ignored because the order was already paid, closed or under review.' );
				return $this->get_return_url( $order );
			}

			if ( ! $is_current_session && $type !== 'success' ) {
				self::add_note_once( $order, 'A non-success callback from an earlier MMG checkout session was recorded without changing the current payment session.' );
				$this->add_customer_notice( 'That MMG attempt did not complete. Return to checkout to use the latest payment session.', 'notice' );
				return $order->get_checkout_payment_url();
			}

			// The customer reloaded the return page of a payment that is already recorded.
			$processed_transaction_id = trim( (string) $order->get_meta( MMGWC_META_PROCESSED_TXN_ID ) );
			$already_recorded = $order->is_paid() || $paid_then_held || $order->get_status() === 'refunded';
			if ( $type === 'success' && $txn_id !== '' && hash_equals( $processed_transaction_id, $txn_id ) && $already_recorded ) {
				return $this->get_return_url( $order );
			}

			// The same for a payment that is already waiting for the store's review.
			if ( $type === 'success' && $txn_id !== '' && hash_equals( trim( (string) $order->get_meta( MMGWC_META_REVIEW_TXN_ID ) ), $txn_id ) ) {
				$this->add_customer_notice( 'The store is reviewing this MMG payment. Please do not pay again.', 'notice' );
				return $this->get_return_url( $order );
			}

			if ( $type === 'success' && MMGWC_Payment_Context::is_test_payment_on_live_store( $order, $order_mode ) ) {
				$order->update_meta_data( MMGWC_META_VERIFICATION_STATUS, 'review:sandbox_on_live' );
				$order->save();
				self::add_note_once( $order, 'An MMG test payment completed after the store switched to Live. No real money was received, so the order was not marked as paid.' );
				$this->add_customer_notice( 'That was a test payment, so the order is not paid. Please pay again.', 'notice' );
				return $this->retry_url( $order );
			}

			$order->update_meta_data( MMGWC_META_RESULT_CODE, $result_code );
			$order->update_meta_data( MMGWC_META_RESULT_MESSAGE, $result_message );
			$order->update_meta_data( MMGWC_META_RAW_RESPONSE, wp_json_encode( MMGWC_Payment_Verifier::callback_record( $response ) ) );
			$order->save();
			if ( $payment_method_changed && $type !== 'success' ) {
				$order->add_order_note( 'An MMG checkout attempt ended with status ' . sanitize_key( $type ) . ' after the order payment method changed. The current payment method and order status were preserved.' );
				$this->add_customer_notice( 'That MMG checkout attempt did not complete. The current order payment method was preserved.', 'notice' );
				return $this->get_return_url( $order );
			}

			if ( $type === 'success' ) {
				$config = $this->get_config_for_mode( $order_mode );
				$verification_snapshot = $session;
				$verification_snapshot['payment_method'] = 'mmg_checkout';
				$lookup_id_valid = preg_match( '/^\d{1,64}$/', $txn_id ) === 1;
				$lookup_configured = empty( MMGWC_Payment_Verifier::missing_lookup_fields( $config ) );
				$lookup_data = $lookup_id_valid && $lookup_configured
					? MMGWC_API::transaction_lookup( $config, $txn_id )
					: null;
				$lookup_decisive = is_array( $lookup_data ) && MMGWC_Payment_Verifier::hosted_lookup_is_decisive( $lookup_data );
				if ( ! MMGWC_Payment_Verifier::renew_order_lock( $order_id ) ) {
					$queued = $from_queue || (bool) $this->queue_hosted_callback( $order_id, $response );
					$processing_state = array( 'retry' => $queued, 'reason' => 'order_lock_lost' );
					$this->add_customer_notice( 'Your MMG payment response is being checked. Please do not pay again.', 'notice' );
					return $this->get_return_url( $order );
				}
				$post_lookup_order = MMGWC_Payment_Context::fresh_order( $order_id );
				if ( ! $post_lookup_order instanceof WC_Order ) {
					$queued = $from_queue || (bool) $this->queue_hosted_callback( $order_id, $response );
					$processing_state = array( 'retry' => $queued, 'reason' => 'order_refresh_failed' );
					$this->add_customer_notice( 'The order changed while MMG verification was running. The store must review the payment.', 'notice' );
					return $this->get_return_url( $order );
				}
				$order = $post_lookup_order;
				$payment_method_changed = $order->get_payment_method() !== 'mmg_checkout';
				$order->update_meta_data( MMGWC_META_LAST_VERIFIED_AT, (string) time() );
				if ( is_array( $lookup_data ) ) {
					$order->update_meta_data( '_mmg_lookup_last', wp_json_encode( MMGWC_Payment_Verifier::lookup_record( $lookup_data ) ) );
					if ( ! $lookup_decisive ) {
						MMGWC_Logger::warning( 'MMG Transaction Lookup did not report a final state; using the encrypted Checkout Response', array( 'order_id' => $order_id ) );
					}
				} elseif ( $lookup_configured ) {
					MMGWC_Logger::warning( 'MMG Transaction Lookup was unavailable; using the encrypted Checkout Response', array( 'order_id' => $order_id ) );
				}
				$order->save();

				$verification = $lookup_decisive
					? MMGWC_Payment_Verifier::verify_callback( $order, $response, $lookup_data, $config, $verification_snapshot )
					: MMGWC_Payment_Verifier::verify_hosted_callback( $order, $response, $config, $verification_snapshot );
				if ( ! empty( $verification['valid'] ) || ! empty( $verification['settlement_verified'] ) ) {
					if ( ! MMGWC_Payment_Verifier::renew_order_lock( $order_id ) ) {
						$queued = $from_queue || (bool) $this->queue_hosted_callback( $order_id, $response );
						$processing_state = array( 'retry' => $queued, 'reason' => 'order_lock_lost' );
						return $this->get_return_url( $order );
					}
					$pre_completion_order = MMGWC_Payment_Context::fresh_order( $order_id );
					if ( ! $pre_completion_order instanceof WC_Order ) {
						$queued = $from_queue || (bool) $this->queue_hosted_callback( $order_id, $response );
						$processing_state = array( 'retry' => $queued, 'reason' => 'order_refresh_failed' );
						return $this->get_return_url( $order );
					}
					$order = $pre_completion_order;
					$payment_method_changed = $order->get_payment_method() !== 'mmg_checkout';
					$verification = $lookup_decisive
						? MMGWC_Payment_Verifier::verify_callback( $order, $response, $lookup_data, $config, $verification_snapshot )
						: MMGWC_Payment_Verifier::verify_hosted_callback( $order, $response, $config, $verification_snapshot );
				}
				if ( $payment_method_changed && ( ! empty( $verification['valid'] ) || ! empty( $verification['settlement_verified'] ) ) ) {
					return $this->record_hosted_settlement_after_method_change( $order, $verification, $txn_id );
				}
				if ( ! empty( $verification['settlement_verified'] ) ) {
					$review_transaction_id = (string) $verification['transaction_id'];
					$order->update_meta_data( MMGWC_META_REVIEW_TXN_ID, $review_transaction_id );
					$order->update_meta_data( MMGWC_META_VERIFICATION_STATUS, 'verified:order_already_paid_review' );
					$order->save();
					self::add_note_once( $order, 'MMG reported an additional settled checkout transaction after the order was already paid or closed. Transaction ID: ' . $review_transaction_id . '. Review the merchant records for a possible duplicate payment.' );
					$this->add_customer_notice( 'This order was already paid or closed and MMG reported another payment. The store will review it. Please do not pay again.', 'notice' );
					return $this->get_return_url( $order );
				}
				if ( ! empty( $verification['valid'] ) ) {
					$verified_txn_id = (string) $verification['transaction_id'];
					$verification_source = isset( $verification['source'] ) && $verification['source'] === 'hosted_callback'
						? 'hosted_callback'
						: 'transaction_lookup';
					$order->update_meta_data( MMGWC_META_TXN_ID, $verified_txn_id );
					$order->update_meta_data( MMGWC_META_PROCESSED_TXN_ID, $verified_txn_id );
					$order->update_meta_data( MMGWC_META_VERIFICATION_STATUS, 'verified:' . $verification_source );
					$order->save();
					if ( ! $order->is_paid() ) {
						if ( ! MMGWC_Payment_Verifier::renew_order_lock( $order_id ) ) {
							$queued = $from_queue || (bool) $this->queue_hosted_callback( $order_id, $response );
							$processing_state = array( 'retry' => $queued, 'reason' => 'order_lock_lost' );
							return $this->get_return_url( $order );
						}
						$completion_order = MMGWC_Payment_Context::fresh_order( $order_id );
						if ( ! $completion_order instanceof WC_Order ) {
							$queued = $from_queue || (bool) $this->queue_hosted_callback( $order_id, $response );
							$processing_state = array( 'retry' => $queued, 'reason' => 'order_refresh_failed' );
							return $this->get_return_url( $order );
						}
						$completion_method_changed = $completion_order->get_payment_method() !== 'mmg_checkout';
						$completion_verification = $lookup_decisive
							? MMGWC_Payment_Verifier::verify_callback( $completion_order, $response, $lookup_data, $config, $verification_snapshot )
							: MMGWC_Payment_Verifier::verify_hosted_callback( $completion_order, $response, $config, $verification_snapshot );
						if ( $completion_method_changed && ( ! empty( $completion_verification['valid'] ) || ! empty( $completion_verification['settlement_verified'] ) ) ) {
							return $this->record_hosted_settlement_after_method_change( $completion_order, $completion_verification, $verified_txn_id );
						}
						if ( ! empty( $completion_verification['settlement_verified'] ) ) {
							$completion_order->update_meta_data( MMGWC_META_REVIEW_TXN_ID, $verified_txn_id );
							$completion_order->update_meta_data( MMGWC_META_VERIFICATION_STATUS, 'verified:order_already_paid_review' );
							$completion_order->save();
							$completion_order->add_order_note( 'MMG settlement was verified after the order closed. Transaction ID: ' . $verified_txn_id . '. The closed status was preserved.' );
							return $this->get_return_url( $completion_order );
						}
						if ( empty( $completion_verification['valid'] ) ) {
							$reason = sanitize_key( (string) ( $completion_verification['code'] ?? 'order_changed' ) );
							$completion_order->update_meta_data( MMGWC_META_VERIFICATION_STATUS, 'review:' . $reason );
							$completion_order->save();
							$completion_order->add_order_note( 'MMG settlement could not complete after a final order-state check: ' . $reason . '. Manual review is required.' );
							self::hold_for_review( $completion_order );
							return $this->get_return_url( $completion_order );
						}
						$order = $completion_order;
						$order->payment_complete( $verified_txn_id );
					}

					$fresh_order = MMGWC_Payment_Context::fresh_order( $order_id );
					if ( ! $fresh_order instanceof WC_Order ) {
						$queued = $from_queue || (bool) $this->queue_hosted_callback( $order_id, $response );
						$processing_state = array( 'retry' => $queued, 'reason' => 'order_refresh_failed' );
						return $this->get_return_url( $order );
					}
					$order = $fresh_order;
					if ( $order->is_paid() ) {
						$this->clear_checkout_session_meta( $order, true );
						if ( empty( $verification['idempotent'] ) ) {
							// MMG's Checkout Response does not state the amount. Without a
							// Transaction Lookup answer, staff compare it in the MMG portal.
							$order->add_order_note(
								$verification_source === 'hosted_callback'
									? sprintf( 'MMG payment confirmed by the encrypted Checkout Response. Transaction ID: %s. ', $verified_txn_id )
										. ( $lookup_configured
											? 'MMG Transaction Lookup gave no final answer, so the amount was not confirmed with MMG.'
											: 'MMG Transaction Lookup is not set up, so the amount was not confirmed with MMG.' )
										. ' Check the amount in the MMG merchant portal before you send the order.'
									: sprintf( 'MMG payment confirmed by authenticated Transaction Lookup. Transaction ID: %s', $verified_txn_id )
							);
						}
						return $this->get_return_url( $order );
					}

					$order->update_meta_data( MMGWC_META_VERIFICATION_STATUS, 'payment_confirmed_review' );
					$order->save();
					$order->add_order_note( 'MMG payment was verified, but WooCommerce did not enter a paid status. Manual order review is required.' );
					self::hold_for_review( $order );
					$this->add_customer_notice( 'Your MMG payment was confirmed, but the order status needs store review. Please do not pay again.', 'notice' );
					return $this->get_return_url( $order );
				}

				$failure_code = isset( $verification['code'] ) ? sanitize_key( (string) $verification['code'] ) : 'verification_failed';
				$order->update_meta_data( MMGWC_META_VERIFICATION_STATUS, 'failed:' . $failure_code );
				$order->save();
				self::add_note_once( $order, 'MMG callback reported success but payment verification failed: ' . $failure_code . '. The order was not marked as paid.' );
				self::hold_for_review( $order );
				MMGWC_Logger::error( 'MMG payment verification failed', array( 'order_id' => $order_id, 'reason' => $failure_code ) );
				$this->add_customer_notice( 'Your MMG payment is awaiting verification. Please do not pay again. The store will review the transaction.', 'notice' );
				return $this->get_return_url( $order );
			}

			if ( preg_match( '/^\d{1,64}$/', $txn_id ) === 1 ) {
				$order->update_meta_data( MMGWC_META_TXN_ID, $txn_id );
			}
			$details = $rm_text !== '' ? $rm_text : $label;
			if ( $type === 'cancelled' ) {
				$cancel_status = MMGWC_Payment_Context::unpaid_status( $order, 'status_cancelled', 'cancelled' );
				$order->update_status( $cancel_status, 'MMG payment cancelled: ' . $details );
				$this->clear_checkout_session_meta( $order );
				$this->add_customer_notice( 'Payment cancelled. You can try again.', 'notice' );
				return $this->retry_url( $order );
			}

			if ( $type === 'timeout' ) {
				$timeout_status = MMGWC_Payment_Context::unpaid_status( $order, 'status_timeout', 'failed' );
				$order->update_status( $timeout_status, 'MMG payment timed out: ' . $details );
				$this->clear_checkout_session_meta( $order );
				$this->add_customer_notice( 'Payment timed out. Please try again.', 'error' );
				return $this->retry_url( $order );
			}

			$failed_status = MMGWC_Payment_Context::unpaid_status( $order, 'status_failed', 'failed' );
			$order->update_status( $failed_status, sprintf( 'MMG payment not completed. Code: %s. Message: %s', $result_code, $rm_text ) );
			$this->clear_checkout_session_meta( $order );
			$this->add_customer_notice( 'Payment failed. Please try again.', 'error' );
			return $this->retry_url( $order );
		} finally {
			MMGWC_Payment_Verifier::release_order_lock( $order_id );
		}
	}


	public static function filter_payment_complete_order_status( $status, $order_id, $order = null ) {
		try {
			if ( $order instanceof WC_Order ) {
				$wc_order = $order;
			} else {
				$wc_order = wc_get_order( $order_id );
			}
			if ( ! $wc_order instanceof WC_Order ) {
				return $status;
			}
			if ( ! in_array( $wc_order->get_payment_method(), array( 'mmg_checkout', 'mmg_initiated' ), true ) ) {
				return $status;
			}
			$virtual = MMGWC_Settings::get( 'status_success_virtual', '' );
			$physical = MMGWC_Settings::get( 'status_success_physical', '' );
			$virtual = is_string( $virtual ) ? trim( $virtual ) : '';
			$physical = is_string( $physical ) ? trim( $physical ) : '';
			$paid_statuses = function_exists( 'wc_get_is_paid_statuses' ) ? (array) wc_get_is_paid_statuses() : array( 'processing', 'completed' );
			$needs_processing = method_exists( $wc_order, 'needs_processing' ) ? (bool) $wc_order->needs_processing() : false;
			if ( $needs_processing && $physical !== '' && in_array( $physical, $paid_statuses, true ) ) {
				return $physical;
			}
			if ( ! $needs_processing && $virtual !== '' && in_array( $virtual, $paid_statuses, true ) ) {
				return $virtual;
			}
		} catch ( Throwable $e ) {
			return $status;
		}
		return $status;
	}


	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		return new WP_Error( 'mmgwc_refunds_not_supported', 'Refunds must be processed in MMG.' );
	}

	public static function admin_display_mmg_meta( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$txn_id = $order->get_meta( MMGWC_META_TXN_ID );
		if ( ! $txn_id ) {
			return;
		}
		$merchant_txn = $order->get_meta( MMGWC_META_MERCHANT_TXN_ID );
		$code = $order->get_meta( MMGWC_META_RESULT_CODE );
		$msg = $order->get_meta( MMGWC_META_RESULT_MESSAGE );

		echo '<p><strong>MMG</strong><br>';
		echo 'Merchant Transaction ID: ' . esc_html( (string) $merchant_txn ) . '<br>';
		echo 'Transaction ID: ' . esc_html( (string) $txn_id ) . '<br>';
		echo 'Result: ' . esc_html( (string) $code ) . ' ' . esc_html( (string) $msg );

		$orig_cur = (string) $order->get_meta( MMGWC_META_ORIGINAL_CURRENCY );
		if ( $orig_cur !== '' && strtoupper( $orig_cur ) !== 'GYD' ) {
			$orig_total = (string) $order->get_meta( MMGWC_META_ORIGINAL_TOTAL );
			$rate = (string) $order->get_meta( MMGWC_META_FX_RATE );
			$rate_date = (string) $order->get_meta( MMGWC_META_FX_DATE );
			$raw = (string) $order->get_meta( MMGWC_META_MMG_AMOUNT_GYD_RAW );
			$gyd = (string) $order->get_meta( MMGWC_META_MMG_AMOUNT_GYD );
			echo '<br><br><strong>Currency conversion</strong><br>';
			echo 'Store currency: ' . esc_html( strtoupper( $orig_cur ) ) . '<br>';
			echo 'Store total: ' . esc_html( $orig_total ) . ' ' . esc_html( strtoupper( $orig_cur ) ) . '<br>';
			echo 'Rate used: 1 ' . esc_html( strtoupper( $orig_cur ) ) . ' = ' . esc_html( $rate ) . ' GYD' . ( $rate_date !== '' ? ' (' . esc_html( $rate_date ) . ')' : '' ) . '<br>';
			echo 'Converted: ' . esc_html( $raw ) . ' GYD<br>';
			echo 'MMG charged: ' . esc_html( $gyd ) . ' GYD (rounded to nearest 100)';
		}
		echo '</p>';
	}

	public static function frontend_display_mmg_meta( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		// The checkout session ID stays private. It ties MMG's answer to this order.
		$txn_id = $order->get_meta( MMGWC_META_PROCESSED_TXN_ID );
		if ( ! $txn_id || ! $order->is_paid() ) {
			return;
		}
		echo '<section class="woocommerce-mmg-details"><h2>MMG Payment</h2>';
		echo '<p>Transaction ID: ' . esc_html( (string) $txn_id ) . '</p>';

		$orig_cur = (string) $order->get_meta( MMGWC_META_ORIGINAL_CURRENCY );
		if ( $orig_cur !== '' && strtoupper( $orig_cur ) !== 'GYD' ) {
			$gyd = (string) $order->get_meta( MMGWC_META_MMG_AMOUNT_GYD );
			echo '<p><strong>Charged in GYD:</strong> ' . esc_html( $gyd ) . ' GYD</p>';
		}
		echo '</section>';
	}

	public static function email_display_mmg_meta( $order, $sent_to_admin, $plain_text, $email ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$txn_id = $order->get_meta( MMGWC_META_PROCESSED_TXN_ID );
		if ( ! $txn_id ) {
			return;
		}

		$orig_cur = (string) $order->get_meta( MMGWC_META_ORIGINAL_CURRENCY );
		$gyd = (string) $order->get_meta( MMGWC_META_MMG_AMOUNT_GYD );
		if ( $plain_text ) {
			echo "\nMMG Transaction ID: " . $txn_id . "\n";
			if ( $orig_cur !== '' && strtoupper( $orig_cur ) !== 'GYD' && $gyd !== '' ) {
				echo "Paid via MMG in GYD: " . $gyd . " GYD\n";
			}
			return;
		}
		echo '<p><strong>MMG Transaction ID:</strong> ' . esc_html( $txn_id ) . '</p>';
		if ( $orig_cur !== '' && strtoupper( $orig_cur ) !== 'GYD' && $gyd !== '' ) {
			echo '<p><strong>Paid via MMG in GYD:</strong> ' . esc_html( $gyd ) . ' GYD</p>';
		}
	}
}
