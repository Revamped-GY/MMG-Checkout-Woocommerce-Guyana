<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'MMGWC_SETTINGS_OPTION_KEY', 'woocommerce_mmg_checkout_settings' );

class WP_Error {}
class WooCommerce {}
final class MMGWC_Settings { public static function get( string $key, $default = '' ) { return $default; } }
final class MMGWC_Logger { public static function error( string $message ): void {} }
final class MMGWC_Atomic_Option {
	private static $locks = array();
	public static function acquire_lock( string $key, int $ttl ): string {
		if ( isset( self::$locks[ $key ] ) ) {
			return '';
		}
		self::$locks[ $key ] = 'owned';
		return 'owned';
	}
	public static function release_lock( string $key, string $owner ): void {
		if ( ( self::$locks[ $key ] ?? '' ) === $owner ) {
			unset( self::$locks[ $key ] );
		}
	}
}

class WC_Order_Item_Fee {
	public function set_name( string $value ): void {}
	public function set_amount( float $value ): void {}
	public function set_total( float $value ): void {}
}

class QR_Test_Order {
	private $id;
	public $paid = false;
	public $customer_id = 0;
	private $status = 'pending';
	private $meta = array();
	public function __construct( int $id ) { $this->id = $id; }
	public function get_id(): int { return $this->id; }
	public function is_paid(): bool { return $this->paid; }
	public function add_item( $item ): void {}
	public function calculate_totals(): void {}
	public function update_meta_data( string $key, $value ): void { $this->meta[ $key ] = $value; }
	public function get_meta( string $key ) { return $this->meta[ $key ] ?? ''; }
	public function set_payment_method( string $value ): void {}
	public function set_payment_method_title( string $value ): void {}
	public function get_status(): string { return $this->paid ? 'processing' : $this->status; }
	public function set_status( string $status ): void { $this->status = $status; }
	public function save(): void {}
	public function get_customer_id(): int { return $this->customer_id; }
	public function set_customer_id( int $id ): void { $this->customer_id = $id; }
	public function delete( bool $force ): void {}
}

$GLOBALS['qr_test_transients'] = array();
$GLOBALS['qr_test_orders'] = array();

