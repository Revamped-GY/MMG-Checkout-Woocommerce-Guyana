<?php
/**
 * Payments from start to finish on the MMG payment page and through app approval.
 * Usage: php tests/run-payment-completion-tests.php
 */
require __DIR__ . '/support/store.php';

$failures = 0;
function check( $condition, string $name ): void {
	global $failures, $T;
	if ( ! $condition ) {
		$failures++;
		echo "FAIL: {$name}\n";
	}
}
final class Cut_Off extends Error {}

boot( array_merge( API, array( 'live_api_credit_account_id' => '6000001', 'status_success_physical' => 'completed' ) ) );
$paid_amount = '500.00';
$cut_off = false;
$sign_in = 200;
$lookup_status = 'successful';
$T->http = static function ( $url ) {
	global $cut_off, $disk, $T, $wpdb, $paid_amount, $sign_in, $lookup_status;
	if ( strpos( $url, 'e-commerce-login' ) !== false ) {
		return array( 'code' => $sign_in, 'body' => $sign_in === 200 ? '{"access_token":"t","expires_in":120}' : '{"statusCode":"102","message":"INVALID_CREDENTIALS"}' );
	}
	if ( $cut_off ) {
		// What the database holds at the moment the process ends.
		$disk = array( $T->orders, $wpdb->rows, $T->cron );
		throw new Cut_Off();
	}
	if ( strpos( $url, 'transactionId=' ) === false ) {
		return array( 'code' => 200, 'body' => '{"status":"pending","objectReference":"777"}' );
	}
	$id = preg_replace( '/.*transactionId=/', '', $url );
	return array( 'code' => 200, 'body' => json_encode( array( 'transactionStatus' => $lookup_status, 'transactionReference' => $id, 'amount' => $paid_amount, 'currency' => 'GYD', 'creditParty' => array( array( 'key' => 'accountid', 'value' => '6000001' ) ) ) ) );
};
function restart_from_disk(): void {
	global $disk, $T, $wpdb;
	list( $T->orders, $wpdb->rows, $T->cron ) = $disk;
}
function queue_keys(): array { global $wpdb; return array_values( preg_grep( '/^mmgwc_hosted_callback_[a-f0-9]{64}$/', array_keys( $wpdb->rows ) ) ); }
function jobs( string $hook ): array { global $T; return array_values( array_filter( $T->cron, static function ( $job ) use ( $hook ) { return $job[1] === $hook; } ) ); }
function status( int $id ): string { global $T; return $T->orders[ $id ]['status']; }
function notes( int $id ): string { global $T; return implode( "\n", $T->orders[ $id ]['notes'] ); }
function hosted_order( int $id ): string {
	global $T, $gateway;
	WC_Order::make( $id );
	$gateway->process_payment( $id );
	return (string) ( $T->orders[ $id ]['meta']['_mmg_merchant_transaction_id'] ?? '' );
}

// The paid status setting applies before anything loads the gateways, as in a scheduled job.
check( apply_filters( 'woocommerce_payment_complete_order_status', 'processing', 90, WC_Order::make( 90, array( 'method' => 'mmg_initiated' ) ) ) === 'completed', 'The paid status setting applies in the background' );

$gateway = WC()->payment_gateways()->payment_gateways()['mmg_checkout'];

$session = hosted_order( 1 );
check( $session !== '', 'Checkout opens an MMG session' );
$gateway->handle_mmg_response_for_order( wc_get_order( 1 ), callback( $session, '1000001' ) );
check( status( 1 ) === 'completed', 'A verified MMG payment completes the order' );
check( queue_keys() === array() && jobs( 'mmgwc_process_hosted_callback' ) === array(), 'A settled payment leaves nothing queued' );
check( substr_count( (string) end( $T->emails ), '1000001' ) === 1, 'The email names the MMG transaction once' );
$notes = count( $T->orders[1]['notes'] );
$gateway->handle_mmg_response_for_order( wc_get_order( 1 ), callback( $session, '1000001' ) );
$gateway->handle_mmg_response_for_order( wc_get_order( 1 ), callback( $session, '', '1', 'Failed' ) );
check( status( 1 ) === 'completed', 'A repeat and a late failure leave a paid order alone' );
check( count( $T->orders[1]['notes'] ) === $notes + 1, 'The repeat adds no note' );

