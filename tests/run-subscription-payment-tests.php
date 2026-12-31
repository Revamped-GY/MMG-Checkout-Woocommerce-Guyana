<?php
/**
 * Subscription renewals from the reminder to the paid order.
 * Usage: php tests/run-subscription-payment-tests.php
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
$can_create_table = false;
function dbDelta() { global $wpdb, $can_create_table; $wpdb->table = $wpdb->table || $can_create_table; }

boot();
$T->products = array( 10 => array(), 20 => array(), 21 => array( 'parent' => 20 ) );
const ON = array( '_mmgwc_subscription_enabled' => 'yes' );

function days( int $days ): string { return gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . " {$days} days" ) ) . ' 00:00:00'; }
/** Start again with one subscriber for product 10. */
function subscriber( array $row = array() ): void {
	global $T, $wpdb;
	$T->orders = $T->mail = $T->transients = array();
	$T->post_meta = array( 10 => ON );
	$wpdb->subs = array( 1 => $row + array( 'id' => 1, 'user_id' => 7, 'email' => 'a@example.test', 'product_id' => 10, 'variation_id' => 0, 'quantity' => 1, 'status' => 'active', 'next_due' => days( 0 ), 'interval_type' => 'month', 'interval_count' => 1, 'reminders' => '7,1,0,-3', 'grace_days' => 3, 'lock_price' => 0, 'locked_unit_price' => null, 'last_order_id' => 0, 'last_txn_id' => '', 'renewal_order_id' => null, 'renewal_order_created_at' => null, 'attempts' => 0, 'missed_cycles' => 0, 'meta' => null, 'last_paid' => null, 'start_date' => null ) );
}
function remind(): int { global $wpdb; MMGWC_Subscriptions::send_reminder_now( 1 ); return (int) $wpdb->subs[1]['renewal_order_id']; }
function pay( int $order_id ): void { wc_get_order( $order_id )->payment_complete( '1' ); }
function sub( string $column ) { global $wpdb; return $wpdb->subs[1][ $column ]; }
function purchase( int $product_id, int $order_id = 50 ): void { WC_Order::make( $order_id, array( 'customer' => 7, 'items' => array( new WC_Order_Item_Product( $product_id, 5000 ) ) ) ); pay( $order_id ); }
$in_a_month = gmdate( 'Y-m-d', strtotime( '+1 month' ) );

// The reminder.
subscriber( array( 'next_due' => '2027-03-10 00:00:00' ) );
$wpdb->rows['mmgwc_subscriptions_settings'] = array( 'email_body' => '{due_date} {amount} {pay_link}' );
$renewal = remind();
check( $T->mail[0][2] === "March 10, 2027 \$5,000 https://shop.example/order-pay/{$renewal}/?pay_for_order=true&key=wc_order_{$renewal}", 'The reminder has the due date, the amount and a link that works in plain text' );

// The payment.
subscriber();
$order = remind();
pay( $order );
check( substr( sub( 'next_due' ), 0, 10 ) === $in_a_month && (int) sub( 'last_order_id' ) === $order, 'A paid renewal moves the due date' );
subscriber( array( 'next_due' => '2090-03-10 00:00:00' ) );
$order = remind();
pay( $order );
check( sub( 'next_due' ) === '2090-04-10 00:00:00', 'A renewal paid early keeps the days that were already paid for' );
$T->orders[ $order ]['meta']['_mmgwc_subscription_processed'] = '';
MMGWC_Subscriptions::handle_paid_order( $order );
check( sub( 'next_due' ) === '2090-04-10 00:00:00', 'The same renewal does not count twice' );
pay( remind() );
check( sub( 'next_due' ) === '2090-05-10 00:00:00', 'A second renewal adds a second period' );
$T->orders[ $order ]['meta']['_mmgwc_subscription_processed'] = '';
MMGWC_Subscriptions::handle_paid_order( $order );
check( sub( 'next_due' ) === '2090-05-10 00:00:00', 'An older renewal that is handled again after a newer one does not count twice' );
wc_get_order( $order )->update_status( 'refunded' );
check( sub( 'next_due' ) === '2090-05-10 00:00:00' && strpos( implode( $T->orders[ $order ]['notes'] ), 'due on March 10, 2090' ) !== false, 'A refund keeps the due date and tells staff the one before' );
purchase( 10 );
check( substr( sub( 'next_due' ), 0, 10 ) === $in_a_month, 'A new purchase starts from its payment day' );
subscriber( array( 'next_due' => days( -10 ) ) );
pay( remind() );
check( substr( sub( 'next_due' ), 0, 10 ) === $in_a_month, 'A renewal paid late starts from its payment day' );
foreach ( array( 'off' => array( 10 => array() ), 'deleted' => array() ) as $case => $products ) {
	subscriber();
	$order = remind();
	$T->post_meta = array();
	$all = $T->products;
	$T->products = $products;
	pay( $order );
	$T->products = $all;
	check( substr( sub( 'next_due' ), 0, 10 ) === $in_a_month && sub( 'status' ) === 'active', "A paid renewal counts when the product is {$case}" );
}
subscriber();
$order = remind();
$T->orders[ $order ]['items'][] = new WC_Order_Item_Product( 20, 900 );
$T->post_meta = array();
pay( $order );
check( count( $wpdb->subs ) === 1, 'Another product on a renewal order does not become a subscription' );
subscriber();
$wpdb->subs = array();
purchase( 20 );
check( $wpdb->subs === array(), 'An ordinary product does not become a subscription' );
$T->post_meta = array( 20 => ON );
purchase( 21, 51 );
check( (int) sub( 'product_id' ) === 20 && (int) sub( 'variation_id' ) === 21, 'A variation belongs to the subscription of its product' );

