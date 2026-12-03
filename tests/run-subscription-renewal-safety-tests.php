<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MMGWC_META_SUBSCRIPTION_RENEWAL', '_mmg_subscription_renewal' );
define( 'MMGWC_META_SUBSCRIPTION_ID', '_mmg_subscription_id' );
define( 'MMGWC_META_SUBSCRIPTION_RENEWAL_EXPIRES_AT', '_mmg_subscription_renewal_expires_at' );

define( 'MMGWC_META_INITIATED_STATUS', '_mmg_initiated_status' );
define( 'MMGWC_META_REVIEW_TXN_ID', '_mmg_review_transaction_id' );
define( 'MMGWC_META_INITIATED_REFERENCE', '_mmg_initiated_reference' );
define( 'MMGWC_META_VERIFICATION_STATUS', '_mmg_verification_status' );
define( 'HOUR_IN_SECONDS', 3600 );

final class MMGWC_Payment_Verifier {
	public static $busy = false;
	public static $held = 0;
	public static function acquire_order_lock( int $order_id ): bool {
		self::$held += self::$busy ? 0 : 1;
		return ! self::$busy;
	}
	public static function release_order_lock( int $order_id ): void {
		self::$held--;
	}
}

final class MMGWC_Payment_Context {
	public static function fresh_order( int $order_id ) {
		return $GLOBALS['renewal_test_orders'][ $order_id ] ?? false;
	}
}

function wc_get_order( int $order_id ) {
	return MMGWC_Payment_Context::fresh_order( $order_id );
}

function absint( $value ): int {
	return abs( (int) $value );
}

final class Renewal_Test_DB {
	public $prefix = 'wp_';
	public function prepare( string $query, ...$args ): string {
		return $query;
	}
	public function update( string $table, array $data, array $where ): int {
		$GLOBALS['renewal_test_subscription'] = array_merge( $GLOBALS['renewal_test_subscription'], $data );
		return 1;
	}
	public function get_row( string $query, string $format ) {
		return $GLOBALS['renewal_test_subscription'] ?? null;
	}
}

class WC_Order {}

final class Renewal_Test_Order extends WC_Order {
	public $notes = array();
	private $id;
	private $meta;
	private $status;

	public function __construct( int $id, array $meta, string $status = 'pending' ) {
		$this->id = $id;
		$this->meta = $meta;
		$this->status = $status;
	}

	public function is_paid(): bool {
		return in_array( $this->status, array( 'processing', 'completed' ), true );
	}

	public function get_status(): string {
		return $this->status;
	}

	public function add_order_note( string $note ): void {
		$this->notes[] = $note;
	}

	public function update_status( string $status, string $note = '' ): void {
		$this->status = $status;
	}

	public function get_id(): int {
		return $this->id;
	}

	public function get_meta( string $key ) {
		return $this->meta[ $key ] ?? '';
	}
}

$GLOBALS['wpdb'] = new Renewal_Test_DB();

require dirname( __DIR__ ) . '/includes/class-mmgwc-initiated-payments.php';
require dirname( __DIR__ ) . '/includes/class-mmgwc-subscriptions.php';

$tests = 0;
$failures = 0;
function renewal_safety_check( bool $condition, string $message ): void {
	global $tests, $failures;
	$tests++;
	if ( ! $condition ) {
		$failures++;
		fwrite( STDERR, "FAIL: {$message}\n" );
	}
}

$owns = new ReflectionMethod( MMGWC_Subscriptions::class, 'customer_owns_subscription' );
$owns->setAccessible( true );
renewal_safety_check( $owns->invoke( null, array( 'user_id' => 27 ), 27 ) === true, 'The owning signed-in customer can renew the subscription.' );
renewal_safety_check( $owns->invoke( null, array( 'user_id' => 27 ), 28 ) === false, 'A different customer cannot renew the subscription.' );
renewal_safety_check( $owns->invoke( null, array( 'user_id' => 0 ), 27 ) === false, 'A guest subscription cannot be modified through the signed-in customer action.' );
renewal_safety_check( $owns->invoke( null, array( 'user_id' => 27 ), 0 ) === false, 'An unauthenticated request cannot renew a subscription.' );

