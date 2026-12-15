<?php

declare(strict_types=1);

// MMG transfer with a transaction ID: checkout fields, one order per transaction, on hold until staff check,
// and only administrators change the merchant number.

define( 'ABSPATH', __DIR__ . '/' );
define( 'MMGWC_META_PROCESSED_TXN_ID', '_mmg_processed_transaction_id' );
define( 'MMGWC_META_TXN_ID', '_mmg_transaction_id' );
define( 'MMGWC_META_REVIEW_TXN_ID', '_mmg_review_transaction_id' );

class WC_Payment_Gateway {
	public $id = '';
	public $icon = '';
	public $enabled = 'no';
	public $title = '';
	public $description = '';
	public $settings = array();
	public $form_fields = array();
	public $method_title = '';
	public $method_description = '';
	public $has_fields = false;
	public $supports = array();

	public function init_settings() {
		$this->settings = get_option( 'woocommerce_' . $this->id . '_settings', array() );
	}

	public function get_option( $key, $empty_value = null ) {
		if ( array_key_exists( $key, $this->settings ) ) {
			return $this->settings[ $key ];
		}
		return $this->form_fields[ $key ]['default'] ?? $empty_value;
	}

	public function is_available() {
		return $this->enabled === 'yes';
	}

	public function get_return_url( $order = null ) {
		return 'https://shop.example/thanks/' . ( $order ? $order->get_id() : '' );
	}
}

class WC_Order {
	private $id;
	public $status = 'pending';
	public $meta = array();
	public $notes = array();
	public $method = 'mmg_transfer';
	public $currency = 'GYD';
	public $total = 6000.0;

	public function __construct( int $id ) {
		$this->id = $id;
	}

	public function get_id() {
		return $this->id;
	}

	public function needs_payment() {
		return in_array( $this->status, array( 'pending', 'failed' ), true );
	}

	public function get_meta( $key ) {
		return $this->meta[ $key ] ?? '';
	}

	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}

	public function delete_meta_data( $key ) {
		unset( $this->meta[ $key ] );
	}

	public function add_order_note( $note ) {
		$this->notes[] = $note;
	}

	public function update_status( $status, $note = '' ) {
		$this->status = $status;
		$this->notes[] = $note;
	}

	public function has_status( $status ) {
		return $this->status === $status;
	}

	public function get_payment_method() {
		return $this->method;
	}

	public function get_currency() {
		return $this->currency;
	}

	public function get_total() {
		return $this->total;
	}
}

final class MMGWC_Atomic_Option {
	public static $store = array();

	public static function reserve( string $key, string $owner ): bool {
		if ( ! isset( self::$store[ $key ] ) ) {
			self::$store[ $key ] = $owner;
			return true;
		}
		return self::$store[ $key ] === $owner;
	}

	public static function delete_if_owned( string $key, string $owned_value ): void {
		if ( isset( self::$store[ $key ] ) && self::$store[ $key ] === $owned_value ) {
			unset( self::$store[ $key ] );
		}
	}

	public static function reserved_value( string $key ): ?string {
		return self::$store[ $key ] ?? null;
	}

	public static function acquire_lock( string $key, int $ttl_seconds ): string {
		if ( isset( self::$store[ $key ] ) ) {
			return '';
		}
		self::$store[ $key ] = 'lock|' . $key;
		return self::$store[ $key ];
	}

	public static function release_lock( string $key, string $owned_value ): void {
		self::delete_if_owned( $key, $owned_value );
	}
}

final class MMGWC_Payment_Context {
	public static $currency = 'GYD';

	public static function current_checkout_currency(): string {
		return self::$currency;
	}

	public static function closed_link_message( $order ): string {
		return '';
	}
}

$test_options = array();
$test_orders = array();
$test_notices = array();
$test_logged_in = true;
$test_admin = true;