$session = hosted_order( 2 );
$cut_off = true;
try {
	$gateway->handle_mmg_response_for_order( wc_get_order( 2 ), callback( $session, '1000002' ) );
} catch ( Cut_Off $e ) {
	restart_from_disk();
}
$cut_off = false;
check( status( 2 ) === 'pending' && count( queue_keys() ) === 1, 'A payment cut off during the check stays queued' );
check( apply_filters( 'woocommerce_cancel_unpaid_order', true, wc_get_order( 2 ) ) === false, 'WooCommerce does not cancel an order with a queued payment' );
$wpdb->rows['mmgwc_payment_verify_lock_2'] = ( time() - 700 ) . '|old';
do_action( 'mmgwc_process_hosted_callback', queue_keys()[0] );
check( status( 2 ) === 'completed' && queue_keys() === array(), 'The background check completes it' );
check( apply_filters( 'woocommerce_cancel_unpaid_order', true, WC_Order::make( 91 ) ) === true, 'WooCommerce still cancels an unpaid order' );

$session = hosted_order( 3 );
$paid_amount = '499.00';
$gateway->handle_mmg_response_for_order( wc_get_order( 3 ), callback( $session, '1000003' ) );
check( status( 3 ) === 'on-hold' && strpos( notes( 3 ), 'amount_mismatch' ) !== false, 'A payment of another amount is held for the store' );
$gateway->handle_mmg_response_for_order( wc_get_order( 3 ), callback( $session, '', '1', 'Failed' ) );
check( status( 3 ) === 'on-hold', 'A later failure does not release the held order' );
$paid_amount = '500.00';
$verify = new ReflectionMethod( 'MMGWC_Admin', 'verify_and_complete_order' );
$verify->setAccessible( true );
$verify->invoke( null, 3, '1000003' );
check( status( 3 ) === 'completed', 'Staff can still verify the held order' );

$session = hosted_order( 4 );
$gateway->handle_mmg_response_for_order( wc_get_order( 4 ), callback( $session, '1000004', '1', 'Insufficient funds' ) );
$order = wc_get_order( 4 );
$order->set_payment_method( 'cod', 'Cash on delivery' );
$order->save();
$order->update_status( 'processing' );
check( strpos( (string) end( $T->emails ), '1000004' ) === false, 'The ID of a failed attempt is not shown on an order paid another way' );

// What the customer takes to the MMG payment page.
function sent_to_mmg( string $url ): array {
	global $wpdb;
	parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
	$message = json_decode( MMGWC_Crypto::decrypt_oaep_sha256( MMGWC_Crypto::base64url_decode( $query['token'] ), MMGWC_Settings::get( 'live_private_key' ) ), true );
	return array( $message, $query );
}
WC_Order::make( 20, array( 'total' => 1234.5 ) );
$url = $gateway->process_payment( 20 )['redirect'];
list( $message, $query ) = sent_to_mmg( $url );
check( $message['amount'] === '1234.50' && $message['merchantId'] === '6000001' && $message['productDescription'] === 'Order #20' && $message['secretKey'] === 's', 'MMG gets the amount, the merchant and the order' );
check( $message['merchantTransactionId'] === $T->orders[20]['meta']['_mmg_merchant_transaction_id'] && abs( time() - (int) $message['requestInitiationTime'] ) < 60, 'MMG gets the session that the order remembers' );
check( strpos( $url, 'https://' ) === 0 && $query['merchantId'] === '6000001' && $query['X-Client-ID'] === 'c', 'The address names the merchant and the client' );
check( $gateway->process_payment( 20 )['redirect'] === $url, 'A double click opens the same MMG session' );
$T->orders[20]['total'] = 2000.0;
$changed = $gateway->process_payment( 20 )['redirect'];
check( sent_to_mmg( $changed )[0]['amount'] === '2000' && sent_to_mmg( $changed )[0]['merchantTransactionId'] !== $message['merchantTransactionId'], 'A changed total opens a new session with the new amount' );
$T->orders[20]['meta']['_mmgwc_last_checkout_url_at'] -= 60;
check( sent_to_mmg( $gateway->process_payment( 20 )['redirect'] )[0]['merchantTransactionId'] !== sent_to_mmg( $changed )[0]['merchantTransactionId'], 'A later try opens a new session, because MMG refuses a used one' );