$active = new ReflectionMethod( MMGWC_Subscriptions::class, 'is_active_renewal_order' );
$active->setAccessible( true );
$GLOBALS['renewal_test_subscription'] = array( 'id' => 31, 'renewal_order_id' => 404 );
$valid_meta = array(
	MMGWC_META_SUBSCRIPTION_RENEWAL => 'yes',
	MMGWC_META_SUBSCRIPTION_ID => 31,
	MMGWC_META_SUBSCRIPTION_RENEWAL_EXPIRES_AT => time() + 300,
);
renewal_safety_check( $active->invoke( null, new Renewal_Test_Order( 404, $valid_meta ) ) === true, 'The current unexpired renewal order remains payable.' );
renewal_safety_check( $active->invoke( null, new Renewal_Test_Order( 405, $valid_meta ) ) === false, 'A replaced renewal order is no longer payable.' );
$expired_meta = $valid_meta;
$expired_meta[ MMGWC_META_SUBSCRIPTION_RENEWAL_EXPIRES_AT ] = time() - 1;
renewal_safety_check( $active->invoke( null, new Renewal_Test_Order( 404, $expired_meta ) ) === false, 'An expired renewal order is no longer payable.' );
$unrelated_meta = $valid_meta;
$unrelated_meta[ MMGWC_META_SUBSCRIPTION_RENEWAL ] = 'no';
renewal_safety_check( $active->invoke( null, new Renewal_Test_Order( 404, $unrelated_meta ) ) === false, 'An unrelated order cannot pass the renewal guard.' );

$close = new ReflectionMethod( MMGWC_Subscriptions::class, 'close_renewal_order' );
$close->setAccessible( true );
$close_cases = array(
	array( 'pending', array(), true, 'cancelled', 'An unpaid renewal order is closed.' ),
	array( 'failed', array( MMGWC_META_INITIATED_STATUS => 'declined' ), true, 'cancelled', 'A declined app approval does not keep the renewal order open.' ),
	array( 'on-hold', array( MMGWC_META_INITIATED_STATUS => 'pending' ), false, 'on-hold', 'A renewal that waits for an app approval is not replaced.' ),
	array( 'on-hold', array(), false, 'on-hold', 'A renewal that waits for a payment check is not replaced.' ),
	array( 'pending', array( MMGWC_META_INITIATED_STATUS => 'initiation_uncertain' ), false, 'pending', 'An approval request without a clear answer keeps the renewal order.' ),
	array( 'pending', array( MMGWC_META_INITIATED_STATUS => 'lookup_unavailable', MMGWC_META_INITIATED_REFERENCE => '77' ), false, 'pending', 'An approval request that could not be looked up keeps the renewal order.' ),
	array( 'failed', array( MMGWC_META_INITIATED_STATUS => 'expired', MMGWC_META_INITIATED_REFERENCE => '77' ), true, 'cancelled', 'An expired approval request does not keep the renewal order open.' ),
	array( 'pending', array( MMGWC_META_VERIFICATION_STATUS => 'failed:order_changed' ), false, 'pending', 'A hosted payment that failed verification keeps the renewal order.' ),
	array( 'pending', array( MMGWC_META_VERIFICATION_STATUS => 'review:sandbox_on_live' ), true, 'cancelled', 'A test payment does not keep the renewal order open.' ),
	array( 'pending', array( '_mmgwc_last_checkout_url_at' => time() - 120 ), false, 'pending', 'A renewal order is kept while the MMG page may be open.' ),
	array( 'pending', array( '_mmgwc_last_checkout_url_at' => time() - 7200 ), true, 'cancelled', 'An abandoned MMG page does not keep the renewal order open.' ),
	array( 'failed', array( MMGWC_META_REVIEW_TXN_ID => 'T1' ), false, 'failed', 'A payment that staff must review keeps the renewal order.' ),
	array( 'processing', array( MMGWC_META_INITIATED_STATUS => 'verification_failed' ), true, 'processing', 'A paid renewal order stays paid and does not block the next renewal.' ),
	array( 'cancelled', array( MMGWC_META_INITIATED_STATUS => 'pending' ), true, 'cancelled', 'An order that staff cancelled does not block the next renewal.' ),
);
foreach ( $close_cases as list( $status, $meta, $closed, $after, $message ) ) {
	$order = new Renewal_Test_Order( 404, $meta, $status );
	$GLOBALS['renewal_test_orders'] = array( 404 => $order );
	renewal_safety_check( $close->invoke( null, 404, 'note' ) === $closed && $order->get_status() === $after, $message );
}
$GLOBALS['renewal_test_orders'] = array( 404 => new Renewal_Test_Order( 404, array() ) );
MMGWC_Payment_Verifier::$busy = true;
renewal_safety_check( $close->invoke( null, 404, 'note' ) === false && $GLOBALS['renewal_test_orders'][404]->get_status() === 'pending', 'A renewal order is left alone while its payment is being processed.' );
MMGWC_Payment_Verifier::$busy = false;
renewal_safety_check( $close->invoke( null, 405, 'note' ) === true, 'A deleted renewal order does not block the next renewal.' );
renewal_safety_check( MMGWC_Payment_Verifier::$held === 0, 'The payment lock is released every time.' );

