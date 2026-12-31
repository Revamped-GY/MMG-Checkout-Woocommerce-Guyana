<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MMGWC_VERSION', '2.16.0' );

final class WP_Error {
	private $code;
	private $message;

	public function __construct( string $code, string $message ) {
		$this->code = $code;
		$this->message = $message;
	}

	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}

$remote_info = false;
$download_contents = '';
$download_count = 0;

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_site_transient( string $key ) { global $remote_info; return $remote_info; }
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
final class MMGWC_Logger { public static $warnings = 0; public static function warning( string $message ): void { self::$warnings++; } }
function set_site_transient( string $key, $value, int $ttl = 0 ): bool { return true; }
function plugin_basename( string $file ): string { global $basename_override; return $basename_override ?? basename( $file ); }
function trailingslashit( string $path ): string { return rtrim( $path, '/' ) . '/'; }
function apply_filters( string $hook, $value ) {
	global $release_keys;
	return $hook === 'mmgwc_update_public_keys' && isset( $release_keys ) ? $release_keys : $value;
}
function add_filter( ...$args ): void {}
function add_action( ...$args ): void {}
function home_url( string $path = '/' ): string { return 'https://store.example' . $path; }
function wp_safe_remote_get( string $url, array $args = array() ) {
	global $responses, $requested;
	$requested[] = $url;
	return isset( $responses[ $url ] ) ? array( 'body' => $responses[ $url ] ) : new WP_Error( 'offline', 'Network unavailable in the unit test.' );
}
function wp_remote_retrieve_response_code( $response ): int { return 200; }
function wp_remote_retrieve_body( $response ): string { return $response['body']; }
function wp_parse_url( string $url, int $part = -1 ) { return parse_url( $url, $part ); }
function esc_url_raw( string $url ): string { return $url; }
function esc_html( string $text ): string { return $text; }
function download_url( string $url, int $timeout = 300 ) {
	global $download_contents, $download_count;
	$download_count++;
	$file = tempnam( sys_get_temp_dir(), 'mmgwc-updater-test-' );
	if ( ! is_string( $file ) ) {
		return new WP_Error( 'temp_failed', 'Could not create test file.' );
	}
	file_put_contents( $file, $download_contents );
	return $file;
}
function wp_delete_file( string $file ): void { if ( is_file( $file ) ) { unlink( $file ); } }

require dirname( __DIR__ ) . '/includes/class-mmgwc-updater.php';
MMGWC_Updater::init( dirname( __DIR__ ) . '/mmg-checkout-woocommerce.php' );

$tests = 0;
$failures = 0;

function updater_check( bool $condition, string $message ): void {
	global $tests, $failures;
	$tests++;
	if ( ! $condition ) {
		$failures++;
		fwrite( STDERR, "FAIL: {$message}\n" );
	}
}

$key_pair = sodium_crypto_sign_keypair();
$release_keys = array( base64_encode( sodium_crypto_sign_publickey( $key_pair ) ) );
function updater_sign( string $version, string $contents ): string {
	global $key_pair;
	return base64_encode( sodium_crypto_sign_detached( "mmg-checkout-woocommerce\n{$version}\n" . hash( 'sha256', $contents ) . "\n", sodium_crypto_sign_secretkey( $key_pair ) ) );
}

$package = 'https://github.com/Revamped-GY/MMG-Checkout-Woocommerce-Guyana/releases/download/v2.16.0/mmg-checkout-woocommerce-v2.16.0.zip';
$download_contents = 'verified plugin package';
$remote_info = (object) array(
	'download_url' => $package,
	'version' => '2.16.0',
	'package_sha256' => hash( 'sha256', $download_contents ),
	'package_signature' => updater_sign( '2.16.0', $download_contents ),
	'source' => 'github',
);
$result = MMGWC_Updater::download_verified_package( false, $package, null, array() );
updater_check( is_string( $result ) && is_file( $result ), 'A matching package is returned as a verified local file before installation.' );
if ( is_string( $result ) && is_file( $result ) ) {
	unlink( $result );
}

$download_contents = 'changed plugin package';
$result = MMGWC_Updater::download_verified_package( false, $package, null, array() );
$download_contents = 'verified plugin package';
updater_check( is_wp_error( $result ) && $result->get_error_code() === 'mmgwc_update_hash_mismatch', 'A mismatched package is rejected before installation.' );

