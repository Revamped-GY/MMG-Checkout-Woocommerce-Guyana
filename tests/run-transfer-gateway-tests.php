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

	public $meta_saves = 0;

	public function save_meta_data() {
		$this->meta_saves++;
	}

	public function delete_meta_data( $key ) {
		unset( $this->meta[ $key ] );
	}

	public function add_order_note( $note ) {
		$this->notes[] = $note;
	}

	// Like WooCommerce: a status change is held in the object's changes until save(), save() runs the
	// before-save hook on this same object, then the status hooks (here release_claim) after it is written.
	public $date_paid = null;
	public $date_completed = null;
	private $saved_status = null;
	private $saved_dates = null;

	// Like WooCommerce: set_status stamps the paid date once and the completed date every time.
	public function set_status( $status, $note = '' ) {
		if ( $this->saved_status === null ) {
			$this->saved_status = $this->status;
			$this->saved_dates = array( 'date_paid' => $this->date_paid, 'date_completed' => $this->date_completed );
		}
		$this->status = $status;
		if ( $note !== '' && $note !== false ) {
			$this->notes[] = $note;
		}
		if ( in_array( $status, wc_get_is_paid_statuses(), true ) && $this->date_paid === null ) {
			$this->date_paid = 'now';
		}
		if ( $status === 'completed' ) {
			$this->date_completed = 'now';
		}
	}

	public function get_changes() {
		return $this->saved_status !== null && $this->saved_status !== $this->status ? array( 'status' => $this->status ) : array();
	}

	// The saved values, without the changes waiting for save().
	public function get_base_data() {
		$dates = $this->saved_dates ?? array( 'date_paid' => $this->date_paid, 'date_completed' => $this->date_completed );
		return array( 'status' => $this->saved_status ?? $this->status ) + $dates;
	}

	public function get_date_paid() {
		return $this->date_paid;
	}

	public function set_date_paid( $date ) {
		$this->date_paid = $date;
	}

	public function set_date_completed( $date ) {
		$this->date_completed = $date;
	}

	public function save() {
		if ( class_exists( 'WC_Gateway_MMGWC_Transfer' ) ) {
			WC_Gateway_MMGWC_Transfer::reclaim_before_save( $this );
		}
		$from = $this->saved_status;
		$this->saved_status = null;
		$this->saved_dates = null;
		if ( $from !== null && $from !== $this->status && class_exists( 'WC_Gateway_MMGWC_Transfer' ) ) {
			if ( in_array( $this->status, array( 'cancelled', 'failed' ), true ) ) {
				WC_Gateway_MMGWC_Transfer::release_claim( $this->id );
			}
			if ( $GLOBALS['test_race_after_write'] ) {
				$race = $GLOBALS['test_race_after_write'];
				$GLOBALS['test_race_after_write'] = null;
				$race();
			}
			WC_Gateway_MMGWC_Transfer::confirm_after_save( $this->id, $from, $this->status, $this );
		}
	}

	public function update_status( $status, $note = '' ) {
		$this->set_status( $status );
		$this->notes[] = $note;
		$this->save();
	}

	public function has_status( $status ) {
		return in_array( $this->status, (array) $status, true );
	}

	public function get_payment_method() {
		return $this->method;
	}

	public function get_status() {
		return $this->status;
	}

	public function get_currency() {
		return $this->currency;
	}

	public function get_total() {
		return $this->total;
	}
}

final class MMGWC_Logger { public static function __callStatic( $level, $args ) {} }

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

	public static $race = null;

	public static function replace_reserved_value( string $key, string $old_value, string $new_value ): bool {
		if ( self::$race ) {
			$race = self::$race;
			self::$race = null;
			$race();
		}
		if ( ( self::$store[ $key ] ?? null ) !== $old_value ) {
			return false;
		}
		self::$store[ $key ] = $new_value;
		return true;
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

	// Like the real one: the stored order, not the copy the caller holds.
	public static function fresh_order( int $order_id ) {
		global $test_unsaved;
		$order = wc_get_order( $order_id );
		if ( $order && ! empty( $test_unsaved ) ) {
			$order = clone $order;
			$order->meta = array();
		}
		return $order;
	}
}

final class MMGWC_Initiated_Payments {
	public static function order_is_gone( int $order_id ): bool {
		return ! isset( $GLOBALS['test_orders'][ $order_id ] ) && ! $GLOBALS['test_database_fault'];
	}
}

$test_database_fault = false;
$test_options = array();
$test_orders = array();
$test_stale = array();
$test_notices = array();
$test_logged_in = true;
$test_admin = true;

