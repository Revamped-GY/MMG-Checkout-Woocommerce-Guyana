<?php
// Sign a built ZIP with the base64 Ed25519 seed on standard input:  php bin/sign.php <version> <zip> < key
// Fails when the key does not match a public key in the plugin.
define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
function apply_filters( string $hook, $value ) { return $value; }
require dirname( __DIR__ ) . '/includes/class-mmgwc-updater.php';

$seed = base64_decode( trim( (string) stream_get_contents( STDIN ) ), true );
$hash = isset( $argv[2] ) && is_file( $argv[2] ) ? hash_file( 'sha256', $argv[2] ) : false;
if ( ! is_string( $seed ) || strlen( $seed ) !== SODIUM_CRYPTO_SIGN_SEEDBYTES || ! is_string( $hash ) ) {
	fwrite( STDERR, "Give the signing key on standard input and name the version and the ZIP.\n" );
	exit( 1 );
}

$secret    = sodium_crypto_sign_secretkey( sodium_crypto_sign_seed_keypair( $seed ) );
$signature = base64_encode( sodium_crypto_sign_detached( MMGWC_Updater::signed_text( $argv[1], $hash ), $secret ) );
if ( ! MMGWC_Updater::is_signed( $argv[1], $hash, $signature ) ) {
	fwrite( STDERR, "This signing key does not match the plugin.\n" );
	exit( 1 );
}
echo $signature, "\n";