$before = $download_count;
$signed_info = clone $remote_info;
$unsigned = array(
	'A package without a signature' => array( 'package_signature' => '' ),
	'A checksum the release key did not sign' => array( 'package_sha256' => str_repeat( '0', 64 ) ),
	'An old signed package offered as a new version' => array( 'version' => '9.0.0' ),
	'A signature that the PHP version of sodium rejects with an exception' => array( 'package_signature' => base64_encode( str_repeat( "\xff", 64 ) ) ),
	'A signature that is not valid base64' => array( 'package_signature' => 'not a signature' ),
);
foreach ( $unsigned as $label => $change ) {
	$remote_info = (object) array_merge( (array) $signed_info, $change );
	$result = MMGWC_Updater::download_verified_package( false, $package, null, array() );
	updater_check( is_wp_error( $result ) && $result->get_error_code() === 'mmgwc_update_signature_invalid', $label . ' is refused.' );
}
$remote_info = $signed_info;
$saved_keys = $release_keys;
$release_keys = null;
$result = MMGWC_Updater::download_verified_package( false, $package, null, array() );
updater_check( is_wp_error( $result ) && $result->get_error_code() === 'mmgwc_update_signature_invalid', 'A package signed with another key is refused.' );
$release_keys = $saved_keys;
$remote_info->package_sha256 = '';
$result = MMGWC_Updater::download_verified_package( false, $package, null, array() );
updater_check( is_wp_error( $result ) && $result->get_error_code() === 'mmgwc_update_hash_missing', 'A GitHub release without a valid checksum fails closed.' );
updater_check( $download_count === $before, 'A checksum-free GitHub package is not downloaded.' );

$remote_info->source = 'manifest';
$result = MMGWC_Updater::download_verified_package( false, $package, null, array() );
updater_check( is_wp_error( $result ) && $result->get_error_code() === 'mmgwc_update_hash_missing', 'A fallback manifest without a valid checksum also fails closed.' );

$plugin_context = array( 'plugin' => 'mmg-checkout-woocommerce.php' );
$result = MMGWC_Updater::download_verified_package( false, 'https://example.com/changed.zip', null, $plugin_context );
updater_check( is_wp_error( $result ) && $result->get_error_code() === 'mmgwc_update_package_changed', 'A changed package URL for this plugin fails closed.' );

$remote_info->version = '9.0.0';
$result = MMGWC_Updater::download_verified_package( false, $package, null, $plugin_context );
updater_check( is_wp_error( $result ), 'A kept answer for a newer release without a checksum never installs.' );
$remote_info->version = '2.16.0';

$saved_remote_info = $remote_info;
$remote_info = false;
$result = MMGWC_Updater::download_verified_package( false, $package, null, $plugin_context );
updater_check( is_wp_error( $result ) && $result->get_error_code() === 'mmgwc_update_metadata_missing', 'This plugin fails closed when update metadata is unavailable during installation.' );
$remote_info = $saved_remote_info;
$remote_info->package_sha256 = hash( 'sha256', $download_contents );

$predownloaded = tempnam( sys_get_temp_dir(), 'mmgwc-updater-filter-test-' );
file_put_contents( $predownloaded, 'altered pre-downloaded package' );
$result = MMGWC_Updater::download_verified_package( $predownloaded, $package, null, $plugin_context );
updater_check( is_wp_error( $result ) && $result->get_error_code() === 'mmgwc_update_hash_mismatch', 'An altered local file supplied by an earlier filter is rejected.' );
updater_check( ! is_file( $predownloaded ), 'A rejected pre-downloaded package is removed.' );

$remote_info = false;
$result = MMGWC_Updater::download_verified_package( false, 'https://example.com/unrelated.zip', null, array( 'plugin' => 'other/other.php' ) );
updater_check( $result === false, 'Packages for other plugins remain untouched.' );

// Release information is offered only with a valid signature.
$responses = array();
$zip_name = 'mmg-checkout-woocommerce-v3.0.0.zip';
$base = 'https://github.com/Revamped-GY/MMG-Checkout-Woocommerce-Guyana/releases/download/v3.0.0/';
$publish = static function ( array $names, string $signature ) use ( &$responses, $zip_name, $base ): void {
	$assets = array();
	foreach ( $names as $name ) {
		$assets[] = array( 'name' => $name, 'browser_download_url' => $base . $name );
	}
	$responses = array(
		'https://api.github.com/repos/Revamped-GY/MMG-Checkout-Woocommerce-Guyana/releases/latest' => json_encode( array( 'tag_name' => 'v3.0.0', 'assets' => $assets ) ),
		$base . $zip_name . '.sha256' => hash( 'sha256', 'three' ) . '  ' . $zip_name,
		$base . $zip_name . '.sig' => $signature . "\n",
	);
};
$fetch = new ReflectionMethod( MMGWC_Updater::class, 'fetch_from_github' );
$fetch->setAccessible( true );
$all_names = array( $zip_name, $zip_name . '.sha256', $zip_name . '.sig' );
$publish( $all_names, updater_sign( '3.0.0', 'three' ) );
$info = $fetch->invoke( null );
updater_check( is_object( $info ) && $info->version === '3.0.0' && $info->package_signature === updater_sign( '3.0.0', 'three' ), 'A signed GitHub release is offered.' );
$publish( $all_names, updater_sign( '3.0.0', 'other' ) );
updater_check( $fetch->invoke( null ) === false, 'A GitHub release with a signature for another package is not offered.' );
$publish( array( $zip_name, $zip_name . '.sha256' ), '' );
updater_check( $fetch->invoke( null ) === false, 'A GitHub release without a signature is not offered.' );