function get_option( $key, $default = false ) {
	global $test_options;
	return $test_options[ $key ] ?? $default;
}
$test_actions = array();
$test_race_after_write = null;
$test_ignore_meta = false;
$test_rest = false;
class WP_Post {
	public $post_type;
	public function __construct( string $type ) {
		$this->post_type = $type;
	}
}
final class Test_WooCommerce {
	public $cart = null;
	public function is_rest_api_request() {
		return $GLOBALS['test_rest'];
	}
}
function WC() {
	static $wc = null;
	return $wc ?? ( $wc = new Test_WooCommerce() );
}
function add_action( $hook, $callback, ...$args ) {
	$GLOBALS['test_actions'][ $hook ][] = $callback;
	return true;
}
function add_filter( $hook, $callback, ...$args ) {
	$GLOBALS['test_actions'][ $hook ][] = $callback;
	return true;
}
function apply_filters( $hook, $value ) {
	return $value;
}
function wc_get_order( $id ) {
	global $test_orders, $test_stale;
	if ( isset( $test_stale[ (int) $id ] ) ) {
		$stale = $test_stale[ (int) $id ];
		unset( $test_stale[ (int) $id ] );
		return $stale;
	}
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
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_url( $url ) {
	return (string) $url;
}
function wc_get_is_paid_statuses() {
	return array( 'processing', 'completed', 'shipped' );
}
function wc_get_order_statuses() {
	return array( 'wc-pending' => 'Pending', 'wc-on-hold' => 'On hold', 'wc-processing' => 'Processing', 'wc-completed' => 'Completed', 'wc-cancelled' => 'Cancelled', 'wc-failed' => 'Failed' );
}
// Finds orders by one meta key whose value is in a list, like WooCommerce's order query: "any" leaves out the bin,
// a status list matches "wc-" statuses and "trash", values compare as text without regard to case, "limit" applies.
function wc_get_orders( $args ) {
	global $test_orders, $test_ignore_meta;
	// Like classic order storage: meta_key, meta_value and meta_compare filter; meta_query is ignored.
	$clause = isset( $args['meta_key'] ) && ! $test_ignore_meta ? array( 'key' => $args['meta_key'], 'value' => (array) $args['meta_value'] ) : null;
	$wanted = $clause ? array_map( 'strtolower', array_map( 'strval', $clause['value'] ) ) : array();
	$ids = array();
	foreach ( $test_orders as $id => $order ) {
		$status = $order->status === 'trash' ? 'trash' : 'wc-' . $order->status;
		if ( $args['status'] === 'any' ? $status === 'trash' : ! in_array( $status, (array) $args['status'], true ) ) {
			continue;
		}
		$value = $clause ? $order->get_meta( $clause['key'] ) : '';
		if ( ! $clause || ( $value !== '' && in_array( strtolower( (string) $value ), $wanted, true ) ) ) {
			$ids[] = $id;
		}
	}
	return array_slice( $ids, 0, (int) ( $args['limit'] ?? 10 ) );
}

require dirname( __DIR__ ) . '/includes/class-mmgwc-transaction-claim.php';
require dirname( __DIR__ ) . '/includes/class-wc-gateway-mmgwc-transfer.php';

$failures = 0;
function transfer_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		$failures++;
		echo "FAIL: $message\n";
	}
}
function claim_owner( string $txn ): string {
	return MMGWC_Atomic_Option::$store[ MMGWC_Transaction_Claim::key( $txn ) ] ?? '';
}
function pay( $gateway, int $order_id, string $txn, array $extra = array() ): string {
	global $test_orders, $test_notices;
	if ( ! isset( $test_orders[ $order_id ] ) ) {
		$test_orders[ $order_id ] = new WC_Order( $order_id );
	}
	$test_notices = array();
	$_POST = array( 'mmgwc_transfer_txn' => $txn ) + $extra + array( 'mmgwc_transfer_to' => WC_Gateway_MMGWC_Transfer::merchant_number() );
	return $gateway->process_payment( $order_id )['result'];
}

// Transaction IDs are numbers; separators copied from a receipt are removed.
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_transaction_id( ' 1234 5678 ' ) === '12345678', 'Spaces are removed.' );
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_transaction_id( '#1234-5678.90/1' ) === '12345678901', 'Hyphens, dots, slashes and # are removed.' );
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_transaction_id( '0012345678' ) === '0012345678', 'Leading zeros are kept for display.' );
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_transaction_id( 'MP12345678' ) === '', 'Letters are refused, as MMG IDs are numbers.' );
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_transaction_id( '12345' ) === '', 'Five digits is too short.' );
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_transaction_id( str_repeat( '9', 41 ) ) === '', 'More than 40 digits is refused.' );
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_transaction_id( '<script>1234567' ) === '', 'Markup is refused.' );
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_payer( '+592 600-1234' ) === '5926001234', 'A payer number keeps its digits.' );
transfer_check( WC_Gateway_MMGWC_Transfer::normalise_payer( '12345' ) === '', 'A short payer number is refused.' );
transfer_check( MMGWC_Transaction_Claim::key( '0123-456 789' ) === MMGWC_Transaction_Claim::key( '123456789' ), 'The shared claim ignores separators and leading zeros.' );
transfer_check( MMGWC_Transaction_Claim::key( '123456789' ) !== MMGWC_Transaction_Claim::key( '123456780' ), 'Different IDs have different claims.' );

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
$test_rest = true;
transfer_check( ! $gateway->is_available(), 'Hidden from the block checkout (Store API).' );
$test_rest = false;
transfer_check( strpos( $gateway->get_icon(), 'mmgwc-gateway-icon' ) === false, 'No icon without a logo address.' );

