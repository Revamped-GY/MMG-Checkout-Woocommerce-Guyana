<?php
/**
 * The MMG panel on the order screen, and the money totals in Analytics.
 * Usage: php tests/run-order-reports-tests.php
 */
define( 'ABSPATH', __DIR__ );
foreach ( array( 'MMGWC_META_TXN_ID' => '_mmg_transaction_id', 'MMGWC_META_INITIATED_REFERENCE' => '_ref', 'MMGWC_META_MERCHANT_TXN_ID' => '_merchant', 'MMGWC_META_RESULT_CODE' => '_code', 'MMGWC_META_RESULT_MESSAGE' => '_message', 'MMGWC_META_LAST_VERIFIED_AT' => '_verified', 'MMGWC_META_MMG_AMOUNT_GYD' => '_mmg_amount_gyd' ) as $name => $key ) {
	define( $name, $key );
}
$failures = 0;
function check( $condition, string $name ): void {
	global $failures;
	if ( ! $condition ) {
		$failures++;
		echo "FAIL: {$name}\n";
	}
}
function add_action( $hook, $callback ): void { $GLOBALS['hooks'][ $hook ][] = $callback; }
function current_user_can(): bool { return true; }
function admin_url( $path = '' ) { return 'https://store.example/wp-admin/' . $path; }
function wp_create_nonce() { return 'nonce'; }
function wp_nonce_field() { echo '<input type="hidden" name="_wpnonce" value="nonce">'; }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_url( $v ) { return (string) $v; }
function get_transient() { return false; }
function get_current_user_id() { return 1; }
function absint( $v ) { return abs( (int) $v ); }
function wc_get_is_paid_statuses() { return array( 'processing', 'completed', 'packed' ); }
function wc_get_orders( array $args ) {
	$GLOBALS['asked'] = $args['payment_method'];
	$found = array_filter( $GLOBALS['orders'], static function ( $order ) use ( $args ) { return in_array( $order->method, (array) $args['payment_method'], true ); } );
	return $args['offset'] > 0 ? array() : array_keys( $found );
}
function wc_get_order( $id ) { return $GLOBALS['orders'][ $id ] ?? false; }
class WC_Order {
	public $id; public $method; public $status; public $total; public $currency; public $meta;
	public function __construct( int $id, string $method, string $status, float $total, string $currency = 'GYD', array $meta = array() ) { list( $this->id, $this->method, $this->status, $this->total, $this->currency, $this->meta ) = array( $id, $method, $status, $total, $currency, $meta ); }
	public function get_id() { return $this->id; }
	public function get_payment_method() { return $this->method; }
	public function get_status() { return $this->status; }
	public function get_total() { return $this->total; }
	public function get_currency() { return $this->currency; }
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function get_items() { return array(); }
	public function needs_payment() { return in_array( $this->status, array( 'pending', 'failed' ), true ); }
	public function get_checkout_payment_url() { return 'https://store.example/pay'; }
	public function get_billing_email() { return 'buyer@example.invalid'; }
}
require dirname( __DIR__ ) . '/includes/class-mmgwc-payment-context.php';
require dirname( __DIR__ ) . '/includes/admin/class-mmgwc-admin.php';
require dirname( __DIR__ ) . '/includes/admin/class-mmgwc-analytics.php';

// WooCommerce prints the panel inside its own order form. A form or a named field there would replace WooCommerce's.
$hooks = array();
ob_start();
MMGWC_Admin::render_order_verify_ui( new WC_Order( 5, 'mmg_checkout', 'pending', 5000 ) );
$panel = (string) ob_get_clean();
preg_match_all( '/<(?:input|button|select)[^>]*>/', $panel, $fields );
$loose = array_filter( $fields[0], static function ( $tag ) { return strpos( $tag, ' name=' ) !== false && strpos( $tag, 'form="mmgwc-resend-form"' ) === false; } );
check( strpos( $panel, 'mmgwc-verify-button' ) !== false, 'The panel offers Verify payment' );
check( strpos( $panel, '<form' ) === false && strpos( $panel, '</form>' ) === false, 'The panel prints no form inside the order form' );
check( $loose === array(), 'The panel adds no field to the order form' );
ob_start();
foreach ( $hooks['admin_footer'] ?? array() as $callback ) {
	$callback();
}
$footer = (string) ob_get_clean();
check( strpos( $footer, 'id="mmgwc-resend-form"' ) !== false && strpos( $footer, 'value="mmgwc_resend_payment"' ) !== false, 'Resend has its own form outside the order form' );

$orders = array(
	1 => new WC_Order( 1, 'mmg_checkout', 'processing', 5000 ),
	2 => new WC_Order( 2, 'mmg_checkout', 'cancelled', 9000 ),
	3 => new WC_Order( 3, 'mmg_initiated', 'packed', 7000 ),
	4 => new WC_Order( 4, 'mmg_transfer', 'on-hold', 8000 ),
	5 => new WC_Order( 5, 'mmg_checkout', 'completed', 25, 'USD', array( '_mmg_amount_gyd' => '5225' ) ),
	6 => new WC_Order( 6, 'cod', 'completed', 4000 ),
	7 => new WC_Order( 7, 'mmg_checkout', 'refunded', 3000 ),
);
$stats = new ReflectionMethod( 'MMGWC_Analytics', 'compute_stats' );
$stats->setAccessible( true );
$totals = $stats->invoke( null, '2026-01-01 00:00:00' );
check( $totals['count'] === 6, 'Analytics counts all three MMG payment methods and no other' );
check( $totals['success'] === 3 && $totals['pending'] === 1, 'Analytics counts paid orders by the store\'s own paid statuses' );
check( $totals['total_gyd'] === 17225.0, 'The amount charged adds paid orders only, in Guyana dollars' );

if ( $failures > 0 ) {
	exit( 1 );
}
echo "Order reports tests passed\n";