$installed_zip = 'mmg-checkout-woocommerce-v2.16.0.zip';
$installed_assets = array();
foreach ( array( '', '.sha256', '.sig' ) as $suffix ) {
	$installed_assets[] = array( 'name' => $installed_zip . $suffix, 'browser_download_url' => str_replace( 'v3.0.0', 'v2.16.0', $base ) . $installed_zip . $suffix );
}
$responses = array( 'https://api.github.com/repos/Revamped-GY/MMG-Checkout-Woocommerce-Guyana/releases/latest' => json_encode( array( 'tag_name' => 'v2.16.0', 'assets' => $installed_assets ) ) );
$requested = array();
$info = $fetch->invoke( null );
updater_check( is_object( $info ) && $info->version === '2.16.0' && count( $requested ) === 1, 'The installed release is recognised with one request.' );

$manifest = new ReflectionMethod( MMGWC_Updater::class, 'fetch_from_json_manifest' );
$manifest->setAccessible( true );
$manifest_data = array( 'version' => '3.0.0', 'download_url' => 'https://updates.example/' . $zip_name, 'package_sha256' => hash( 'sha256', 'three' ), 'package_signature' => updater_sign( '3.0.0', 'three' ) );
$responses['https://updates.example/info.json'] = json_encode( $manifest_data );
updater_check( is_object( $manifest->invoke( null, 'https://updates.example/info.json' ) ), 'A signed update file is offered.' );
unset( $manifest_data['package_signature'] );
$responses['https://updates.example/info.json'] = json_encode( $manifest_data );
updater_check( $manifest->invoke( null, 'https://updates.example/info.json' ) === false, 'An update file without a signature is not offered.' );

// Folder handling during an update.
final class Test_Filesystem {
	public function exists( string $path ): bool { return file_exists( rtrim( $path, '/' ) ); }
	public function move( string $from, string $to ): bool { return rename( rtrim( $from, '/' ), rtrim( $to, '/' ) ); }
}
$wp_filesystem = new Test_Filesystem();
$work = sys_get_temp_dir() . '/mmgwc-folder-test-' . bin2hex( random_bytes( 4 ) );
mkdir( $work . '/mmg-checkout-woocommerce', 0777, true );
file_put_contents( $work . '/mmg-checkout-woocommerce/mmg-checkout-woocommerce.php', '<?php' );

$result = MMGWC_Updater::keep_installed_folder( $work . '/mmg-checkout-woocommerce/', $work, null, array( 'plugin' => 'mmg-checkout-woocommerce.php' ) );
updater_check( $result === $work . '/mmg-checkout-woocommerce/', 'A plugin installed without a folder keeps the package as unpacked.' );

$basename_override = 'MMG-Checkout-Woocommerce-Guyana-main/mmg-checkout-woocommerce.php';
MMGWC_Updater::init( dirname( __DIR__ ) . '/mmg-checkout-woocommerce.php' );
$result = MMGWC_Updater::keep_installed_folder( $work . '/mmg-checkout-woocommerce/', $work, null, array( 'plugin' => $basename_override ) );
updater_check( $result === $work . '/MMG-Checkout-Woocommerce-Guyana-main/', 'The package is moved into the folder the plugin is installed in.' );
updater_check( is_file( $work . '/MMG-Checkout-Woocommerce-Guyana-main/mmg-checkout-woocommerce.php' ), 'The moved package still holds the main plugin file.' );

$result = MMGWC_Updater::keep_installed_folder( $work . '/other/', $work, null, array( 'plugin' => 'other/other.php' ) );
updater_check( $result === $work . '/other/', 'Other plugin updates are left alone.' );

$basename_override = 'mmg-checkout-woocommerce/mmg-checkout-woocommerce.php';
MMGWC_Updater::init( dirname( __DIR__ ) . '/mmg-checkout-woocommerce.php' );
$result = MMGWC_Updater::keep_installed_folder( $work . '/MMG-Checkout-Woocommerce-Guyana-main/', $work, null, array( 'plugin' => $basename_override ) );
updater_check( $result === $work . '/mmg-checkout-woocommerce/', 'The standard folder name is restored when that is the installed folder.' );

array_map( 'unlink', glob( $work . '/*/*' ) ?: array() );
array_map( 'rmdir', glob( $work . '/*' ) ?: array() );
rmdir( $work );

if ( $failures > 0 ) {
	fwrite( STDERR, "{$failures} of {$tests} updater integrity tests failed.\n" );
	exit( 1 );
}

fwrite( STDOUT, "All {$tests} updater integrity tests passed.\n" );