function get_option( $key, $default = false ) {
	global $test_options;
	return $test_options[ $key ] ?? $default;
}
function add_action( ...$args ) {
	return true;
}
function add_filter( ...$args ) {
	return true;
}
function apply_filters( $hook, $value ) {
	return $value;
}
function wc_get_order( $id ) {
	global $test_orders;
	return $test_orders[ (int) $id ] ?? false;
}
function wc_add_notice( $message, $type = 'success' ) {
	global $test_notices;
	$test_notices[] = $message;
}
function wc_clean( $value ) {
	return is_string( $value ) ? trim( strip_tags( $value ) ) : $value;
}
function wp_unslash( $value ) {
	return $value;
}
function wc_price( $amount, $args = array() ) {
	return '<span>&#36;' . number_format( (float) $amount ) . '</span>';
}
function wp_strip_all_tags( $text ) {
	return strip_tags( (string) $text );
}
function is_user_logged_in() {
	global $test_logged_in;
	return $test_logged_in;
}
function current_user_can( $capability ) {
	global $test_admin;
	return $capability === 'manage_options' ? $test_admin : true;
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_url( $url ) {
	return (string) $url;
}
function wc_get_order_statuses() {
	return array( 'wc-pending' => 'Pending', 'wc-on-hold' => 'On hold', 'wc-processing' => 'Processing', 'wc-completed' => 'Completed', 'wc-cancelled' => 'Cancelled', 'wc-failed' => 'Failed' );
}
// Finds orders by one meta key whose value is in a list, optionally by status, like WooCommerce's order query.
function wc_get_orders( $args ) {
	global $test_orders;
	$clause = $args['meta_query'][0];
	$ids = array();
	foreach ( $test_orders as $id => $order ) {
		if ( is_array( $args['status'] ) && ! in_array( 'wc-' . $order->status, $args['status'], true ) ) {
			continue;
		}
		if ( in_array( $order->get_meta( $clause['key'] ), $clause['value'], true ) ) {
			$ids[] = $id;
		}
	}
	return $ids;
}

require dirname( __DIR__ ) . '/includes/class-wc-gateway-mmgwc-transfer.php';

$failures = 0;
function transfer_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		$failures++;
		echo "FAIL: $message\n";
	}
}

// Transaction IDs and payer numbers.
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_transaction_id( ' mp 1234 5678 ' ) === 'MP12345678', 'Spaces are removed and letters raised to capitals.' );
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_transaction_id( 'ABC-123456' ) === 'ABC123456', 'Hyphens are removed.' );
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_transaction_id( '#1234.5678/90' ) === '1234567890', 'Dots, slashes and # are removed.' );
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_transaction_id( '12345' ) === '', 'Five characters is too short.' );
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_transaction_id( str_repeat( '9', 41 ) ) === '', 'More than 40 characters is refused.' );
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_transaction_id( '<script>1234' ) === '', 'Markup is refused.' );
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_payer( '+592 600-1234' ) === '5926001234', 'A payer number keeps its digits.' );
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_payer( '12345' ) === '', 'A short payer number is refused.' );

// Availability needs a merchant number and Guyana dollars.
$test_options['woocommerce_mmg_transfer_settings'] = array( 'enabled' => 'yes' );
$gateway = new WC_Gateway_MMGWC_Transfer();
transfer_check( ! $gateway->is_available(), 'Hidden without a merchant number.' );
$test_options['woocommerce_mmg_transfer_settings'] = array( 'enabled' => 'yes', 'merchant_number' => '6001234', 'merchant_name' => 'Test Shop' );
$gateway = new WC_Gateway_MMGWC_Transfer();
transfer_check( $gateway->is_available(), 'Shown with a merchant number in GYD.' );
MMGWC_Payment_Context::$currency = 'USD';
transfer_check( ! $gateway->is_available(), 'Hidden for other currencies.' );
MMGWC_Payment_Context::$currency = 'GYD';
transfer_check( strpos( $gateway->get_icon(), 'mmgwc-gateway-icon' ) === false, 'No icon without a logo address.' );

// Checkout validation.
$_POST = array( 'mmgwc_transfer_txn' => 'abc' );
transfer_check( $gateway->validate_fields() === false, 'A short transaction ID fails validation.' );
$_POST = array( 'mmgwc_transfer_txn' => 'MP12345678', 'mmgwc_transfer_payer' => '12' );
transfer_check( $gateway->validate_fields() === false, 'A malformed payer number fails validation.' );
$_POST = array( 'mmgwc_transfer_txn' => 'MP12345678', 'mmgwc_transfer_payer' => '' );
transfer_check( $gateway->validate_fields() === true, 'A valid ID with no payer passes.' );