// Checkout validation.
$_POST = array( 'mmgwc_transfer_txn' => 'abc' );
transfer_check( $gateway->validate_fields() === false, 'A short transaction ID fails validation.' );
$_POST = array( 'mmgwc_transfer_txn' => '12345678', 'mmgwc_transfer_payer' => '12' );
transfer_check( $gateway->validate_fields() === false, 'A malformed payer number fails validation.' );
$_POST = array( 'mmgwc_transfer_txn' => '12345678', 'mmgwc_transfer_payer' => '' );
transfer_check( $gateway->validate_fields() === true, 'A valid ID with no payer passes.' );
$_POST = array( 'mmgwc_transfer_txn' => array( '12345678' ) );
transfer_check( $gateway->validate_fields() === false, 'A list instead of text fails validation.' );

// Placing the order puts it on hold with the ID, a masked payer and the merchant number paid to.
transfer_check( pay( $gateway, 101, '1234 5678', array( 'mmgwc_transfer_payer' => '6009876', 'mmgwc_transfer_to' => '6001234' ) ) === 'success', 'The order is accepted.' );
$order = $test_orders[101];
transfer_check( $order->status === 'on-hold', 'The order waits on hold for staff.' );
transfer_check( $order->get_meta( WC_Gateway_MMGWC_Transfer::META_TXN_ID ) === '12345678', 'The transaction ID is saved without spaces.' );
transfer_check( claim_owner( '12345678' ) === '101', 'The order holds the shared claim.' );
transfer_check( $order->get_meta( WC_Gateway_MMGWC_Transfer::META_PAYER_HINT ) === '***9876', 'Only the last four digits of the payer are kept.' );
transfer_check( strpos( implode( ' ', $order->notes ), '6009876' ) === false, 'The full payer number is not in the order note.' );
transfer_check( strpos( implode( ' ', $order->notes ), '6001234' ) !== false, 'The note names the merchant number to check.' );
transfer_check( strpos( implode( ' ', $order->notes ), '$6,000' ) !== false, 'The note shows the amount as plain text.' );
transfer_check( $order->get_meta( WC_Gateway_MMGWC_Transfer::META_MERCHANT_NUMBER ) === '6001234', 'The merchant number paid to is saved on the order.' );
transfer_check( ! isset( MMGWC_Atomic_Option::$store['mmgwc_transfer_order_lock_101'] ), 'The order lock is released.' );

// Layer 1, the shared claim on its own: order 101's data no longer shows the ID, so only the claim can refuse it.
$order->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = 'hidden';
foreach ( array( '12345678', '1234-5678', '0012345678' ) as $spelling ) {
	transfer_check( pay( $gateway, 102, $spelling ) === 'failure', "The shared claim refuses $spelling." );
}
transfer_check( $test_orders[102]->status === 'pending', 'The refused order is not put on hold.' );
$order->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '12345678';

// Layer 2, the order search on its own: an order paid before the shared claim existed carries the ID but no claim.
$test_orders[120] = new WC_Order( 120 );
$test_orders[120]->method = 'mmg_checkout';
$test_orders[120]->status = 'processing';
foreach ( array( '_mmg_processed_transaction_id', '_mmg_transaction_id', '_mmg_review_transaction_id' ) as $key ) {
	$test_orders[120]->meta = array( $key => '987654321' );
	transfer_check( pay( $gateway, 121, '0987654321' ) === 'failure', "An ID saved in $key on an MMG Checkout order is refused." );
}
transfer_check( claim_owner( '987654321' ) === '', 'A refused ID is not claimed.' );
$test_orders[120]->status = 'trash';
transfer_check( pay( $gateway, 121, '987654321' ) === 'failure', 'An ID on a binned MMG Checkout order is refused.' );
$test_orders[122] = new WC_Order( 122 );
$test_orders[122]->status = 'processing';
$test_orders[122]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '00555666777';
transfer_check( pay( $gateway, 123, '555666777' ) === 'failure', 'An ID on an older transfer order without a claim is refused.' );

// An MMG Checkout payment that took the shared claim first blocks a transfer order, and the other way round.
$test_orders[130] = new WC_Order( 130 );
$test_orders[130]->method = 'mmg_checkout';
$test_orders[130]->status = 'processing';
MMGWC_Atomic_Option::$store[ MMGWC_Transaction_Claim::key( '444555666' ) ] = '130';
transfer_check( pay( $gateway, 131, '444555666' ) === 'failure', 'An ID claimed by MMG Checkout is refused.' );
transfer_check( strpos( (string) end( $test_orders[130]->notes ), 'order #131 entered MMG transaction ID 444555666' ) !== false, 'The order holding the ID is warned about the refused order.' );
transfer_check( strpos( (string) end( $test_orders[131]->notes ), 'which order #130 holds' ) !== false, 'The refused order says which order holds the ID.' );
$notes_before = count( $test_orders[130]->notes );
pay( $gateway, 131, '444555666' );
transfer_check( count( $test_orders[130]->notes ) === $notes_before, 'A customer trying again adds no more notes to the holding order.' );
// A claim left by an order that no longer exists does not block the ID.
MMGWC_Atomic_Option::$store[ MMGWC_Transaction_Claim::key( '444555777' ) ] = '139';
transfer_check( pay( $gateway, 138, '444555777' ) === 'success' && claim_owner( '444555777' ) === '138', 'A claim left by a deleted order is taken over.' );
// An order that cannot be read for a moment is not a deleted order.
MMGWC_Atomic_Option::$store[ MMGWC_Transaction_Claim::key( '444555889' ) ] = '139';
$test_database_fault = true;
transfer_check( pay( $gateway, 990, '444555889' ) === 'failure' && claim_owner( '444555889' ) === '139', 'A database fault does not pass the ID of an order to another one.' );
$test_database_fault = false;
// The merchant number must come with the order, so the "number changed" check cannot be skipped.
$test_notices = array();
$test_orders[137] = new WC_Order( 137 );
$_POST = array( 'mmgwc_transfer_txn' => '444555888' );
transfer_check( $gateway->process_payment( 137 )['result'] === 'failure' && claim_owner( '444555888' ) === '', 'An order without the merchant number shown is refused.' );
transfer_check( pay( $gateway, 132, '333444555' ) === 'success', 'A new ID is accepted.' );
transfer_check( ! MMGWC_Transaction_Claim::reserve( '0333-444-555', 133 ), 'MMG Checkout cannot claim an ID a transfer order holds.' );

