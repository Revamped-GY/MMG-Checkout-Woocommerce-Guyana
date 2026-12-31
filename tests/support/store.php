<?php
/**
 * An in-memory WordPress and WooCommerce that runs the whole plugin, for tests that follow
 * a payment from start to finish. Orders are saved copies, as in WooCommerce: a change on a
 * loaded order is not visible elsewhere until save().
 */
error_reporting( E_ALL & ~E_DEPRECATED );
define( 'ABSPATH', __DIR__ . '/' );
foreach ( array( 'MINUTE' => 60, 'HOUR' => 3600, 'DAY' => 86400 ) as $unit => $seconds ) { define( $unit . '_IN_SECONDS', $seconds ); }
define( 'ARRAY_A', 'ARRAY_A' );
define( 'AUTH_KEY', 'test-auth' );
define( 'SECURE_AUTH_SALT', 'test-salt' );
const EP_ROOT = 64;
const EP_PAGES = 4096;

$wp_hooks = array();
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { global $wp_hooks; $wp_hooks[ $hook ][ $priority ][] = array( $callback, $args ); return true; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { return add_filter( $hook, $callback, $priority, $args ); }
function has_filter( $hook ) { global $wp_hooks; return ! empty( $wp_hooks[ $hook ] ); }
function apply_filters( $hook, $value = null, ...$rest ) {
	global $wp_hooks;
	$callbacks = $wp_hooks[ $hook ] ?? array();
	ksort( $callbacks );
	foreach ( $callbacks as $group ) { foreach ( $group as $row ) { $value = call_user_func_array( $row[0], array_slice( array_merge( array( $value ), $rest ), 0, $row[1] ) ); } }
	return $value;
}
function do_action( $hook, ...$args ) {
	global $wp_hooks;
	$callbacks = $wp_hooks[ $hook ] ?? array();
	ksort( $callbacks );
	foreach ( $callbacks as $group ) { foreach ( $group as $row ) { call_user_func_array( $row[0], array_slice( $args, 0, $row[1] ) ); } }
}
function register_activation_hook() {} function register_deactivation_hook() {}
function add_shortcode() {} function add_rewrite_rule() {} function add_rewrite_tag() {} function register_post_type() {} 
class Paid_Date { function date( $f ) { return gmdate( $f ); } function getTimestamp() { return time(); } function __toString() { return 'now'; } }
function wp_upload_dir() { return array( 'basedir' => sys_get_temp_dir() . '/none' ); } function wp_mkdir_p() { return false; }
function add_rewrite_endpoint() {}
function flush_rewrite_rules() {}
class WC_Data_Store { static function load() { return new class { function get_order_type( $id ) { global $T; return isset( $T->orders[ $id ] ) ? 'shop_order' : ''; } }; } }
class DB {
	public $options = 'wp_options'; public $prefix = 'wp_'; public $last_error = ''; public $rows = array(); public $auto = array(); public $reads = array();
	function prepare( $q, ...$a ) { return array( $q, $a ); }
	function esc_like( $s ) { return $s; }
	function query( $s ) {
		list( $q, $a ) = $s; $q = ltrim( $q );
		if ( strpos( $q, 'INSERT IGNORE' ) === 0 ) { if ( isset( $this->rows[ $a[0] ] ) ) { return 0; } $this->rows[ $a[0] ] = $a[1]; return 1; }
		if ( strpos( $q, 'UPDATE' ) === 0 ) { if ( ( $this->rows[ $a[1] ] ?? null ) !== $a[2] ) { return 0; } $this->rows[ $a[1] ] = $a[0]; return 1; }
		if ( strpos( $q, 'DELETE' ) === 0 ) { if ( ( $this->rows[ $a[0] ] ?? null ) !== $a[1] ) { return 0; } unset( $this->rows[ $a[0] ] ); return 1; }
		return 0;
	}
	// The subscriptions table.
	public $subs = array(); public $table = true;
	function get_charset_collate() { return ''; }
	function update( $t, $d, $w ) { if ( ! $this->table ) { return false; } $id = $w['id']; if ( ! isset( $this->subs[ $id ] ) || $this->subs[ $id ] === $d + $this->subs[ $id ] && array_intersect_key( $this->subs[ $id ], $d ) == $d ) { return 0; } $this->subs[ $id ] = array_merge( $this->subs[ $id ], $d ); return 1; }
	function insert( $t, $d ) { if ( ! $this->table ) { return false; } $id = count( $this->subs ) + 1; $this->subs[ $id ] = $d + array( 'id' => $id, 'meta' => null, 'renewal_order_id' => null, 'renewal_order_created_at' => null ); return 1; }
	function get_row( $s, $o = 'OBJECT' ) { preg_match_all( '/(\w+) = %/', $s[0], $m ); foreach ( $this->subs as $row ) { $hit = true; foreach ( $m[1] as $i => $column ) { $hit = $hit && (string) $row[ $column ] === (string) $s[1][ $i ]; } if ( $hit ) { return $o === 'ARRAY_A' ? $row : (object) $row; } } return null; }
	function get_results( $s ) { return array_values( array_filter( $this->subs, static function ( $row ) use ( $s ) { return $row['id'] > $s[1][0] && in_array( $row['status'], array( 'active', 'due', 'overdue' ), true ); } ) ); }
	function get_var( $s ) { return is_array( $s ) ? ( $this->rows[ $s[1][0] ] ?? null ) : null; }
	function get_col( $s ) { $p = rtrim( $s[1][0], '%' ); return array_slice( array_values( array_filter( array_keys( $this->rows ), fn( $k ) => strpos( $k, $p ) === 0 ) ), $s[1][2] ?? 0, $s[1][1] ); }
}
$wpdb = new DB();
$T = (object) array( 'stale' => array(), 'now' => 0, 'orders' => array(), 'cron' => array(), 'http' => null, 'styles' => array(), 'scripts' => array(), 'notices' => array(), 'log' => array(), 'transients' => array(), 'emails' => array(), 'is_admin' => false, 'fail_save' => false, 'cart' => null, 'products' => array(), 'post_meta' => array(), 'mail' => array() );
function get_option( $k, $d = false ) { global $wpdb; if ( empty( $wpdb->auto[ $k ] ) ) { $wpdb->reads[ $k ] = ( $wpdb->reads[ $k ] ?? 0 ) + 1; } return array_key_exists( $k, $wpdb->rows ) ? $wpdb->rows[ $k ] : $d; }
function update_option( $k, $v, $a = null ) { global $wpdb; $old = $wpdb->rows[ $k ] ?? null; $v = apply_filters( 'pre_update_option_' . $k, $v, $old, $k ); if ( $old === $v ) { return false; } $wpdb->rows[ $k ] = $v; return true; }
function delete_option( $k ) { global $wpdb; unset( $wpdb->rows[ $k ] ); return true; }
// $T->stale holds what this request read before another request saved the transient.
function get_transient( $k ) { global $T; return $T->stale[ $k ] ?? $T->transients[ $k ] ?? false; }
function wp_cache_delete( $k ) { global $T; unset( $T->stale[ str_replace( '_transient_', '', $k ) ] ); return true; } function wp_using_ext_object_cache() { return false; }
function set_transient( $k, $v, $t = 0 ) { global $T; $T->transients[ $k ] = $v; return true; }
function delete_transient( $k ) { global $T; unset( $T->transients[ $k ] ); return true; }
function wp_next_scheduled( $h, $a = array() ) { global $T; foreach ( $T->cron as $c ) { if ( $c[1] === $h && $c[2] === $a ) { return $c[0]; } } return false; }
function wp_schedule_single_event( $t, $h, $a = array() ) { global $T; $T->cron[] = array( $t, $h, $a ); return true; }
function wp_schedule_event() { return true; }
function wp_clear_scheduled_hook( $h, $a = array() ) { global $T; $T->cron = array_values( array_filter( $T->cron, fn( $c ) => ! ( $c[1] === $h && $c[2] === $a ) ) ); }
function get_post_meta( $id, $k, $single = false ) { global $T; return $T->post_meta[ $id ][ $k ] ?? ''; } function get_the_ID() { return 0; }
function current_time( $f ) { return gmdate( $f === 'mysql' ? 'Y-m-d H:i:s' : $f, time() - 4 * HOUR_IN_SECONDS ); } function wp_date( $f, $t = null ) { return gmdate( $f, ( $t ?? time() ) - 4 * HOUR_IN_SECONDS ); } function date_i18n( $f, $t ) { return gmdate( $f, $t ); }
function sanitize_email( $v ) { return trim( $v ); } function is_email( $v ) { return strpos( $v, '@' ) !== false; } function get_user_by() { return false; } function get_bloginfo() { return 'Shop'; }
function wp_mail( $to, $subject, $body, $headers = array() ) { global $T; $T->mail[] = array( $to, $subject, $body ); return true; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function wp_parse_str( $s, &$r ) { parse_str( $s, $r ); }
function add_query_arg( $a, $u ) { return $u . ( strpos( $u, '?' ) === false ? '?' : '&' ) . urldecode( http_build_query( $a ) ); }
function wp_salt( $s = '' ) { return 'salt' . $s; }
function wp_generate_uuid4() { return '11111111-1111-4111-8111-111111111111'; }
function wp_unslash( $v ) { return $v; } function wp_kses_post( $v ) { return $v; } function wpautop( $v ) { return "<p>$v</p>"; }
function esc_html( $v ) { return htmlspecialchars( (string) $v ); } function esc_attr( $v ) { return htmlspecialchars( (string) $v ); } function esc_url( $v ) { return str_replace( '&', '&#038;', $v ); } function esc_url_raw( $v ) { return $v; }
function sanitize_text_field( $v ) { return trim( strip_tags( $v ) ); } function sanitize_key( $v ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', $v ) ); }
function wp_strip_all_tags( $v ) { return strip_tags( (string) $v ); }
function absint( $v ) { return abs( (int) $v ); } function trailingslashit( $v ) { return rtrim( $v, '/' ) . '/'; }
function home_url( $p = '' ) { return 'https://shop.example' . $p; } function admin_url( $p = '' ) { return 'https://shop.example/wp-admin/' . $p; }
function plugin_basename( $f ) { return basename( $f ); }
function plugin_dir_path( $f ) { return dirname( $f ) . '/'; } function plugin_dir_url( $f ) { return 'https://shop.example/p/'; }
function is_admin() { global $T; return $T->is_admin; } function wp_doing_ajax() { return false; } function wp_doing_cron() { return true; }
function is_checkout() { return true; } function is_checkout_pay_page() { return false; } function get_query_var( $k ) { return ''; }
function current_user_can() { return true; } function is_user_logged_in() { return false; } function get_current_user_id() { return 0; } function is_multisite() { return false; }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
class WP_Error { public $c, $m; function __construct( $c, $m = '' ) { $this->c = $c; $this->m = $m; } function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } }
function wp_enqueue_style( $h ) { global $T; $T->styles[ $h ] = ( $T->styles[ $h ] ?? 0 ) + 1; } function wp_enqueue_script( $h ) { global $T; $T->scripts[ $h ] = 1; }
function wp_register_script() {} function wp_localize_script() {} function wp_create_nonce() { return 'n'; } function load_plugin_textdomain() {}
function wp_safe_remote_get( $u, $a = array() ) { global $T; return ( $T->http )( $u, $a ); }
function wp_safe_remote_post( $u, $a = array() ) { global $T; return ( $T->http )( $u, $a ); }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; } function wp_remote_retrieve_body( $r ) { return $r['body']; }
function register_block() {}
// WooCommerce
class WooCommerce { public $session = null; public $customer = null; public $cart = null; private $pg = null;
	function payment_gateways() { if ( ! $this->pg ) { $this->pg = new class { public $g = array(); function __construct() { foreach ( apply_filters( 'woocommerce_payment_gateways', array() ) as $c ) { $o = new $c(); $this->g[ $o->id ] = $o; } } function payment_gateways() { return $this->g; } }; } return $this->pg; }
	function is_rest_api_request() { return false; } }
function WC() { static $w; return $w ?? ( $w = new WooCommerce() ); }
class Test_Log { function __call( $l, $a ) { global $T; $T->log[] = "$l: {$a[0]}"; } }
function wc_get_logger() { return new Test_Log(); }
function get_woocommerce_currency() { global $T; return $T->currency ?? 'GYD'; }
function wc_get_is_paid_statuses() { return array( 'processing', 'completed' ); }
function wc_get_order_statuses() { return array( 'wc-pending' => 'Pending payment', 'wc-processing' => 'Processing', 'wc-on-hold' => 'On hold', 'wc-completed' => 'Completed', 'wc-cancelled' => 'Cancelled', 'wc-refunded' => 'Refunded', 'wc-failed' => 'Failed' ); }
function wc_format_decimal( $v, $d = 2 ) { return number_format( (float) $v, $d, '.', '' ); }
function wc_price( $v ) { return '<bdi>&#36;' . number_format( $v ) . '</bdi>'; } function wc_clean( $v ) { return trim( $v ); }
function is_ssl() { return true; } function user_can() { return false; } function wc_setcookie( $name, $value ) { $_COOKIE[ $name ] = $value; }
function wc_add_notice( $m, $t = '' ) { global $T; $T->notices[] = $m; }
function wc_get_order( $id ) { global $T; return isset( $T->orders[ (int) $id ] ) ? WC_Order::load( (int) $id ) : false; }
function wc_get_orders( $q ) { global $T; $out = array(); foreach ( $T->orders as $id => $row ) { if ( isset( $q['meta_key'] ) && ! in_array( (string) ( $row['meta'][ $q['meta_key'] ] ?? "\0" ), array_map( 'strval', (array) $q['meta_value'] ), true ) ) { continue; }
	if ( isset( $q['status'] ) && $q['status'] !== 'any' && ! in_array( 'wc-' . $row['status'], (array) $q['status'], true ) ) { continue; } $out[] = $id; } return $out; }
class WC_Order_Item_Product { public $product, $total, $qty; function __construct( $product, $total, $qty = 1 ) { $this->product = $product; $this->total = $total; $this->qty = $qty; }
	function get_product() { return wc_get_product( $this->product ); } function get_product_id() { return wc_product( $this->product )['parent'] ?: $this->product; } function get_variation_id() { return wc_product( $this->product )['parent'] ? $this->product : 0; }
	function get_quantity() { return $this->qty; } function get_total() { return $this->total; } function get_subtotal() { return $this->total; } function set_subtotal() {} function set_total( $v ) { $this->total = $v; } function save() {} }
class WC_Product { public $id; function __construct( $id ) { $this->id = $id; } function get_id() { return $this->id; } function get_name() { return "Product {$this->id}"; } function get_parent_id() { return wc_product( $this->id )['parent']; } function get_status() { return 'publish'; } }
function wc_product( $id ) { global $T; return ( $T->products[ $id ] ?? array() ) + array( 'parent' => 0 ); }
function wc_get_product( $id ) { global $T; return isset( $T->products[ (int) $id ] ) ? new WC_Product( (int) $id ) : false; }
function wc_create_order( $a = array() ) { global $T; if ( $T->fail_save ) { $o = new WC_Order(); $o->id = 0; return $o; } $id = max( array_merge( array( 1000 ), array_keys( $T->orders ) ) ) + 1; return WC_Order::make( $id, array( 'customer' => $a['customer_id'] ?? 0, 'via' => '', 'total' => 0 ) ); }
class WC_Payment_Gateway { public $id, $settings = array(), $form_fields = array(), $enabled = 'no', $title, $description, $icon, $has_fields, $supports, $method_title, $method_description;
	function get_option_key() { return "woocommerce_{$this->id}_settings"; }
	function init_settings() { $s = get_option( $this->get_option_key(), null ); $this->settings = is_array( $s ) ? $s : array_map( fn( $f ) => $f['default'] ?? '', $this->form_fields ); }
	function get_option( $k, $e = null ) { if ( ! isset( $this->settings[ $k ] ) ) { $this->settings[ $k ] = $this->form_fields[ $k ]['default'] ?? ''; } return $this->settings[ $k ]; }
	function is_available() { return $this->enabled === 'yes'; }
	function get_return_url( $o = null ) { return 'https://shop.example/order-received/' . ( $o ? $o->get_id() : '' ); } }
// Order object: loaded copies do not share changes until save(), as in WooCommerce. The status, payment_complete()
// and e-mail steps follow WooCommerce 11.3.1.
class WC_Order { public $id, $d, $base; private $transition = false;
	static function make( $id, $a = array() ) { global $T; $T->orders[ $id ] = array_merge( array( 'status' => 'pending', 'total' => 500.0, 'currency' => 'GYD', 'method' => 'mmg_checkout', 'title' => 'MMG', 'paid' => null, 'completed' => null, 'via' => 'checkout', 'meta' => array(), 'notes' => array(), 'virtual' => false, 'customer' => 0, 'items' => array() ), $a ); return self::load( $id ); }
	static function load( $id ) { global $T; $o = new self(); $o->id = $id; $o->d = $o->base = $T->orders[ $id ]; return $o; }
	function get_customer_id() { return $this->d['customer']; } function get_items() { return $this->d['items']; } function get_item( $id ) { return $this->d['items'][ $id - 1 ] ?? false; } function get_coupon_codes() { return array(); }
	function set_billing_email() {} function add_product( $product, $qty ) { $this->d['items'][] = new WC_Order_Item_Product( $product->get_id(), 5000 * $qty, $qty ); return count( $this->d['items'] ); } function calculate_totals() { $this->d['total'] = array_sum( array_map( static function ( $item ) { return $item->total; }, $this->d['items'] ) ); } function get_billing_email() { return 'a@example.test'; } function get_formatted_billing_full_name() { return 'A'; }
	function get_id() { return $this->id; } function get_order_number() { return $this->id; } function get_total() { return $this->d['total']; } function get_currency() { return $this->d['currency']; }
	function get_payment_method( $c = '' ) { return $this->d['method']; } function get_payment_method_title() { return $this->d['title']; } function get_status() { return $this->d['status']; } function get_created_via() { return $this->d['via']; } function get_date_paid() { return $this->d['paid']; }
	function is_paid() { return in_array( $this->d['status'], wc_get_is_paid_statuses(), true ); } function needs_payment() { return in_array( $this->d['status'], array( 'pending', 'failed' ), true ) && $this->d['total'] > 0; }
	function has_status( $s ) { return in_array( $this->d['status'], (array) $s, true ); } function needs_processing() { return ! $this->d['virtual']; }
	function get_order_key() { return 'wc_key'; } function get_checkout_payment_url() { return "https://shop.example/order-pay/{$this->id}/?pay_for_order=true&key=wc_order_{$this->id}"; } function get_checkout_order_received_url() { return "https://shop.example/order-received/{$this->id}"; }
	function get_meta( $k ) { return $this->d['meta'][ $k ] ?? ''; } function update_meta_data( $k, $v ) { $this->d['meta'][ $k ] = $v; } function delete_meta_data( $k ) { unset( $this->d['meta'][ $k ] ); }
	function add_order_note( $n ) { global $T; $T->orders[ $this->id ]['notes'][] = $n; }
	function set_payment_method( $m, $t = '' ) { $this->d['method'] = $m; $this->d['title'] = $t; }
	function set_payment_method_title( $t ) { $this->d['title'] = $t; } function set_customer_id( $id ) { $this->d['customer'] = $id; }
	function get_changes() { return $this->d['status'] !== $this->base['status'] ? array( 'status' => $this->d['status'] ) : array(); } function get_base_data() { return array( 'status' => $this->base['status'], 'date_paid' => $this->base['paid'], 'date_completed' => $this->base['completed'] ); }
	function set_date_paid( $v ) { $this->d['paid'] = $v; } function set_date_completed( $v ) { $this->d['completed'] = $v; }
	function set_status( $s, $note = '' ) { $from = $this->d['status']; if ( $from !== $s ) { $this->d['status'] = $s; $this->transition = array( $this->transition ? $this->transition[0] : $from, $s, $note ); if ( $this->is_paid() && ! $this->d['paid'] ) { $this->d['paid'] = new Paid_Date(); } } }
	function save_meta_data() { global $T; $T->orders[ $this->id ]['meta'] = $this->d['meta']; }
	function save() { global $T; do_action( 'woocommerce_before_order_object_save', $this );
		if ( $T->fail_save ) { $T->log[] = 'error: Error saving order (WooCommerce)'; return $this->id; }
		$notes = $T->orders[ $this->id ]['notes']; $T->orders[ $this->id ] = array_merge( $this->d, array( 'notes' => $notes ) ); $this->base = $this->d;
		$t = $this->transition; $this->transition = false;
		if ( $t ) { do_action( 'woocommerce_order_status_' . $t[1], $this->id, $this ); if ( $t[2] !== false ) { $this->add_order_note( trim( $t[2] . " Order status changed from $t[0] to $t[1]." ) ); } do_action( "woocommerce_order_status_{$t[0]}_to_{$t[1]}", $this->id, $this ); do_action( 'woocommerce_order_status_changed', $this->id, $t[0], $t[1], $this );
			if ( $this->is_paid() || $t[1] === 'on-hold' ) { ob_start(); do_action( 'woocommerce_email_before_order_table', $this, false, true, null ); do_action( 'woocommerce_email_after_order_table', $this, false, true, null ); $T->emails[] = "#{$this->id} {$t[1]} email ({$this->d['title']}): " . trim( preg_replace( '/\s*\n\s*/', ' | ', trim( ob_get_clean() ) ) ); } }
		return $this->id; }
	function update_status( $s, $n = '' ) { global $T; $this->set_status( $s, $n ); $this->save(); return ! $T->fail_save; }
	function payment_complete( $txn = '' ) { $ok = apply_filters( 'woocommerce_valid_order_statuses_for_payment_complete', array( 'on-hold', 'pending', 'failed', 'cancelled' ), $this );
		if ( $this->has_status( $ok ) ) { $this->d['paid'] = $this->d['paid'] ?: new Paid_Date(); $this->set_status( apply_filters( 'woocommerce_payment_complete_order_status', $this->needs_processing() ? 'processing' : 'completed', $this->id, $this ), false ); $this->add_order_note( "Payment via {$this->d['title']} ($txn)." ); $this->save(); do_action( 'woocommerce_payment_complete', $this->id, $txn ); } return true; }
}
function boot( array $settings = array() ) {
	WC()->session = new stdClass();
	global $wpdb; $k = openssl_pkey_new( array( 'private_key_bits' => 4096 ) ); openssl_pkey_export( $k, $priv ); $pub = openssl_pkey_get_details( $k )['key'];
	$wpdb->rows['woocommerce_mmg_checkout_settings'] = array_merge( array( 'enabled' => 'yes', 'mode' => 'live', 'live_merchant_id' => '6000001', 'live_client_id' => 'c', 'live_merchant_name' => 'Shop', 'live_secret_key' => 's', 'live_public_key' => $pub, 'live_private_key' => $priv ), $settings );
	require dirname( __DIR__, 2 ) . '/mmg-checkout-woocommerce.php';
	do_action( 'plugins_loaded' );
}
const API = array( 'initiated_enabled' => 'yes', 'live_api_key' => 'k', 'live_api_wss_mid' => '6000001', 'live_api_password' => 'p', 'live_api_wss_msecret' => 'm', 'live_api_wss_mkey' => 'mk', 'live_api_mwallet_base_url' => 'https://mwallet.mymmg.gy/v1' );
function callback( $mtx, $txn, $code = '0', $msg = 'ok' ) { return array( 'merchantTransactionId' => $mtx, 'transactionId' => $txn, 'resultCode' => $code, 'resultMessage' => $msg, '_mmgwc_decrypted_mode' => 'live' ); }