$settle = new ReflectionMethod( MMGWC_Subscriptions::class, 'close_other_renewal_order' );
$settle->setAccessible( true );
$settle_cases = array(
	array( 'pending', 'cancelled', 500, 0, 0, 'A late payment closes the newer renewal order.' ),
	array( 'on-hold', 'on-hold', 500, 0, 1, 'A newer renewal order that waits for a payment stops being the active one and staff get a note.' ),
	array( 'completed', 'completed', 404, 1, 0, 'Staff get a note when both renewal orders were paid.' ),
);
foreach ( $settle_cases as list( $status, $after, $active_id, $paid_notes, $other_notes, $message ) ) {
	$GLOBALS['renewal_test_subscription'] = array( 'id' => 31, 'renewal_order_id' => 404 );
	$other = new Renewal_Test_Order( 404, $valid_meta, $status );
	$paid = new Renewal_Test_Order( 500, $valid_meta, 'completed' );
	$GLOBALS['renewal_test_orders'] = array( 404 => $other, 500 => $paid );
	$settle->invoke( null, $paid );
	renewal_safety_check( $other->get_status() === $after && $GLOBALS['renewal_test_subscription']['renewal_order_id'] === $active_id && count( $paid->notes ) === $paid_notes && count( $other->notes ) === $other_notes, $message );
}

$subscriptions_source = file_get_contents( dirname( __DIR__ ) . '/includes/class-mmgwc-subscriptions.php' );
$account_source = file_get_contents( dirname( __DIR__ ) . '/includes/class-mmgwc-myaccount.php' );
$renewal_creation_source = '';
if ( is_string( $subscriptions_source ) ) {
	$renewal_creation_start = strpos( $subscriptions_source, 'private static function get_or_create_renewal_order' );
	$renewal_creation_end = strpos( $subscriptions_source, 'private static function reusable_renewal_order_id', $renewal_creation_start === false ? 0 : $renewal_creation_start );
	if ( $renewal_creation_start !== false && $renewal_creation_end !== false ) {
		$renewal_creation_source = substr( $subscriptions_source, $renewal_creation_start, $renewal_creation_end - $renewal_creation_start );
	}
}
renewal_safety_check( is_string( $subscriptions_source ) && strpos( $subscriptions_source, 'MMGWC_Atomic_Option::acquire_lock' ) !== false, 'Renewal creation uses an atomic owned lock.' );
renewal_safety_check( is_string( $subscriptions_source ) && strpos( $subscriptions_source, 'MMGWC_Atomic_Option::release_lock' ) !== false, 'Renewal creation releases only its owned lock.' );
renewal_safety_check( $renewal_creation_source !== '' && strpos( $renewal_creation_source, 'get_transient( $lock_key )' ) === false && strpos( $renewal_creation_source, 'set_transient( $lock_key' ) === false, 'Renewal creation no longer uses a race-prone transient lock.' );
renewal_safety_check( $renewal_creation_source !== '' && strpos( $renewal_creation_source, '! self::close_renewal_order( $previous_order_id' ) !== false, 'The previous renewal order is closed before a new one is created.' );
renewal_safety_check( is_string( $account_source ) && strpos( $account_source, '$render_action_form( \'renew\'' ) !== false, 'My Account renders renewal as a POST action.' );
renewal_safety_check( is_string( $account_source ) && strpos( $account_source, 'customer_get_renewal_payment_url' ) !== false, 'The renewal action enforces customer ownership before creating an order.' );

if ( $failures > 0 ) {
	fwrite( STDERR, "{$failures} of {$tests} subscription renewal safety tests failed.\n" );
	exit( 1 );
}

fwrite( STDOUT, "All {$tests} subscription renewal safety tests passed.\n" );