// A second request for the same order waits for the first, and a request that loses the race changes nothing.
$test_orders[140] = new WC_Order( 140 );
MMGWC_Atomic_Option::$store['mmgwc_transfer_order_lock_140'] = 'held by another request';
transfer_check( pay( $gateway, 140, '140140140' ) === 'failure', 'A second request for the same order is refused while the first runs.' );
transfer_check( claim_owner( '140140140' ) === '', 'The refused request claims nothing.' );
unset( MMGWC_Atomic_Option::$store['mmgwc_transfer_order_lock_140'] );
// The first load returns a copy from before another request placed the order; the stored order is on hold.
$test_stale[141] = new WC_Order( 141 );
$test_orders[141] = new WC_Order( 141 );
$test_orders[141]->status = 'on-hold';
$test_orders[141]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '141141141';
$_POST = array( 'mmgwc_transfer_txn' => '141999999' );
transfer_check( $gateway->process_payment( 141 )['result'] === 'success', 'An order placed a moment ago by another request returns to the thank-you page.' );
transfer_check( $test_orders[141]->get_meta( WC_Gateway_MMGWC_Transfer::META_TXN_ID ) === '141141141' && claim_owner( '141999999' ) === '', 'The late request does not replace the ID or claim another.' );

// The merchant number changed after the page was shown.
transfer_check( pay( $gateway, 150, '150150150', array( 'mmgwc_transfer_to' => '6000000' ) ) === 'failure', 'A changed merchant number stops the order.' );
transfer_check( strpos( implode( ' ', $test_notices ), 'changed while you were paying' ) !== false, 'The customer is told the number changed.' );

// The merchant number is compared by its digits.
transfer_check( pay( $gateway, 151, '151151151', array( 'mmgwc_transfer_to' => '600-1234' ) ) === 'success', 'The same merchant number written with a hyphen is accepted.' );

// A payment MMG confirmed takes the claim from a transfer order that typed the same ID.
$test_orders[152] = new WC_Order( 152 );
$test_orders[152]->status = 'processing';
$test_orders[152]->method = 'mmg_checkout';
transfer_check( MMGWC_Transaction_Claim::take_from_transfer_order( '0151151151', 152 ) === true, 'A confirmed payment takes the claim from a transfer order.' );
transfer_check( claim_owner( '151151151' ) === '152', 'The confirmed order now holds the claim.' );
transfer_check( strpos( (string) end( $test_orders[151]->notes ), 'paid order #152' ) !== false, 'The transfer order gets a note naming the confirmed order.' );
transfer_check( $test_orders[151]->status === 'on-hold', 'The transfer order stays on hold.' );
transfer_check( MMGWC_Transaction_Claim::take_from_transfer_order( '151151151', 153 ) === false, 'A claim held by a confirmed order is never taken.' );

// The transfer order that lost its ID cannot be marked paid, from on-hold or into a custom paid status.
foreach ( array( 'processing', 'completed', 'shipped' ) as $paid_status ) {
	$notes_before = count( $test_orders[151]->notes );
	$test_orders[151]->update_status( $paid_status );
	transfer_check( $test_orders[151]->status === 'on-hold', "An on-hold order whose ID paid another order stays on hold when set to $paid_status." );
	transfer_check( strpos( implode( ' ', array_slice( $test_orders[151]->notes, $notes_before ) ), 'also used on order #152' ) !== false, "Staff are told why ($paid_status)." );
	transfer_check( $test_orders[151]->date_paid === null && $test_orders[151]->date_completed === null, "The order kept on hold gets no paid or completed date ($paid_status)." );
}
transfer_check( claim_owner( '151151151' ) === '152', 'The confirmed order keeps the claim.' );

