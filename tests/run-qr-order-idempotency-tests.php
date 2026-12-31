<?php
/**
 * Which order a QR link opens, for one customer and for many.
 * Usage: php tests/run-qr-order-idempotency-tests.php
 */
require __DIR__ . '/support/store.php';

$failures = 0;
function check( $condition, string $name ): void {
	global $failures;
	if ( ! $condition ) {
		$failures++;
		echo "FAIL: {$name}\n";
	}
}

boot();
$T->products = array( 10 => array() );

function link_for( string $one_time ): string {
	global $T;
	$T->orders = $T->transients = array();
	$_COOKIE = array();
	return MMGWC_QR_Payments::create_template( array( 'type' => 'product', 'product_id' => 10, 'qty' => 1, 'label' => 'Tea', 'one_time' => $one_time, 'order_id' => 0, 'expires_at' => time() + DAY_IN_SECONDS ), DAY_IN_SECONDS );
}
/** The order that a visitor gets. The visitor's cookie is kept between visits. */
function visit( string $token, string $visitor = '' ): int {
	static $cookies = array();
	$_COOKIE = $cookies[ $token . $visitor ] ?? array();
	$order = MMGWC_QR_Payments::maybe_create_checkout_order_for_token( $token, (array) get_transient( 'mmgwc_qr_tpl_' . $token ), 600 );
	if ( $visitor !== '' ) {
		$cookies[ $token . $visitor ] = $_COOKIE;
	}
	return $order ? $order->get_id() : 0;
}
function set( int $order_id, string $status ): void { wc_get_order( $order_id )->update_status( $status ); }
/** Move the last use of every order back. */
function wait( int $seconds ): void {
	global $T;
	foreach ( $T->orders as $id => $row ) {
		$T->orders[ $id ]['meta'][ MMGWC_META_QR_USED_AT ] -= $seconds;
	}
}

// A link that takes many payments.
$token = link_for( 'no' );
$ann = visit( $token, 'ann' );
$bob = visit( $token, 'bob' );
check( $ann > 0 && $bob > 0 && $ann !== $bob, 'Two customers who open the link before either pays have their own orders' );
check( visit( $token, 'ann' ) === $ann && visit( $token, 'bob' ) === $bob && count( $T->orders ) === 2, 'Each of them comes back to their own order' );
set( $ann, 'failed' );
check( visit( $token, 'ann' ) === $ann, 'A failed payment can be tried again on the same order' );
wc_get_order( $ann )->payment_complete( '1' );
check( ! in_array( visit( $token, 'ann' ), array( 0, $ann, $bob ), true ), 'A customer who paid gets a new order for the next payment' );
set( $bob, 'on-hold' );
check( ! in_array( visit( $token, 'bob' ), array( 0, $bob ), true ), 'A payment that staff still check does not block its customer' );

$token = link_for( 'no' );
$first = visit( $token, 'ann' );
wait( HOUR_IN_SECONDS - 60 );
check( visit( $token, 'bob' ) !== $first, 'An order opened less than an hour ago stays with its customer' );
visit( $token, 'ann' );
wait( 120 );
check( visit( $token, 'flo' ) !== $first, 'Opening the link again keeps the order for another hour' );
wait( HOUR_IN_SECONDS );
$T->orders[ $first ]['meta']['_mmgwc_last_checkout_url_at'] = time() - 60;
check( visit( $token, 'cy' ) !== $first, 'An order whose MMG page was opened again stays with its customer' );
$T->orders[ $first ]['meta'] = array( MMGWC_META_QR_USED_AT => time() - 2 * HOUR_IN_SECONDS, '_mmgwc_last_checkout_url_at' => time() - 2 * HOUR_IN_SECONDS );
$order = wc_get_order( $first );
$clear = new ReflectionMethod( 'WC_Gateway_MMGWC', 'clear_checkout_session_meta' );
$clear->setAccessible( true );
$clear->invoke( WC()->payment_gateways()->payment_gateways()['mmg_checkout'], $order );
$order->save();
check( visit( $token, 'cy' ) !== $first, 'A customer who comes back from MMG without paying keeps the order' );
$T->orders[ $first ]['meta'] = array( MMGWC_META_REVIEW_TXN_ID => '5' );
check( visit( $token, 'di' ) !== $first, 'An order with a payment to review does not go to another customer' );
$T->orders[ $first ]['meta'] = array();
$T->orders[ $first ]['customer'] = 7;
check( visit( $token, 'ed' ) === $first && $T->orders[ $first ]['customer'] === 0, 'An order nobody used for an hour goes to the next customer, without the account of the first' );
check( ! in_array( visit( $token, 'ann' ), array( 0, $first ), true ), 'Its first customer then gets a new order' );

// Two customers at the same moment: the second one read the link before the first one had an order.
foreach ( array( 'no', 'yes' ) as $one_time ) {
	$token = link_for( $one_time );
	$before = get_transient( 'mmgwc_qr_tpl_' . $token );
	$ann = visit( $token, 'ann' );
	$T->stale[ 'mmgwc_qr_tpl_' . $token ] = $before;
	$bob = visit( $token, 'bob' );
	check( $bob > 0 && ( $ann === $bob ) === ( $one_time === 'yes' ) && visit( $token, 'ann' ) === $ann, "A link read before another customer's order was saved is read again (one payment: {$one_time})" );
}