// The payment of this order was typed on an MMG transfer order that staff marked paid. The request that finds this out is cut off.
WC_Order::make( 30, array( 'method' => 'mmg_transfer', 'meta' => array( '_mmg_transfer_transaction_id' => '1000030' ) ) );
MMGWC_Transaction_Claim::reserve( '1000030', 30 );
$T->orders[30]['status'] = 'processing';
$session = hosted_order( 31 );
$cut_save = true;
add_action( 'woocommerce_before_order_object_save', static function ( $order ) {
	global $cut_save, $disk, $T, $wpdb;
	if ( $cut_save && $order->get_id() === 30 ) {
		$disk = array( $T->orders, $wpdb->rows, $T->cron );
		throw new Cut_Off();
	}
}, 1 );
try {
	$gateway->handle_mmg_response_for_order( wc_get_order( 31 ), callback( $session, '1000030' ) );
} catch ( Cut_Off $e ) {
	restart_from_disk();
}
$cut_save = false;
check( MMGWC_Transaction_Claim::owner( '1000030' ) === 31 && status( 30 ) === 'processing' && status( 31 ) === 'pending', 'The request is cut off after it took the transaction and before it stopped the transfer order' );
$wpdb->rows['mmgwc_payment_verify_lock_31'] = ( time() - 700 ) . '|old';
foreach ( queue_keys() as $key ) {
	do_action( 'mmgwc_process_hosted_callback', $key );
}
check( status( 31 ) === 'completed' && status( 30 ) === 'on-hold' && substr_count( notes( 30 ), 'paid order #31' ) === 1, 'The background check pays the order and holds the transfer order' );
$open_takeovers = static function (): int {
	global $wpdb;
	return count( preg_grep( '/^mmgwc_claim_takeover_/', array_keys( $wpdb->rows ) ) );
};
check( $open_takeovers() === 0, 'Nothing is left to finish' );

// The same, but the transfer order cannot be saved.
WC_Order::make( 32, array( 'method' => 'mmg_transfer', 'status' => 'processing', 'meta' => array( '_mmg_transfer_transaction_id' => '1000032' ) ) );
MMGWC_Transaction_Claim::reserve( '1000032', 32 );
$unsaved = 32;
add_action( 'woocommerce_before_order_object_save', static function ( $order ) {
	global $T, $unsaved;
	$T->fail_save = $order->get_id() === $unsaved;
}, 1 );
$session = hosted_order( 33 );
$gateway->handle_mmg_response_for_order( wc_get_order( 33 ), callback( $session, '1000032' ) );
check( status( 33 ) === 'completed' && status( 32 ) === 'processing' && $open_takeovers() === 1, 'A transfer order that could not be put on hold is remembered' );
$unsaved = 0;
do_action( 'mmgwc_rotate_logs' );
check( status( 32 ) === 'on-hold' && $open_takeovers() === 0, 'The daily job puts it on hold' );
$T->orders[32]['status'] = 'processing';
do_action( 'mmgwc_rotate_logs' );
check( status( 32 ) === 'processing', 'An order that staff released later is left alone' );

// Staff gave the transfer order another transaction ID before the hold was finished.
WC_Order::make( 34, array( 'method' => 'mmg_transfer', 'status' => 'processing', 'meta' => array( '_mmg_transfer_transaction_id' => '1000099' ) ) );
$takeover = 'mmgwc_claim_takeover_' . hash( 'sha256', '1000034' );
$wpdb->rows[ $takeover ] = '34>35';
MMGWC_Transaction_Claim::finish_takeover( '1000034', 35 );
check( status( 34 ) === 'processing' && notes( 34 ) === '' && $open_takeovers() === 0, 'An order with a new transaction ID is not put on hold' );