// A transfer order already marked Processing goes back on hold when a confirmed payment takes its ID, and stays there.
$test_orders[180] = new WC_Order( 180 );
$test_orders[180]->status = 'processing';
$test_orders[180]->date_paid = 'earlier';
$test_orders[180]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '180180180';
MMGWC_Transaction_Claim::reserve( '180180180', 180 );
$test_orders[181] = new WC_Order( 181 );
$test_orders[181]->method = 'mmg_checkout';
transfer_check( MMGWC_Transaction_Claim::take_from_transfer_order( '180180180', 181 ) && claim_owner( '180180180' ) === '181', 'A confirmed payment takes the ID from a Processing transfer order.' );
transfer_check( $test_orders[180]->status === 'on-hold' && strpos( (string) end( $test_orders[180]->notes ), 'paid order #181' ) !== false, 'The Processing transfer order goes on hold with a note.' );
$test_orders[180]->update_status( 'completed' );
transfer_check( $test_orders[180]->status === 'on-hold' && $test_orders[180]->date_paid === 'earlier' && $test_orders[180]->date_completed === null, 'Completing it keeps it on hold with its saved dates.' );

// A completed order that was cancelled and reopened after its ID was reused keeps its saved dates.
$test_orders[185] = new WC_Order( 185 );
$test_orders[185]->status = 'completed';
$test_orders[185]->date_paid = 'paid-earlier';
$test_orders[185]->date_completed = 'completed-earlier';
$test_orders[185]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '185185185';
MMGWC_Transaction_Claim::reserve( '185185185', 185 );
$test_orders[185]->update_status( 'cancelled' );
$test_orders[186] = new WC_Order( 186 );
$test_orders[186]->method = 'mmg_checkout';
MMGWC_Transaction_Claim::reserve( '185185185', 186 );
$test_orders[185]->update_status( 'completed' );
transfer_check( $test_orders[185]->status === 'cancelled' && $test_orders[185]->date_completed === 'completed-earlier' && $test_orders[185]->date_paid === 'paid-earlier', 'A cancelled order refused a paid status keeps its status and its saved paid and completed dates.' );

// The claim moves on when a cancelled holder frees it between the read and the swap.
$test_orders[187] = new WC_Order( 187 );
$test_orders[187]->status = 'on-hold';
$test_orders[187]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '187187187';
MMGWC_Transaction_Claim::reserve( '187187187', 187 );
MMGWC_Atomic_Option::$race = function () {
	unset( MMGWC_Atomic_Option::$store[ MMGWC_Transaction_Claim::key( '187187187' ) ] );
};
transfer_check( MMGWC_Transaction_Claim::take_from_transfer_order( '187187187', 188 ) && claim_owner( '187187187' ) === '188', 'A claim freed during the swap is taken on the next try.' );
transfer_check( $test_orders[187]->notes === array(), 'The order that freed it gets no note.' );

// Deleting a transfer order frees its ID.
$test_orders[189] = new WC_Order( 189 );
$test_orders[189]->status = 'on-hold';
$test_orders[189]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '189189189';
MMGWC_Transaction_Claim::reserve( '189189189', 189 );
WC_Gateway_MMGWC_Transfer::init();
WC_Gateway_MMGWC_Transfer::release_claim_on_delete( 189 );
transfer_check( claim_owner( '189189189' ) === '', 'A deleted transfer order frees its ID.' );
MMGWC_Transaction_Claim::reserve( '189189189', 189 );
WC_Gateway_MMGWC_Transfer::release_claim_for_post( 189, new WP_Post( 'page' ) );
transfer_check( claim_owner( '189189189' ) === '189', 'Deleting another kind of post frees nothing.' );
transfer_check( in_array( array( 'WC_Gateway_MMGWC_Transfer', 'release_claim_for_post' ), $test_actions['before_delete_post'] ?? array(), true ), 'Release also runs when classic order storage deletes the order post.' );
WC_Gateway_MMGWC_Transfer::release_claim_for_post( 189, new WP_Post( 'shop_order' ) );
transfer_check( claim_owner( '189189189' ) === '', 'Emptying the bin with classic order storage frees the ID.' );

// A paid order keeps its ID after it is deleted; the next order to use it gets a warning.
$test_orders[190] = new WC_Order( 190 );
$test_orders[190]->status = 'completed';
$test_orders[190]->date_paid = 'earlier';
$test_orders[190]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '190190190';
MMGWC_Transaction_Claim::reserve( '190190190', 190 );
WC_Gateway_MMGWC_Transfer::release_claim_for_post( 190, new WP_Post( 'shop_order' ) );
WC_Gateway_MMGWC_Transfer::release_claim_on_delete( 190 );
transfer_check( claim_owner( '190190190' ) === '190', 'Deleting a paid order keeps its claim.' );
unset( $test_orders[190] );
transfer_check( pay( $gateway, 201, '190190190' ) === 'success' && claim_owner( '190190190' ) === '201', 'A new order can use the ID of a deleted paid order.' );
transfer_check( strpos( implode( ' ', $test_orders[201]->notes ), 'used on order #190, which has since been deleted and may have been paid' ) !== false, 'It gets a warning to check the payment date.' );
transfer_check( in_array( array( 'WC_Gateway_MMGWC_Transfer', 'release_claim_on_delete' ), $test_actions['woocommerce_before_delete_order'] ?? array(), true ), 'HPOS deletion checks whether the order was paid.' );