$token = link_for( 'no' );
for ( $i = 0; $i < 100; $i++ ) {
	$last = visit( $token );
}
check( count( $T->orders ) === 20 && $last > 0, 'Requests without a cookie cannot create more than 20 open orders' );
$count = count( $T->transients[ 'mmgwc_qr_tpl_' . $token ]['open_orders'] );
$wpdb->rows['mmgwc_hosted_callback_queue_present'] = 'yes';
$wpdb->rows[ 'mmgwc_hosted_callback_' . str_repeat( 'a', 64 ) ] = json_encode( array( 'order_id' => $last ) );
check( ! in_array( visit( $token ), array( 0, $last ), true ), 'At the limit, an order whose payment is being checked is not shared' );
unset( $wpdb->rows[ 'mmgwc_hosted_callback_' . str_repeat( 'a', 64 ) ] );
wc_get_order( $last )->payment_complete( '2' );
check( ! in_array( visit( $token, 'ann' ), array( 0, $last ), true ) && $count === 20, 'After a payment there is room for a new order' );

$lock = ( new ReflectionClassConstant( 'MMGWC_QR_Payments', 'ORDER_LOCK_PREFIX' ) )->getValue() . hash( 'sha256', $token );
$owner = MMGWC_Atomic_Option::acquire_lock( $lock, 30 );
check( visit( $token, 'bob' ) === 0 && visit( $token, 'ann' ) > 0, 'While an order is being made a new customer waits, and a customer with an order gets it' );
MMGWC_Atomic_Option::release_lock( $lock, $owner );

// A link that takes one payment.
$token = link_for( 'yes' );
$order = visit( $token, 'ann' );
check( visit( $token, 'bob' ) === $order && $_COOKIE === array(), 'Everyone who opens a one-payment link gets the same order, without a cookie' );
$T->orders[ $order ]['customer'] = 7;
check( visit( $token, 'bob' ) === $order && $T->orders[ $order ]['customer'] === 0, 'An unpaid order opened by one customer can be paid by the next person' );
set( $order, 'cancelled' );
$next = visit( $token, 'ann' );
check( $next > 0 && $next !== $order, 'A cancelled payment does not close the link' );
wc_get_order( $next )->payment_complete( '3' );
check( visit( $token, 'bob' ) === $next, 'A paid one-payment link makes no second order' );
set( $next, 'refunded' );
check( visit( $token, 'bob' ) === $next && count( $T->orders ) === 2, 'A refund does not open it again' );
check( strpos( MMGWC_QR_Payments::public_link( $token ), $token ) !== false, 'The printed link holds the token and no order' );

// A store that empties its cache keeps its printed links.
$read = new ReflectionMethod( 'MMGWC_QR_Payments', 'get_template' );
$read->setAccessible( true );
$token = link_for( 'no' );
$ann = visit( $token, 'ann' );
$T->transients = array();
check( is_array( $read->invoke( null, $token ) ) && visit( $token, 'ann' ) === $ann, 'A link and its open orders outlive an emptied cache' );
$option = 'mmgwc_qr_link_' . $token;
$saved = $wpdb->rows[ $option ];
$T->transients = array();
$index = $wpdb->rows['mmgwc_qr_templates_index'];
$wpdb->rows['mmgwc_qr_templates_index'] = array();
check( $read->invoke( null, $token ) === false, 'A saved link that is not in the list does not open' );
$wpdb->rows['mmgwc_qr_templates_index'] = $index;
do_action( 'mmgwc_rotate_logs' );
check( isset( $wpdb->rows[ $option ] ), 'The daily clean-up keeps an open link' );
$wpdb->rows[ $option ]['expires_at'] = time() - 1;
check( $read->invoke( null, $token ) === false, 'An expired link does not open' );
do_action( 'mmgwc_rotate_logs' );
check( ! isset( $wpdb->rows[ $option ] ), 'The daily clean-up deletes an expired link' );
$T->transients[ 'mmgwc_qr_tpl_' . $token ] = $saved;
MMGWC_QR_Payments::save_cached_links();
check( $wpdb->rows[ $option ] === $saved, 'An update saves the links that an earlier version kept in the cache only' );

// Staff delete a link while an order is made for it.
$raced = link_for( 'no' );
$deleted = false;
add_action( 'woocommerce_before_order_object_save', static function () use ( $raced, &$deleted ) {
	if ( ! $deleted ) {
		$deleted = true;
		MMGWC_QR_Payments::delete_template( $raced );
	}
} );
visit( $raced, 'ann' );
check( $deleted && $read->invoke( null, $raced, true ) === false && ! isset( $wpdb->rows[ 'mmgwc_qr_link_' . $raced ] ), 'A link deleted while an order is made for it does not come back' );

MMGWC_QR_Payments::delete_template( $token );
check( ! isset( $wpdb->rows[ $option ] ), 'Deleting a link deletes its saved copy' );
check( visit( $token ) === 0 && get_transient( 'mmgwc_qr_tpl_' . $token ) === false, 'A deleted link stays deleted' );

echo $failures ? "{$failures} QR order tests failed.\n" : "All QR order tests passed.\n";
exit( $failures ? 1 : 0 );