// Stopping after missed periods.
$wpdb->rows['mmgwc_subscriptions_settings'] = array( 'stop_after_cycles' => 1 );
foreach ( array( -1 => 'due', -20 => 'overdue', -32 => 'stopped' ) as $days => $status ) {
	subscriber( array( 'next_due' => days( $days ) ) );
	MMGWC_Subscriptions::run_cron();
	check( sub( 'status' ) === $status, 'With one missed period allowed, ' . abs( $days ) . " days late is {$status}" );
}
$wpdb->rows['mmgwc_subscriptions_settings'] = array();

// Cancelling.
subscriber();
$order = remind();
MMGWC_Subscriptions::update_status( 1, 'cancelled' );
check( $T->orders[ $order ]['status'] === 'cancelled' && ! MMGWC_Subscriptions::is_active_renewal_order( wc_get_order( $order ) ), 'Cancelling a subscription closes its open renewal' );
check( ! MMGWC_Subscriptions::send_reminder_now( 1 ) && count( $T->mail ) === 1, 'A cancelled subscription sends no reminder' );
MMGWC_Subscriptions::update_status( 1, 'active' );
$order = remind();
check( count( $T->mail ) === 2 && MMGWC_Subscriptions::is_active_renewal_order( wc_get_order( $order ) ), 'A resumed subscription can be paid again' );
$T->orders[ $order ]['meta']['_mmgwc_last_checkout_url_at'] = time();
MMGWC_Subscriptions::update_status( 1, 'cancelled' );
check( $T->orders[ $order ]['status'] === 'pending', 'A renewal the customer may be paying is not cancelled' );
pay( $order );
check( sub( 'status' ) === 'cancelled' && substr( sub( 'next_due' ), 0, 10 ) === $in_a_month && strpos( implode( $T->orders[ $order ]['notes'] ), 'stays cancelled' ) !== false, 'Its payment is counted and noted, and the subscription stays cancelled' );
purchase( 10 );
check( sub( 'status' ) === 'active', 'Buying the product again starts the subscription again' );

// Who may pay, and one order at a time.
subscriber();
check( MMGWC_Subscriptions::customer_get_renewal_payment_url( 1, 8 ) === null && $T->orders === array(), 'A customer cannot open the renewal of another customer' );
check( (string) MMGWC_Subscriptions::customer_get_renewal_payment_url( 1, 7 ) !== '' && count( $T->orders ) === 1, 'A customer can open their own renewal' );
MMGWC_Subscriptions::update_status( 1, 'paused' );
check( MMGWC_Subscriptions::customer_get_renewal_payment_url( 1, 7 ) === null, 'A paused subscription cannot be paid' );
subscriber();
$lock = 'mmgwc_sub_renew_lock_' . hash( 'sha256', '1' );
$owner = MMGWC_Atomic_Option::acquire_lock( $lock, 60 );
check( remind() === 0 && $T->orders === array(), 'A second request does not create a second renewal order' );
MMGWC_Atomic_Option::release_lock( $lock, $owner );

// When the database refuses.
subscriber();
$T->fail_save = true;
check( ! MMGWC_Subscriptions::send_reminder_now( 1 ) && $T->mail === array() && strpos( implode( $T->log ), 'Renewal order could not be saved' ) !== false, 'A renewal order that was not saved is logged and not sent' );
$T->fail_save = false;
subscriber();
$wpdb->subs = array();
$wpdb->table = false;
purchase( 10 );
check( strpos( implode( $T->orders[50]['notes'] ), 'subscription could not be saved' ) !== false && empty( $T->orders[50]['meta']['_mmgwc_subscription_processed'] ), 'A subscription that was not saved is noted on the order' );
$can_create_table = true;
purchase( 10 );
check( count( $wpdb->subs ) === 1 && $T->orders[50]['meta']['_mmgwc_subscription_processed'] === 'yes', 'A missing table is created and the subscription saved' );
$T->orders[50]['meta'] = array();
MMGWC_Subscriptions::handle_paid_order( 50 );
check( strpos( implode( $T->orders[50]['notes'] ), 'could not be saved' ) === false, 'Saving the same values again is not a failure' );

// The grace period: blank and an old 0 mean the store default, and 'none' means no days.
foreach ( array( '' => 3, '0' => 3, 'none' => 0, '5' => 5 ) as $saved => $days ) {
	subscriber();
	$wpdb->subs = array();
	$T->post_meta[10]['_mmgwc_subscription_grace_days'] = (string) $saved;
	purchase( 10 );
	check( sub( 'grace_days' ) === $days, "The saved grace period '{$saved}' gives {$days} days" );
}

if ( $failures > 0 ) {
	exit( 1 );
}
echo "Subscription payment tests passed\n";
