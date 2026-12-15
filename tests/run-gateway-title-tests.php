<?php

declare(strict_types=1);

// The gateway name must stay plain text. WooCommerce saves it on the order, and Amelia refused bookings paid with
// MMG Checkout 2.19.1 because the saved name held the logo's HTML ("must be less than 255 chars").

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );

class WC_Payment_Gateway {
	public $id = '';
	public $icon = '';
}

final class WC_HTTPS {
	public static function force_https_url( $url ) {
		return str_replace( 'http://', 'https://', (string) $url );
	}
}

final class Test_Order {
	private $method;

	public function __construct( string $method ) {
		$this->method = $method;
	}

	public function get_payment_method( $context = 'view' ) {
		return $this->method;
	}
}

$hooks = array();

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	global $hooks;
	$hooks[] = $hook;
	return true;
}

function apply_filters( $hook, $value ) {
	return $value;
}

function esc_url( $url ) {
	return (string) $url;
}

function wp_strip_all_tags( $text ) {
	return strip_tags( (string) $text );
}

require dirname( __DIR__ ) . '/includes/class-wc-gateway-mmgwc.php';

$failures = 0;
function gateway_title_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		$failures++;
		echo "FAIL: $message\n";
	}
}

$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-wc-gateway-mmgwc.php' );
gateway_title_check( strpos( $source, "'woocommerce_gateway_title'" ) === false, 'The gateway must not add HTML to its title.' );

$gateway = ( new ReflectionClass( 'WC_Gateway_MMGWC' ) )->newInstanceWithoutConstructor();
$gateway->id = 'mmg_checkout';
$gateway->icon = 'http://shop.example/wp-content/plugins/mmg/assets/img/mmg-logo.webp';
$icon = $gateway->get_icon();
gateway_title_check( strpos( $icon, '<img class="mmgwc-gateway-icon" src="https://shop.example/' ) === 0, 'The logo is shown as the gateway icon over HTTPS.' );
gateway_title_check( strpos( $icon, 'alt=""' ) !== false, 'The logo is decorative next to the name.' );
$gateway->icon = '';
gateway_title_check( $gateway->get_icon() === '', 'No icon without a logo address.' );

$saved = '<span class="mmgwc-gateway-label"><img class="mmgwc-gateway-icon" src="https://shop.example/mmg-logo.webp" alt="" loading="lazy" decoding="async" /><span class="mmgwc-gateway-text">MMG Checkout</span></span>';
gateway_title_check( WC_Gateway_MMGWC::filter_order_payment_method_title( $saved, new Test_Order( 'mmg_checkout' ) ) === 'MMG Checkout', 'An old order with the HTML title reads as plain text.' );
gateway_title_check( WC_Gateway_MMGWC::filter_order_payment_method_title( $saved, new Test_Order( 'mmg_initiated' ) ) === 'MMG Checkout', 'App approval orders are cleaned too.' );
gateway_title_check( WC_Gateway_MMGWC::filter_order_payment_method_title( '<b>Card</b>', new Test_Order( 'stripe' ) ) === '<b>Card</b>', 'Other payment methods are left alone.' );
gateway_title_check( WC_Gateway_MMGWC::filter_order_payment_method_title( 'MMG Checkout', new Test_Order( 'mmg_checkout' ) ) === 'MMG Checkout', 'A plain title is unchanged.' );
gateway_title_check( strlen( WC_Gateway_MMGWC::filter_order_payment_method_title( $saved, new Test_Order( 'mmg_checkout' ) ) ) < 255, 'The cleaned title fits a 255 character name.' );

if ( $failures ) {
	exit( 1 );
}
echo "Gateway title tests passed\n";