// Staff mark a held order paid after the order that took its ID was paid and deleted: warned first, then allowed.
$test_orders[204] = new WC_Order( 204 );
$test_orders[204]->status = 'on-hold';
$test_orders[204]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '204204204';
MMGWC_Atomic_Option::$store[ MMGWC_Transaction_Claim::key( '204204204' ) ] = '205';
$test_orders[204]->update_status( 'processing' );
transfer_check( $test_orders[204]->status === 'on-hold' && strpos( (string) end( $test_orders[204]->notes ), 'order #205, which has since been deleted and may have been paid' ) !== false, 'Marking it paid is refused once, with a warning about the deleted order.' );
transfer_check( claim_owner( '204204204' ) === '204', 'The order now holds the ID.' );
$test_orders[204]->update_status( 'processing' );
transfer_check( $test_orders[204]->status === 'processing', 'Staff can then mark it paid.' );

// The same, when the ID passes to an order that is then deleted while staff save: put back on hold with the warning.
$test_orders[208] = new WC_Order( 208 );
$test_orders[208]->status = 'on-hold';
$test_orders[208]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '208208208';
MMGWC_Transaction_Claim::reserve( '208208208', 208 );
$test_race_after_write = function () {
	MMGWC_Atomic_Option::$store[ MMGWC_Transaction_Claim::key( '208208208' ) ] = '209';
};
$test_orders[208]->update_status( 'processing' );
transfer_check( $test_orders[208]->status === 'on-hold' && strpos( (string) end( $test_orders[208]->notes ), 'order #209, which has since been deleted and may have been paid' ) !== false, 'An order whose ID passed to a since-deleted order during the save goes back on hold with a warning.' );

// payment_complete() records no payment for a transfer order whose ID another order holds.
$test_orders[206] = new WC_Order( 206 );
$test_orders[206]->status = 'on-hold';
$test_orders[206]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '206206206';
$test_orders[207] = new WC_Order( 207 );
$test_orders[207]->method = 'mmg_checkout';
MMGWC_Transaction_Claim::reserve( '206206206', 207 );
$valid = array( 'on-hold', 'pending', 'failed', 'cancelled' );
transfer_check( WC_Gateway_MMGWC_Transfer::payment_complete_statuses( $valid, $test_orders[206] ) === array(), 'payment_complete() is refused while another order holds the ID.' );
transfer_check( strpos( (string) end( $test_orders[206]->notes ), 'Payment not recorded' ) === 0, 'Staff are told why.' );
$notes_before = count( $test_orders[206]->notes );
WC_Gateway_MMGWC_Transfer::payment_complete_statuses( $valid, $test_orders[206] );
transfer_check( count( $test_orders[206]->notes ) === $notes_before, 'A retried call adds no more notes.' );
transfer_check( $test_orders[206]->meta_saves === 1, 'The note is recorded on the order once.' );
$test_orders[212] = new WC_Order( 212 );
$test_orders[212]->method = 'mmg_checkout';
MMGWC_Transaction_Claim::release( '206206206', 207 );
MMGWC_Transaction_Claim::reserve( '206206206', 212 );
WC_Gateway_MMGWC_Transfer::payment_complete_statuses( $valid, $test_orders[206] );
transfer_check( count( $test_orders[206]->notes ) === $notes_before + 1 && strpos( (string) end( $test_orders[206]->notes ), 'order #212' ) !== false, 'A different order holding the ID gets its own note.' );
MMGWC_Transaction_Claim::release( '206206206', 212 );
MMGWC_Transaction_Claim::reserve( '206206206', 207 );
transfer_check( WC_Gateway_MMGWC_Transfer::payment_complete_statuses( $valid, $test_orders[207] ) === $valid, 'Other payment methods are not affected.' );
MMGWC_Transaction_Claim::release( '206206206', 207 );
MMGWC_Transaction_Claim::reserve( '206206206', 206 );
transfer_check( WC_Gateway_MMGWC_Transfer::payment_complete_statuses( $valid, $test_orders[206] ) === $valid, 'The order holding its own ID can be paid.' );
// A deleted paid order's ID: the first payment_complete() takes it with a warning and records nothing, the next goes through.
$test_orders[210] = new WC_Order( 210 );
$test_orders[210]->status = 'on-hold';
$test_orders[210]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '210210210';
MMGWC_Atomic_Option::$store[ MMGWC_Transaction_Claim::key( '210210210' ) ] = '211';
transfer_check( WC_Gateway_MMGWC_Transfer::payment_complete_statuses( $valid, $test_orders[210] ) === array() && strpos( (string) end( $test_orders[210]->notes ), 'order #211, which has since been deleted and may have been paid' ) !== false, 'payment_complete() for a deleted paid order\'s ID is refused once with a warning.' );
transfer_check( claim_owner( '210210210' ) === '210' && WC_Gateway_MMGWC_Transfer::payment_complete_statuses( $valid, $test_orders[210] ) === $valid, 'The next call goes through.' );
transfer_check( in_array( array( 'WC_Gateway_MMGWC_Transfer', 'payment_complete_statuses' ), $test_actions['woocommerce_valid_order_statuses_for_payment_complete'] ?? array(), true ), 'The filter is registered.' );