// Placing the order puts it on hold with the ID and a masked payer.
$test_orders[101] = new WC_Order( 101 );
$_POST = array( 'mmgwc_transfer_txn' => 'mp12345678', 'mmgwc_transfer_payer' => '6009876' );
$result = $gateway->process_payment( 101 );
$order = $test_orders[101];
transfer_check( $result['result'] === 'success', 'The order is accepted.' );
transfer_check( $order->status === 'on-hold', 'The order waits on hold for staff.' );
transfer_check( $order->get_meta( WC_Gateway_MMGWC_Transfer::META_TXN_ID ) === 'MP12345678', 'The transaction ID is saved.' );
transfer_check( $order->get_meta( WC_Gateway_MMGWC_Transfer::META_PAYER_HINT ) === '***9876', 'Only the last four digits of the payer are kept.' );
transfer_check( strpos( implode( ' ', $order->notes ), '6009876' ) === false, 'The full payer number is not in the order note.' );
transfer_check( strpos( implode( ' ', $order->notes ), '6001234' ) !== false, 'The note names the merchant number to check.' );
transfer_check( strpos( implode( ' ', $order->notes ), '$6,000' ) !== false, 'The note shows the amount as plain text.' );
transfer_check( $order->get_meta( WC_Gateway_MMGWC_Transfer::META_MERCHANT_NUMBER ) === '6001234', 'The merchant number paid to is saved on the order.' );
transfer_check( ! isset( MMGWC_Atomic_Option::$store['mmgwc_transfer_order_lock_101'] ), 'The order lock is released.' );

// The same transaction cannot pay a second order.
$test_orders[102] = new WC_Order( 102 );
$test_notices = array();
$_POST = array( 'mmgwc_transfer_txn' => 'MP12345678' );
$result = $gateway->process_payment( 102 );
transfer_check( $result['result'] === 'failure', 'A transaction ID already used is refused.' );
transfer_check( $test_orders[102]->status === 'pending', 'The second order is not put on hold.' );

// Other spellings of the same ID are the same payment.
foreach ( array( 'MP-1234-5678', 'mp 1234 5678' ) as $spelling ) {
	$test_notices = array();
	$_POST = array( 'mmgwc_transfer_txn' => $spelling );
	transfer_check( $gateway->process_payment( 102 )['result'] === 'failure', "Spelling $spelling of a used ID is refused." );
}
$test_orders[110] = new WC_Order( 110 );
$_POST = array( 'mmgwc_transfer_txn' => '123456789' );
transfer_check( $gateway->process_payment( 110 )['result'] === 'success', 'A digits-only ID is accepted.' );
$test_orders[111] = new WC_Order( 111 );
foreach ( array( '0123456789', '1234-56789', '00123456789' ) as $spelling ) {
	$_POST = array( 'mmgwc_transfer_txn' => $spelling );
	transfer_check( $gateway->process_payment( 111 )['result'] === 'failure', "Spelling $spelling of a used digits ID is refused." );
}

// A transaction that paid an order through MMG Checkout cannot pay a transfer order.
$test_orders[120] = new WC_Order( 120 );
$test_orders[120]->method = 'mmg_checkout';
$test_orders[120]->status = 'processing';
$test_orders[120]->meta['_mmg_processed_transaction_id'] = '987654321';
$test_orders[121] = new WC_Order( 121 );
$_POST = array( 'mmgwc_transfer_txn' => '987654321' );
transfer_check( $gateway->process_payment( 121 )['result'] === 'failure', 'An ID settled by MMG Checkout is refused.' );
$test_orders[120]->meta = array( '_mmg_transaction_id' => '987654321' );
transfer_check( $gateway->process_payment( 121 )['result'] === 'failure', 'An ID saved as the MMG transaction ID is refused.' );
$test_orders[120]->meta = array( '_mmg_review_transaction_id' => '987654321' );
transfer_check( $gateway->process_payment( 121 )['result'] === 'failure', 'An ID waiting for review is refused.' );
transfer_check( $test_orders[121]->status === 'pending', 'The refused order is not put on hold.' );

// A second request for the same order waits for the first.
$test_orders[130] = new WC_Order( 130 );
MMGWC_Atomic_Option::$store['mmgwc_transfer_order_lock_130'] = 'held by another request';
$_POST = array( 'mmgwc_transfer_txn' => 'LOCK123456' );
transfer_check( $gateway->process_payment( 130 )['result'] === 'failure', 'A second request for the same order is refused.' );
transfer_check( ! isset( MMGWC_Atomic_Option::$store[ 'mmgwc_transfer_claim_' . hash( 'sha256', 'LOCK123456' ) ] ), 'The refused request claims nothing.' );
unset( MMGWC_Atomic_Option::$store['mmgwc_transfer_order_lock_130'] );