// The transfer order cannot be read while MMG reports the payment.
WC_Order::make( 36, array( 'method' => 'mmg_transfer', 'status' => 'processing', 'meta' => array( '_mmg_transfer_transaction_id' => '1000036' ) ) );
MMGWC_Transaction_Claim::reserve( '1000036', 36 );
$session = hosted_order( 37 );
$unread = $T->orders[36];
unset( $T->orders[36] );
$wpdb->last_error = 'Lost connection';
try {
	$gateway->handle_mmg_response_for_order( wc_get_order( 37 ), callback( $session, '1000036' ) );
} catch ( RuntimeException $e ) {
	unset( $e );
}
check( status( 37 ) === 'pending' && count( queue_keys() ) === 1, 'A payment is checked again when the order that holds its ID cannot be read' );
$wpdb->last_error = '';
$T->orders[36] = $unread;
do_action( 'mmgwc_process_hosted_callback', queue_keys()[0] );
check( status( 37 ) === 'completed' && status( 36 ) === 'on-hold' && queue_keys() === array(), 'The next check pays the order' );

// A payment MMG confirmed never stays pending, where WooCommerce cancels it or the customer pays again.
$session = hosted_order( 7 );
$refuse_paid = true;
add_filter( 'woocommerce_payment_complete_order_status', static function ( $status ) { global $refuse_paid; return $refuse_paid ? 'pending' : $status; }, 99 );
$gateway->handle_mmg_response_for_order( wc_get_order( 7 ), callback( $session, '1000007' ) );
check( status( 7 ) === 'on-hold', 'A verified payment that WooCommerce does not record as paid holds the order' );
$refuse_paid = false;
foreach ( array( '0' => 'on-hold', '2' => 'pending' ) as $code => $status ) {
	$session = hosted_order( 8 );
	$method = new ReflectionMethod( 'WC_Gateway_MMGWC', 'mark_hosted_callback_processing_review' );
	$method->setAccessible( true );
	$method->invoke( null, 8, callback( $session, '1000008', (string) $code ) );
	check( status( 8 ) === $status, "After the last failed try, a callback with code {$code} leaves the order {$status}" );
}

foreach ( array( array( '0', 'live', 1 ), array( '2', 'live', 0 ), array( '0', 'sandbox', 0 ) ) as list( $code, $mode, $listed ) ) {
	$session = hosted_order( 6 );
	unset( $T->orders[6], $wpdb->rows['mmgwc_payments_without_order'] );
	$gateway->queue_unresolved_mmg_response( array( '_mmgwc_decrypted_mode' => $mode ) + callback( $session, '1000006', $code ) );
	for ( $run = 0; $run < 30 && queue_keys() !== array(); $run++ ) {
		do_action( 'mmgwc_process_hosted_callback', queue_keys()[0] );
	}
	check( queue_keys() === array(), "A callback (code {$code}, {$mode}) for a deleted order stops being checked" );
	check( count( $wpdb->rows['mmgwc_payments_without_order'] ?? array() ) === $listed, "Only money taken for a deleted order is listed (code {$code}, {$mode})" );
}

// App approval.
WC_Order::make( 10, array( 'method' => 'mmg_initiated' ) );
$started = MMGWC_Initiated_Payments::start( wc_get_order( 10 ), '6123456' );
check( is_array( $started ) && status( 10 ) === 'on-hold', 'An approval request holds the order' );
$T->orders[10]['meta']['_mmg_initiated_next_check_at'] = 0;
$state = MMGWC_Initiated_Payments::check_order( 10, false, true );
check( $state['state'] === 'paid' && status( 10 ) === 'completed', 'An approved request completes the order' );
MMGWC_Initiated_Payments::check_order( 10, false, true );
check( substr_count( notes( 10 ), 'Payment via' ) === 1, 'A second check does not pay the order again' );

WC_Order::make( 11, array( 'method' => 'mmg_initiated' ) );
$T->transients = array();
MMGWC_Initiated_Payments::start( wc_get_order( 11 ), '6123457' );
$lookup_status = 'declined';
$state = MMGWC_Initiated_Payments::check_order( 11, false, true );
check( $state['state'] === 'failed' && status( 11 ) === 'failed', 'A declined request fails the order' );
$lookup_status = 'successful';

