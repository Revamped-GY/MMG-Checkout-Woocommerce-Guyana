<?php

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ );
define( 'AUTH_KEY', 'settings-page-test-auth-key' );
define( 'SECURE_AUTH_SALT', 'settings-page-test-secure-salt' );
define( 'MMGWC_SETTINGS_OPTION_KEY', 'woocommerce_mmg_checkout_settings' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MMGWC_WC_API_ENDPOINT', 'mmg-checkout' );
define( 'MMGWC_LIVE_CLIENT_ID', 'client-from-config' );

$GLOBALS['test_options'] = array();
$GLOBALS['test_write_fails'] = false;
$GLOBALS['test_allowed'] = true;
$GLOBALS['test_nonce_ok'] = true;
$GLOBALS['test_checks'] = 0;

final class Test_Response extends Exception {
	public $success;
	public $data;
	public function __construct( bool $success, $data ) {
		parent::__construct( 'response' );
		$this->success = $success;
		$this->data = $data;
	}
}

function get_option( string $key, $default = false ) {
	return $GLOBALS['test_options'][ $key ] ?? $default;
}
function update_option( string $key, $value, $autoload = null ): bool {
	if ( $GLOBALS['test_write_fails'] ) {
		return false;
	}
	$GLOBALS['test_options'][ $key ] = $value;
	return true;
}
function wp_salt( string $scheme = 'auth' ): string { return 'settings-page-' . $scheme; }
function add_settings_error( ...$args ): void {}
function apply_filters( string $hook, $value ) { return $value; }
function wp_parse_url( string $url ) { return parse_url( $url ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function esc_html( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ): string { return esc_html( $value ); }
function esc_url( $value ): string { return esc_html( $value ); }
function get_current_user_id(): int { return 7; }
function current_user_can( string $capability ): bool { return $GLOBALS['test_allowed']; }
function get_woocommerce_currency(): string { return 'GYD'; }
function check_ajax_referer( string $action, string $field ): void {
	if ( ! $GLOBALS['test_nonce_ok'] ) {
		throw new Test_Response( false, 'nonce' );
	}
}
function wp_send_json_error( $data = null, int $status = 200 ): void { throw new Test_Response( false, $data ); }
function wp_send_json_success( $data = null ): void { throw new Test_Response( true, $data ); }

final class MMGWC_Features {
	public const CAP_MENU = 'manage_woocommerce';
	public static function cap_for( string $feature ): string { return 'manage_woocommerce'; }
}
final class MMGWC_Logger {
	public static $entries = array();
	public static function info( string $message, array $context = array() ): void { self::$entries[] = $context; }
	public static function warning( string $message, array $context = array() ): void {}
}

/** Field handling copied from WC_Settings_API. */
class WC_Payment_Gateway {
	public $id = 'mmg_checkout';
	public $settings = array();
	public $form_fields = array();

	public function get_field_key( string $key ): string { return 'woocommerce_' . $this->id . '_' . $key; }
	public function get_option( $key, $empty_value = null ) { return $this->settings[ $key ] ?? $empty_value; }
	public function get_field_value( string $key, array $field, array $post ) {
		$value = $post[ $this->get_field_key( $key ) ] ?? null;
		if ( $field['type'] === 'checkbox' ) {
			return $value === null ? 'no' : 'yes';
		}
		return trim( stripslashes( (string) $value ) );
	}
}

function settings_check( bool $condition, string $message ): void {
	$GLOBALS['test_checks']++;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	echo "PASS: {$message}\n";
}

$includes = dirname( __DIR__ ) . '/includes/';
require_once $includes . 'class-mmgwc-secure-store.php';
require_once $includes . 'class-mmgwc-settings.php';
require_once $includes . 'class-mmgwc-payment-context.php';
require_once $includes . 'class-mmgwc-api.php';
require_once $includes . 'class-wc-gateway-mmgwc.php';
require_once $includes . 'admin/class-mmgwc-settings-page.php';

$gateway = ( new ReflectionClass( 'WC_Gateway_MMGWC' ) )->newInstanceWithoutConstructor();
$gateway->id = 'mmg_checkout';
$gateway->init_form_fields();

function stored(): array {
	return (array) get_option( MMGWC_SETTINGS_OPTION_KEY, array() );
}
function save_fields( array $values, array $keys = array() ): array {
	global $gateway;
	$post = array();
	foreach ( $values as $key => $value ) {
		$post[ 'woocommerce_mmg_checkout_' . $key ] = addslashes( $value );
	}
	return MMGWC_Settings_Page::save( $gateway, $post, $keys ? $keys : array_keys( $values ) )['errors'];
}

$start = array( 'enabled' => 'yes', 'mode' => 'live', 'title' => 'MMG', 'live_secret_key' => MMGWC_Secure_Store::encrypt( 'first-secret' ) );
$GLOBALS['test_options'][ MMGWC_SETTINGS_OPTION_KEY ] = $start;

settings_check( save_fields( array( 'title' => "Pay with O'Neil \\ MMG" ) ) === array(), 'A changed field saves.' );
settings_check( stored()['title'] === "Pay with O'Neil \\ MMG", 'Quotes and backslashes are stored as typed.' );
settings_check( array_diff_key( stored(), $start ) === array() && stored()['enabled'] === 'yes', 'Fields that were not sent keep their stored values.' );

settings_check( save_fields( array(), array( 'enabled' ) ) === array() && stored()['enabled'] === 'no', 'A switch that is turned off is stored as no.' );
save_fields( array( 'unknown_field' => 'x', 'live_section' => 'x' ) );
settings_check( ! isset( stored()['unknown_field'] ) && ! isset( stored()['live_section'] ), 'Unknown fields and headings are ignored.' );
save_fields( array( 'live_client_id' => 'typed' ) );
settings_check( ! isset( stored()['live_client_id'] ), 'A value set in wp-config.php cannot be overwritten.' );

save_fields( array( 'live_merchant_name' => 'Smith &amp; Sons' ) );
settings_check( stored()['live_merchant_name'] === 'Smith & Sons', 'An ampersand is stored as typed.' );

save_fields( array( 'live_secret_key' => '' ) );
settings_check( MMGWC_Settings::get( 'live_secret_key' ) === 'first-secret', 'A blank secret keeps the stored one.' );
save_fields( array( 'live_secret_key' => 'second-secret' ) );
settings_check( MMGWC_Settings::get( 'live_secret_key' ) === 'second-secret' && strpos( stored()['live_secret_key'], 'second' ) === false, 'A new secret is stored encrypted.' );

save_fields( array( 'live_checkout_url' => '' ) );
settings_check( stored()['live_checkout_url'] === 'https://mmgpg.mymmg.gy/mmg-pg/web/payments', 'An empty checkout address returns to the MMG one.' );

settings_check( MMGWC_Settings::get_config( 'sandbox' )['checkout_url'] === 'https://mmgpg.mmgtest.net/mmg-pg/web/payments', 'An account without a saved checkout address uses the MMG one.' );

$before = stored();
$bad = array(
	'live_checkout_url' => 'https://mmgpg.mymmg.gy.example.com/pay',
	'sandbox_checkout_url' => 'http://mmgpg.mmgtest.net/mmg-pg/web/payments',
	'live_api_mwallet_base_url' => 'https://example.com',
	'live_public_key' => 'file:///etc/hostname',
	'live_private_key' => "-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----",
	'mode' => 'demo',
	'status_cancelled' => 'completed',
);
$errors = save_fields( $bad + array( 'title' => 'Must not be stored' ) );
settings_check( array_keys( $errors ) === array_keys( $bad ), 'Wrong addresses, keys and choices are each reported.' );
settings_check( stored() === $before, 'One rejected field means nothing is stored.' );

$resource = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
openssl_pkey_export( $resource, $private_key );
$public_key = openssl_pkey_get_details( $resource )['key'];
settings_check( save_fields( array( 'live_public_key' => $public_key, 'live_private_key' => $private_key ) ) === array(), 'A real key pair is accepted.' );
settings_check( MMGWC_Settings::get( 'live_private_key' ) === trim( $private_key ), 'The private key is stored without damage.' );

$GLOBALS['test_write_fails'] = true;
$errors = save_fields( array( 'title' => 'Not written' ) );
$GLOBALS['test_write_fails'] = false;
settings_check( isset( $errors['_form'] ), 'A database failure is reported.' );

settings_check( strpos( json_encode( MMGWC_Logger::$entries ), 'secret"' ) === false && strpos( json_encode( MMGWC_Logger::$entries ), 'second-secret' ) === false, 'The log names fields and never holds their values.' );

function call_ajax(): Test_Response {
	try {
		MMGWC_Settings_Page::ajax_save();
	} catch ( Test_Response $response ) {
		return $response;
	}
	throw new RuntimeException( 'No response.' );
}
$before = stored();
$_POST = array( 'mmgwc_changed' => 'title', 'woocommerce_mmg_checkout_title' => 'Refused' );
$GLOBALS['test_nonce_ok'] = false;
settings_check( call_ajax()->data === 'nonce' && stored() === $before, 'A request without a valid nonce is refused.' );
$GLOBALS['test_nonce_ok'] = true;
$GLOBALS['test_allowed'] = false;
settings_check( ! call_ajax()->success && stored() === $before, 'A user without permission is refused.' );

echo 'Settings page assertions passed: ' . $GLOBALS['test_checks'] . PHP_EOL;
