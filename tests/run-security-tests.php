<?php
/**
 * Exchange rate limits, credential encryption, CSV safety, log source and who
 * owns a subscription.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MMGWC_LOG_SOURCE', 'mmg-checkout-woocommerce' );
define( 'MMGWC_SETTINGS_OPTION_KEY', 'woocommerce_mmg_checkout_settings' );
// wp-config.php as WordPress ships it.
define( 'AUTH_KEY', 'put your unique phrase here' );
define( 'SECURE_AUTH_SALT', 'put your unique phrase here' );

$options = array();
$transients = array();
$feed = array();
$logs = array();

function get_option( string $key, $default = false ) { global $options; return $options[ $key ] ?? $default; }
function update_option( string $key, $value, $autoload = null ): bool { global $options; $options[ $key ] = $value; return true; }
function get_transient( string $key ) { global $transients; return $transients[ $key ] ?? false; }
function set_transient( string $key, $value, int $ttl = 0 ): bool { global $transients, $ttls; $transients[ $key ] = $value; $ttls[ $key ] = $ttl; return true; }
function apply_filters( string $hook, $value ) { return $value; }
function wp_salt( string $scheme ): string { return 'stored-' . $scheme; }
$requests = 0;
function wp_safe_remote_get( string $url, array $args = array() ) { global $feed, $requests; $requests++; return $feed; }
function wp_date( string $format, int $time ): string { return gmdate( $format, $time ); }
function is_wp_error( $value ): bool { return false; }
function wp_remote_retrieve_response_code( $response ): int { return $response ? 200 : 500; }
function wp_remote_retrieve_body( $response ): string { return $response ? (string) json_encode( $response ) : ''; }
function wp_json_encode( $value, int $flags = 0 ) { return json_encode( $value, $flags ); }
function absint( $value ): int { return abs( (int) $value ); }
function sanitize_email( string $value ): string { return $value; }
function sanitize_text_field( string $value ): string { return $value; }
function current_time( string $type ): string { return gmdate( 'Y-m-d H:i:s' ); }
function wc_get_logger() {
	return new class() {
		public function warning( $message, $context ) { global $logs; $logs[] = $context; }
	};
}

$plugin = dirname( __DIR__ );
foreach ( array( 'class-mmgwc-secure-store', 'class-mmgwc-settings', 'class-mmgwc-logger', 'class-mmgwc-fx', 'class-mmgwc-subscriptions', 'admin/class-mmgwc-exports' ) as $file ) {
	require $plugin . '/includes/' . $file . '.php';
}

$tests = 0;
$failures = 0;
function security_check( bool $condition, string $message ): void {
	global $tests, $failures;
	$tests++;
	if ( ! $condition ) {
		$failures++;
		fwrite( STDERR, "FAIL: {$message}\n" );
	}
}

function feed_rate( float $rate, string $currency = 'usd', bool $refresh = false ): ?float {
	global $feed, $transients;
	$feed = $rate > 0 ? array( 'date' => '2026-12-03', $currency => array( 'gyd' => $rate ) ) : array();
	$transients = array();
	try {
		return (float) MMGWC_FX::get_rate_to_gyd( $currency, $refresh )['rate'];
	} catch ( RuntimeException $exception ) {
		return null;
	}
}

// Exchange rates.
security_check( feed_rate( 1.0 ) === null, 'One GYD for a US dollar is refused even with no earlier rate.' );
security_check( feed_rate( 209.0 ) === 209.0, 'A normal rate is accepted.' );
security_check( feed_rate( 160.0 ) === 209.0, 'A sudden 23% drop is refused and the last good rate is used.' );
security_check( $logs[ count( $logs ) - 1 ]['source'] === MMGWC_LOG_SOURCE, 'The refusal is written to the MMG log.' );
security_check( feed_rate( 0.0 ) === 209.0, 'A feed failure uses the last good rate.' );
security_check( feed_rate( 215.0 ) === 215.0, 'A small move is accepted.' );
security_check( feed_rate( 160.0, 'usd', true ) === 160.0, 'An administrator can accept a large move.' );
security_check( in_array( feed_rate( 1.0, 'usd', true ), array( null, 160.0 ), true ), 'An administrator cannot accept an impossible rate.' );
$options['mmgwc_fx_last_good']['usd']['fetched_at'] = time() - 8 * DAY_IN_SECONDS;
security_check( feed_rate( 0.0 ) === null, 'A rate older than seven days is not used.' );
$before = $requests;
try {
	MMGWC_FX::get_rate_to_gyd( 'usd' );
	security_check( false, 'A failed rate is not a rate.' );
} catch ( RuntimeException $exception ) {
	security_check( $requests === $before, 'The next customer does not wait for a feed that just failed.' );
	security_check( $ttls['mmgwc_fx_usd_gyd'] <= 2 * MINUTE_IN_SECONDS, 'The feed is asked again soon while nobody can pay.' );
}
security_check( ( MMGWC_FX::problem( 'USD' )['blocked'] ?? null ) === true, 'The store is told that customers cannot pay without a rate.' );
$options['mmgwc_fx_last_good']['usd']['fetched_at'] = time() - 2 * DAY_IN_SECONDS;
security_check( feed_rate( 0.0 ) === 160.0 && ( MMGWC_FX::problem( 'USD' )['blocked'] ?? null ) === false, 'The store is told when a rate of two days ago is in use.' );
$options['mmgwc_fx_last_good']['usd']['fetched_at'] = time() - HOUR_IN_SECONDS;
security_check( feed_rate( 0.0 ) === 160.0 && MMGWC_FX::problem( 'USD' ) === null, 'A short fault of the feed is not reported.' );
$options['mmgwc_fx_last_good']['usd']['fetched_at'] = time() - 2 * DAY_IN_SECONDS;
security_check( feed_rate( 161.0 ) === 161.0 && MMGWC_FX::problem( 'USD' ) === null && $options['mmgwc_fx_failed'] === array(), 'The warning goes away with the next good rate.' );
$options['mmgwc_fx_failed'] = array( 'usd' => time() );
$transients = array();
MMGWC_FX::retry_failed( 'USD' );
security_check( $options['mmgwc_fx_failed'] === array(), 'The daily job clears the warning of a store without customers.' );
$before = $requests;
$transients = array();
MMGWC_FX::retry_failed( 'USD' );
security_check( $requests === $before, 'The daily job does not ask the feed when nothing failed.' );
$options['mmgwc_fx_last_good']['usd']['fetched_at'] = time() - 400 * DAY_IN_SECONDS;
security_check( feed_rate( 260.0 ) === 260.0, 'A rate that was last used more than 30 days ago does not block the currency.' );
security_check( feed_rate( 230.0, 'eur' ) === 230.0, 'Other currencies use the general limits.' );

// Credentials on a site that still has the sample keys.
$sealed = MMGWC_Secure_Store::encrypt( 'merchant-secret' );
$raw = base64_decode( substr( $sealed, strlen( MMGWC_Secure_Store::PREFIX ) ) );
$public = hash( 'sha256', AUTH_KEY . '|mmgwc|' . SECURE_AUTH_SALT, true );
security_check( openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $public, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) ) === false, 'The public sample text does not open a new value.' );
security_check( MMGWC_Secure_Store::decrypt( $sealed ) === 'merchant-secret', 'The site opens its own value.' );
$iv = random_bytes( 12 );
$tag = '';
$old = openssl_encrypt( 'old-secret', 'aes-256-gcm', $public, OPENSSL_RAW_DATA, $iv, $tag );
security_check( MMGWC_Secure_Store::decrypt( MMGWC_Secure_Store::PREFIX . base64_encode( $iv . $tag . $old ) ) === 'old-secret', 'A value saved by an earlier version still opens.' );

// CSV exports.
foreach ( array( MMGWC_Exports::class, MMGWC_Subscriptions::class ) as $class ) {
	$method = new ReflectionMethod( $class, 'csv_row' );
	$method->setAccessible( true );
	$handle = fopen( 'php://memory', 'w+' );
	$method->invoke( null, $handle, array( 'Bob \\",=1+cmd', '=2+2', '-50.00' ) );
	rewind( $handle );
	$cells = str_getcsv( rtrim( (string) stream_get_contents( $handle ) ), ',', '"', '' );
	security_check( $cells === array( 'Bob \\",=1+cmd', "'=2+2", '-50.00' ), $class . ' keeps a hostile name in one cell and leaves numbers alone.' );
}

// Subscriptions: the query decides who owns a record.
final class Security_Test_Database {
	public $prefix = 'wp_';
	public $rows = array();
	public $updates = array();
	public $inserts = array();
	public function prepare( string $sql, ...$args ): array { return array( $sql, $args ); }
	public function get_row( array $query, $output = null ) {
		list( $sql, $args ) = $query;
		foreach ( $this->rows as $row ) {
			if ( strpos( $sql, 'WHERE id =' ) !== false && (int) $row->id === $args[0] ) {
				return $row;
			}
			if ( strpos( $sql, 'WHERE user_id =' ) !== false && (int) $row->user_id === $args[0] ) {
				return $row;
			}
			if ( strpos( $sql, 'WHERE email =' ) !== false && $row->email === $args[0] && ( (int) $row->user_id === 0 || strpos( $sql, 'user_id IS NULL' ) === false ) ) {
				return $row;
			}
		}
		return null;
	}
	public function update( string $table, array $fields, array $where ): void { $this->updates[] = array( $fields, $where ); }
	public function insert( string $table, array $fields ): void { $this->inserts[] = $fields; }
}
$wpdb = new Security_Test_Database();
$wpdb->rows = array( (object) array( 'id' => 9, 'user_id' => 5, 'email' => 'owner@example.com', 'status' => 'active', 'product_id' => 3, 'lock_price' => 0, 'locked_unit_price' => null ) );
$upsert = new ReflectionMethod( MMGWC_Subscriptions::class, 'upsert_subscription' );
$upsert->setAccessible( true );
$purchase = array( 'user_id' => 666, 'email' => 'owner@example.com', 'product_id' => 3, 'lock_price' => 0, 'locked_unit_price' => null );
$upsert->invoke( null, $purchase );
security_check( $wpdb->updates === array() && count( $wpdb->inserts ) === 1, 'Another account using the same email address gets its own subscription.' );
$upsert->invoke( null, array( 'user_id' => 0 ) + $purchase );
security_check( $wpdb->updates === array() && count( $wpdb->inserts ) === 2, 'A guest using the same email address cannot change the subscription.' );
$upsert->invoke( null, array( 'user_id' => 5 ) + $purchase );
security_check( count( $wpdb->updates ) === 1 && $wpdb->updates[0][1] === array( 'id' => 9 ), 'The owner updates the subscription.' );
$upsert->invoke( null, array( 'user_id' => 0, 'subscription_id' => 9 ) + $purchase );
security_check( count( $wpdb->updates ) === 2 && $wpdb->updates[1][0]['user_id'] === 5, 'A paid renewal link updates its own subscription and keeps the owner.' );
$wpdb->rows = array( (object) array( 'id' => 12, 'user_id' => 0, 'email' => 'guest@example.com', 'product_id' => 3, 'lock_price' => 0, 'locked_unit_price' => null ) );
$upsert->invoke( null, array( 'user_id' => 666, 'email' => 'guest@example.com', 'product_id' => 3, 'lock_price' => 0, 'locked_unit_price' => null ) );
security_check( count( $wpdb->updates ) === 2 && count( $wpdb->inserts ) === 3, 'An account cannot take over a guest subscription by typing its email address.' );
$upsert->invoke( null, array( 'user_id' => 0, 'email' => 'guest@example.com', 'product_id' => 3, 'lock_price' => 0, 'locked_unit_price' => null ) );
security_check( count( $wpdb->updates ) === 3 && $wpdb->updates[2][1] === array( 'id' => 12 ), 'A guest who buys again updates the guest subscription.' );
$wpdb->rows = array( (object) array( 'id' => 15, 'user_id' => 5, 'email' => 'owner@example.com', 'status' => 'active', 'product_id' => 3, 'lock_price' => 1, 'locked_unit_price' => '80.00000000' ) );
$upsert->invoke( null, array( 'subscription_id' => 15, 'locked_unit_price' => 100 ) + $purchase );
security_check( count( $wpdb->updates ) === 4 && ! isset( $wpdb->updates[3][0]['lock_price'] ) && ! isset( $wpdb->updates[3][0]['locked_unit_price'] ), 'A paid renewal keeps the price that was locked for the subscription.' );

if ( $failures > 0 ) {
	fwrite( STDERR, "{$failures} of {$tests} security tests failed.\n" );
	exit( 1 );
}

fwrite( STDOUT, "All {$tests} security tests passed.\n" );