// A form value sent as a list is refused without PHP messages.
$_POST = array( 'mmgwc_transfer_txn' => array( 'MP12345678' ) );
transfer_check( $gateway->validate_fields() === false, 'A list instead of text fails validation.' );

// Cancelling the first order frees the ID.
$test_orders[101]->status = 'cancelled';
WC_Gateway_MMGWC_Transfer::release_claim( 101 );
$_POST = array( 'mmgwc_transfer_txn' => 'MP12345678' );
$result = $gateway->process_payment( 102 );
transfer_check( $result['result'] === 'success', 'A cancelled order frees its transaction ID.' );

// Reopening the cancelled first order warns staff, because order 102 now holds the ID.
WC_Gateway_MMGWC_Transfer::reclaim_on_reopen( 101, 'cancelled', 'processing' );
$last_note = (string) end( $test_orders[101]->notes );
transfer_check( strpos( $last_note, 'also used on order #102' ) !== false, 'Reopening a cancelled order whose ID was reused adds a warning.' );
// Reopening an order whose ID is free takes the claim back.
$test_orders[102]->status = 'cancelled';
WC_Gateway_MMGWC_Transfer::release_claim( 102 );
$test_orders[102]->status = 'on-hold';
$notes_before = count( $test_orders[102]->notes );
WC_Gateway_MMGWC_Transfer::reclaim_on_reopen( 102, 'cancelled', 'on-hold' );
transfer_check( count( $test_orders[102]->notes ) === $notes_before, 'No warning when the ID is free.' );
transfer_check( ( MMGWC_Atomic_Option::$store[ 'mmgwc_transfer_claim_' . hash( 'sha256', 'MP12345678' ) ] ?? '' ) === '102', 'The reopened order holds its ID again.' );
$store_before = MMGWC_Atomic_Option::$store;

// Another payment method's order is never touched.
$test_orders[103] = new WC_Order( 103 );
$test_orders[103]->method = 'bacs';
$test_orders[103]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = 'MP12345678';
WC_Gateway_MMGWC_Transfer::release_claim( 103 );
transfer_check( MMGWC_Atomic_Option::$store === $store_before, 'Other payment methods do not release claims.' );

// Wrong currency on the order.
$test_orders[104] = new WC_Order( 104 );
$test_orders[104]->currency = 'USD';
$_POST = array( 'mmgwc_transfer_txn' => 'MP99999999' );
transfer_check( $gateway->process_payment( 104 )['result'] === 'failure', 'A non-GYD order is refused.' );

// Only administrators change the merchant number and name.
$old = array( 'enabled' => 'yes', 'merchant_number' => '6001234', 'merchant_name' => 'Test Shop', 'title' => 'Pay by MMG transfer' );
$new = array( 'enabled' => 'yes', 'merchant_number' => '6660000', 'merchant_name' => 'Someone', 'title' => 'MMG' );
$test_admin = false;
$kept = WC_Gateway_MMGWC_Transfer::keep_account_fields( $new, $old );
transfer_check( $kept['merchant_number'] === '6001234' && $kept['merchant_name'] === 'Test Shop', 'A shop manager cannot change the merchant number or name.' );
transfer_check( $kept['title'] === 'MMG', 'A shop manager can still change the title.' );
$kept = WC_Gateway_MMGWC_Transfer::keep_account_fields( $new + array( 'description' => 'Send to 6660000 instead' ), $old + array( 'description' => 'Our text' ) );
transfer_check( $kept['description'] === 'Our text', 'A shop manager cannot change the description customers read.' );
$kept = WC_Gateway_MMGWC_Transfer::keep_account_fields( $new, array() );
transfer_check( ! isset( $kept['merchant_number'] ), 'A shop manager cannot set a first merchant number.' );
$test_admin = true;
$kept = WC_Gateway_MMGWC_Transfer::keep_account_fields( $new, $old );
transfer_check( $kept['merchant_number'] === '6660000', 'An administrator can change the merchant number.' );

// The admin box shows the number paid to at the time of the order, not today's setting.
$test_options['woocommerce_mmg_transfer_settings']['merchant_number'] = '6005555';
ob_start();
WC_Gateway_MMGWC_Transfer::admin_details( $test_orders[110] );
$box = (string) ob_get_clean();
transfer_check( strpos( $box, '6001234' ) !== false && strpos( $box, '6005555' ) === false, 'The admin box shows the merchant number saved on the order.' );

if ( $failures ) {
	exit( 1 );
}
echo "Transfer gateway tests passed\n";