WC_Order::make( 12, array( 'method' => 'mmg_initiated' ) );
$cut_off = true;
try {
	MMGWC_Initiated_Payments::start( wc_get_order( 12 ), '6123458' );
} catch ( Throwable $e ) {
	unset( $e );
}
restart_from_disk();
$cut_off = false;
check( count( array_filter( jobs( 'mmgwc_check_initiated_payment' ), static function ( $job ) { return $job[2] === array( 12 ); } ) ) === 1, 'A request cut off while it is sent has a check scheduled' );
check( MMGWC_Initiated_Payments::check_order( 12 )['state'] === 'pending', 'The sender still holds the order' );
$wpdb->rows['mmgwc_payment_verify_lock_12'] = ( time() - 700 ) . '|old';
check( MMGWC_Initiated_Payments::check_order( 12, false, true )['state'] === 'review' && strpos( notes( 12 ), 'interrupted' ) !== false, 'Afterwards the store is asked to review it' );

// The order that holds the transaction ID of an approved request cannot be read.
WC_Order::make( 13, array( 'method' => 'mmg_initiated' ) );
$T->transients = array();
MMGWC_Initiated_Payments::start( wc_get_order( 13 ), '6123459' );
$T->orders[13]['meta']['_mmg_initiated_reference'] = '1000013';
MMGWC_Transaction_Claim::reserve( '1000013', 38 );
$check = static function (): string {
	global $wpdb;
	$wpdb->last_error = 'Lost connection';
	try {
		return MMGWC_Initiated_Payments::check_order( 13, false, true )['state'];
	} catch ( RuntimeException $e ) {
		return 'again';
	} finally {
		$wpdb->last_error = '';
	}
};
check( $check() === 'again' && isset( $wpdb->rows['mmgwc_initiated_pending_13'] ), 'The payment is checked again' );
$T->orders[13]['meta']['_mmg_initiated_expires_at'] = time() - 7 * DAY_IN_SECONDS;
check( $check() === 'review' && ! isset( $wpdb->rows['mmgwc_initiated_pending_13'] ) && strpos( notes( 13 ), 'could not be read' ) !== false, 'After the approval window staff are asked to review it' );

// The API sign-in.
$config = MMGWC_Settings::get_config( 'live' );
$problems = static function (): string { return implode( ' ', array_column( MMGWC_Settings_Page::approval_problems( 'live' ), 'text' ) ); };
$T->transients = array();
$sign_in = 401;
MMGWC_API::get_resource_token( $config );
$T->transients = array();
check( strpos( $problems(), 'refused the API sign-in' ) !== false, 'Settings keeps saying that MMG refused the sign-in' );
$sign_in = 200;
MMGWC_API::get_resource_token( $config );
check( $problems() === '', 'A successful sign-in clears it' );

// A store that sells in US dollars and offers app approval only.
$T->currency = 'USD';
$settings = $wpdb->rows['woocommerce_mmg_checkout_settings'];
$wpdb->rows['woocommerce_mmg_checkout_settings'] = array_merge( $settings, array( 'enabled' => 'no', 'currency_conversion' => 'yes' ) );
$wpdb->rows['mmgwc_fx_failed'] = array( 'usd' => time() );
$wpdb->rows['mmgwc_fx_last_good'] = array( 'usd' => array( 'rate' => 209.0, 'fetched_at' => time() - 2 * DAY_IN_SECONDS ) );
$shown = static function (): string { ob_start(); MMGWC_Admin::configuration_notice(); return (string) ob_get_clean(); };
check( strpos( $shown(), 'old exchange rate' ) !== false && $problems() === '', 'It is told about an old rate' );
$wpdb->rows['mmgwc_fx_last_good']['usd']['fetched_at'] -= 9 * DAY_IN_SECONDS;
check( strpos( $problems(), 'no recent exchange rate for USD' ) !== false && strpos( $shown(), 'Customers cannot use MMG app approval' ) !== false, 'It is told that customers cannot pay without a rate' );
$T->currency = 'GYD';
$wpdb->rows['woocommerce_mmg_checkout_settings'] = $settings;

if ( $failures > 0 ) {
	exit( 1 );
}
echo "Payment completion tests passed\n";