// A takeover leaves an order that is not marked paid where it is, and only adds a note.
foreach ( array( 'cancelled', 'refunded', 'trash' ) as $i => $holder_status ) {
	$hid = 191 + $i;
	$htx = '19' . $hid . '19' . $hid;
	$test_orders[ $hid ] = new WC_Order( $hid );
	$test_orders[ $hid ]->status = $holder_status;
	$test_orders[ $hid ]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = $htx;
	MMGWC_Transaction_Claim::reserve( $htx, $hid );
	transfer_check( MMGWC_Transaction_Claim::take_from_transfer_order( $htx, 199 ) && $test_orders[ $hid ]->status === $holder_status && strpos( (string) end( $test_orders[ $hid ]->notes ), 'paid order #199' ) !== false, "A $holder_status transfer order keeps its status and gets a note when its ID is taken." );
}

// Staff saved the transfer order as Processing after a takeover read it: the takeover decides on the stored order.
$test_orders[202] = new WC_Order( 202 );
$test_orders[202]->status = 'processing';
$test_orders[202]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '202202202';
MMGWC_Transaction_Claim::reserve( '202202202', 202 );
$test_stale[202] = clone $test_orders[202];
$test_stale[202]->status = 'on-hold';
transfer_check( MMGWC_Transaction_Claim::take_from_transfer_order( '202202202', 203 ) && $test_orders[202]->status === 'on-hold', 'A transfer order saved as Processing just before the takeover goes back on hold.' );

// Staff changed a transfer order's payment method: it still frees its ID, and a confirmed payment can still take it.
$test_orders[195] = new WC_Order( 195 );
$test_orders[195]->status = 'on-hold';
$test_orders[195]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '195195195';
MMGWC_Transaction_Claim::reserve( '195195195', 195 );
$test_orders[195]->method = 'cod';
transfer_check( MMGWC_Transaction_Claim::take_from_transfer_order( '195195195', 196 ) && claim_owner( '195195195' ) === '196', 'A confirmed payment takes the ID from a transfer order switched to another method.' );
MMGWC_Transaction_Claim::release( '195195195', 196 );
MMGWC_Transaction_Claim::reserve( '195195195', 195 );
$test_orders[195]->update_status( 'cancelled' );
transfer_check( claim_owner( '195195195' ) === '', 'Cancelling it frees its ID.' );
$test_orders[194] = new WC_Order( 194 );
$test_orders[194]->method = 'mmg_checkout';
$test_orders[194]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '194194194';
MMGWC_Transaction_Claim::reserve( '194194199', 194 );
transfer_check( MMGWC_Transaction_Claim::take_from_transfer_order( '194194199', 197 ) === false, 'An order that recorded a different ID is not treated as its transfer order.' );

// A confirmed payment that takes the ID while staff save the order as Processing puts it straight back on hold.
$test_orders[198] = new WC_Order( 198 );
$test_orders[198]->status = 'on-hold';
$test_orders[198]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '198198198';
MMGWC_Transaction_Claim::reserve( '198198198', 198 );
$test_orders[200] = new WC_Order( 200 );
$test_orders[200]->method = 'mmg_checkout';
$test_race_after_write = function () {
	MMGWC_Atomic_Option::$store[ MMGWC_Transaction_Claim::key( '198198198' ) ] = '200';
};
$test_orders[198]->update_status( 'processing' );
transfer_check( $test_orders[198]->status === 'on-hold' && strpos( (string) end( $test_orders[198]->notes ), 'used on order #200' ) !== false, 'An order that lost its ID during the save goes back on hold.' );
transfer_check( in_array( array( 'WC_Gateway_MMGWC_Transfer', 'confirm_after_save' ), $test_actions['woocommerce_order_status_changed'] ?? array(), true ), 'The check runs after every status change WooCommerce saves.' );

// A store or plugin that ignores the meta filter returns unrelated orders: refuse rather than guess.
$test_ignore_meta = true;
transfer_check( pay( $gateway, 165, '165165165' ) === 'failure' && claim_owner( '165165165' ) === '', 'Unrelated orders from an ignored filter refuse the ID instead of matching it.' );
transfer_check( $test_orders[165]->notes === array(), 'No unrelated order is named as the holder.' );
$test_ignore_meta = false;
transfer_check( pay( $gateway, 165, '165165165' ) === 'success', 'The same ID is accepted when the search works.' );

// Wrong currency on the order.
$test_orders[160] = new WC_Order( 160 );
$test_orders[160]->currency = 'USD';
transfer_check( pay( $gateway, 160, '160160160' ) === 'failure', 'A non-GYD order is refused.' );

// Cancelling frees the ID; a new order that uses it gets a note about the cancelled one.
$test_orders[101]->update_status( 'cancelled' );
transfer_check( claim_owner( '12345678' ) === '', 'A cancelled order frees its transaction ID.' );
transfer_check( pay( $gateway, 102, '12345678' ) === 'success', 'The freed ID can pay another order.' );
transfer_check( strpos( implode( ' ', $test_orders[102]->notes ), 'also entered on order #101' ) !== false, 'The new order names the cancelled order that used the ID.' );