function absint( $value ): int { return abs( (int) $value ); }
function sanitize_text_field( $value ): string { return trim( (string) $value ); }
function get_current_user_id(): int { return 0; }
function home_url( string $path = '' ): string { return 'https://shop.test' . $path; }
function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
function is_admin(): bool { return false; }
function user_can( int $user_id, string $capability ): bool { return false; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_option( string $key, $default = false ) { return $default; }
function get_transient( string $key ) { return $GLOBALS['qr_test_transients'][ $key ] ?? false; }
function set_transient( string $key, $value, int $ttl ): bool { $GLOBALS['qr_test_transients'][ $key ] = $value; return true; }
function wc_create_order( array $args = array() ) {
	$id = count( $GLOBALS['qr_test_orders'] ) + 1;
	$order = new QR_Test_Order( $id );
	$GLOBALS['qr_test_orders'][ $id ] = $order;
	return $order;
}
function wc_get_order( int $id ) { return $GLOBALS['qr_test_orders'][ $id ] ?? false; }

require dirname( __DIR__ ) . '/includes/class-mmgwc-qr-payments.php';

$tests = 0;
$failures = 0;
function qr_order_check( bool $condition, string $message ): void {
	global $tests, $failures;
	$tests++;
	if ( ! $condition ) {
		$failures++;
		fwrite( STDERR, "FAIL: {$message}\n" );
	}
}

$reusable_token = str_repeat( 'a', 64 );
$reusable = array(
	'type' => 'amount',
	'label' => 'Reusable payment',
	'amount' => '1000',
	'one_time' => 'no',
	'order_id' => 0,
);
$GLOBALS['qr_test_transients'][ 'mmgwc_qr_tpl_' . $reusable_token ] = $reusable;

$first = MMGWC_QR_Payments::maybe_create_checkout_order_for_token( $reusable_token, $reusable, 600 );
qr_order_check( $first instanceof QR_Test_Order, 'A reusable QR creates its first payable order.' );
qr_order_check( count( $GLOBALS['qr_test_orders'] ) === 1, 'Only one order exists after the first request.' );
$second = MMGWC_QR_Payments::maybe_create_checkout_order_for_token( $reusable_token, $reusable, 600 );
qr_order_check( $second === $first, 'Repeated requests reuse the active unpaid order.' );
qr_order_check( count( $GLOBALS['qr_test_orders'] ) === 1, 'Repeated requests cannot flood the order store.' );

$first->paid = true;
$third = MMGWC_QR_Payments::maybe_create_checkout_order_for_token( $reusable_token, $reusable, 600 );
qr_order_check( $third instanceof QR_Test_Order && $third !== $first, 'A reusable QR creates its next order only after the previous order is paid.' );
qr_order_check( count( $GLOBALS['qr_test_orders'] ) === 2, 'Exactly one replacement order is created after payment.' );

$third->set_status( 'on-hold' );
$next = MMGWC_QR_Payments::maybe_create_checkout_order_for_token( $reusable_token, $reusable, 600 );
qr_order_check( $next instanceof QR_Test_Order && $next !== $third, 'A payment that staff still check does not block the next customer of a reusable QR.' );

$next->paid = true;
$lock = new ReflectionClassConstant( 'MMGWC_QR_Payments', 'ORDER_LOCK_PREFIX' );
$lock_key = $lock->getValue() . hash( 'sha256', $reusable_token );
$owner = MMGWC_Atomic_Option::acquire_lock( $lock_key, 30 );
$during_lock = MMGWC_QR_Payments::maybe_create_checkout_order_for_token( $reusable_token, $reusable, 600 );
qr_order_check( $during_lock === false, 'A visitor who arrives while the next order is being created is not sent to the paid order.' );
MMGWC_Atomic_Option::release_lock( $lock_key, $owner );

$one_time_token = str_repeat( 'b', 64 );
$one_time = array(
	'type' => 'amount',
	'label' => 'One-time payment',
	'amount' => '500',
	'one_time' => 'yes',
	'order_id' => 0,
);
$GLOBALS['qr_test_transients'][ 'mmgwc_qr_tpl_' . $one_time_token ] = $one_time;
$one_time_order = MMGWC_QR_Payments::maybe_create_checkout_order_for_token( $one_time_token, $one_time, 600 );
$one_time_order->paid = true;
$one_time_again = MMGWC_QR_Payments::maybe_create_checkout_order_for_token( $one_time_token, $one_time, 600 );
qr_order_check( $one_time_again === $one_time_order, 'A paid one-time QR cannot create a second order.' );
qr_order_check( count( $GLOBALS['qr_test_orders'] ) === 4, 'The one-time QR remains bound to exactly one order.' );

$one_time_order->paid = false;
$one_time_order->set_status( 'cancelled' );
$after_cancel = MMGWC_QR_Payments::maybe_create_checkout_order_for_token( $one_time_token, $one_time, 600 );
qr_order_check( $after_cancel instanceof QR_Test_Order && $after_cancel !== $one_time_order, 'A cancelled payment does not close the link.' );
$after_cancel->set_status( 'refunded' );
$after_refund = MMGWC_QR_Payments::maybe_create_checkout_order_for_token( $one_time_token, $one_time, 600 );
qr_order_check( $after_refund === $after_cancel, 'A refunded one-time payment keeps the link closed.' );

qr_order_check( strpos( MMGWC_QR_Payments::public_link( $one_time_token ), $one_time_token ) !== false, 'The printed link holds the token, also after an order exists.' );
$after_cancel->set_status( 'failed' );
$after_cancel->customer_id = 7;
$next_visitor = MMGWC_QR_Payments::maybe_create_checkout_order_for_token( $one_time_token, $one_time, 600 );
qr_order_check( $next_visitor === $after_cancel && $after_cancel->customer_id === 0, 'An unpaid order opened by one customer can be paid by the next person with the link.' );

$deleted_token = str_repeat( 'c', 64 );
qr_order_check( MMGWC_QR_Payments::maybe_create_checkout_order_for_token( $deleted_token, $one_time, 600 ) === false && ! isset( $GLOBALS['qr_test_transients'][ 'mmgwc_qr_tpl_' . $deleted_token ] ), 'A link that staff delete while a customer opens it stays deleted.' );

if ( $failures > 0 ) {
	fwrite( STDERR, "{$failures} of {$tests} QR order-idempotency tests failed.\n" );
	exit( 1 );
}

fwrite( STDOUT, "All {$tests} QR order-idempotency tests passed.\n" );