// Reopening the cancelled order while order 102 holds the ID puts it back on hold and notes both orders.
$test_orders[101]->update_status( 'processing' );
transfer_check( $test_orders[101]->status === 'cancelled' && strpos( (string) end( $test_orders[101]->notes ), 'Not marked paid.' ) === 0, 'A cancelled order whose ID was reused stays cancelled when staff mark it paid.' );
transfer_check( strpos( (string) end( $test_orders[101]->notes ), 'also used on order #102' ) !== false, 'The reopened order says which order holds the ID.' );
transfer_check( strpos( (string) end( $test_orders[102]->notes ), 'also entered on order #101' ) !== false, 'The other order gets a warning too.' );
transfer_check( claim_owner( '12345678' ) === '102', 'The claim stays with the order that holds it.' );
transfer_check( $test_orders[101]->date_paid === null, 'The order kept on hold is not marked paid.' );

// Reopening when the ID is free takes the claim back, from failed and by way of pending.
$test_orders[101]->update_status( 'cancelled' );
transfer_check( claim_owner( '12345678' ) === '102', 'Cancelling an order that never held the claim leaves it alone.' );
$test_orders[102]->update_status( 'failed' );
transfer_check( claim_owner( '12345678' ) === '', 'A failed order frees its ID.' );
$notes_before = count( $test_orders[102]->notes );
$test_orders[102]->update_status( 'on-hold' );
transfer_check( claim_owner( '12345678' ) === '102' && count( $test_orders[102]->notes ) === $notes_before + 1, 'A failed order moved to on-hold takes its ID back without a warning.' );
$test_orders[102]->update_status( 'cancelled' );
$test_orders[102]->update_status( 'pending' );
$test_orders[102]->update_status( 'processing' );
transfer_check( claim_owner( '12345678' ) === '102' && $test_orders[102]->status === 'processing', 'An order reopened by way of pending takes its ID back.' );

// Another payment method's order is never touched.
$store_before = MMGWC_Atomic_Option::$store;
$test_orders[170] = new WC_Order( 170 );
$test_orders[170]->method = 'bacs';
$test_orders[170]->meta[ WC_Gateway_MMGWC_Transfer::META_TXN_ID ] = '12345678';
$test_orders[170]->update_status( 'cancelled' );
$test_orders[170]->update_status( 'processing' );
transfer_check( MMGWC_Atomic_Option::$store === $store_before, 'Other payment methods do not release or take claims.' );

// WooCommerce can fail to save an order without an error.
$test_unsaved = true;
transfer_check( pay( $gateway, 190, '555666001' ) === 'failure' && claim_owner( '555666001' ) === '', 'An order that was not saved is refused and its ID stays free.' );
$test_unsaved = false;
transfer_check( pay( $gateway, 191, '555666001' ) === 'success', 'The same ID works on the next try.' );

// Only administrators change the merchant number, the name, the title and the description.
$old = array( 'enabled' => 'yes', 'merchant_number' => '6001234', 'merchant_name' => 'Test Shop', 'title' => 'Pay by MMG transfer', 'description' => 'Our text' );
$new = array( 'enabled' => 'no', 'merchant_number' => '6660000', 'merchant_name' => 'Someone', 'title' => 'Pay 6660000', 'description' => 'Send to 6660000 instead' );
$test_admin = false;
$kept = WC_Gateway_MMGWC_Transfer::keep_account_fields( $new, $old );
transfer_check( $kept['merchant_number'] === '6001234' && $kept['merchant_name'] === 'Test Shop', 'A shop manager cannot change the merchant number or name.' );
transfer_check( $kept['title'] === 'Pay by MMG transfer' && $kept['description'] === 'Our text', 'A shop manager cannot change the title or description customers read.' );
transfer_check( $kept['enabled'] === 'no', 'A shop manager can still turn the method off.' );
$kept = WC_Gateway_MMGWC_Transfer::keep_account_fields( $new, array() );
transfer_check( ! isset( $kept['merchant_number'] ), 'A shop manager cannot set a first merchant number.' );
$test_admin = true;
$kept = WC_Gateway_MMGWC_Transfer::keep_account_fields( $new, $old );
transfer_check( $kept['merchant_number'] === '6660000' && $kept['title'] === 'Pay 6660000', 'An administrator can change them.' );

// The admin box shows the number paid to at the time of the order, and today's number for older orders.
$test_options['woocommerce_mmg_transfer_settings']['merchant_number'] = '6005555';
ob_start();
WC_Gateway_MMGWC_Transfer::admin_details( $test_orders[132] );
$box = (string) ob_get_clean();
transfer_check( strpos( $box, '6001234' ) !== false && strpos( $box, '6005555' ) === false, 'The admin box shows the merchant number saved on the order.' );
unset( $test_orders[132]->meta[ WC_Gateway_MMGWC_Transfer::META_MERCHANT_NUMBER ] );
ob_start();
WC_Gateway_MMGWC_Transfer::admin_details( $test_orders[132] );
transfer_check( strpos( (string) ob_get_clean(), '6005555' ) !== false, 'Without a saved number the admin box shows the current one.' );

if ( $failures ) {
	exit( 1 );
}
echo "Transfer gateway tests passed\n";
