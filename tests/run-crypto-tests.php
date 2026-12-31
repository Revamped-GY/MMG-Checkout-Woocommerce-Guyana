<?php
/**
 * The encryption of messages to and from the MMG payment page.
 * Usage: php tests/run-crypto-tests.php
 */
define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/includes/class-mmgwc-crypto.php';

$failures = 0;
function check( $condition, string $name ): void {
	global $failures;
	if ( ! $condition ) {
		$failures++;
		echo "FAIL: {$name}\n";
	}
}
/** Whether a message is refused, with an exception or an empty result. */
function refused( string $ciphertext, string $private_key ): bool {
	try {
		return MMGWC_Crypto::decrypt_oaep_sha256( $ciphertext, $private_key ) === '';
	} catch ( Throwable $e ) {
		return true;
	}
}
$pair = static function (): array {
	$key = openssl_pkey_new( array( 'private_key_bits' => 4096, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
	openssl_pkey_export( $key, $private );
	return array( $private, openssl_pkey_get_details( $key )['key'] );
};
list( $private, $public ) = $pair();
list( $other_private ) = $pair();

$message = '{"merchantTransactionId":"123","amount":"5000.00","note":"Déjà vu"}';
$sealed = MMGWC_Crypto::encrypt_oaep_sha256( $message, $public );
check( strlen( $sealed ) === 512, 'A message is as long as the key' );
check( MMGWC_Crypto::decrypt_oaep_sha256( $sealed, $private ) === $message, 'A message is read back unchanged' );
check( $sealed !== MMGWC_Crypto::encrypt_oaep_sha256( $message, $public ), 'The same message never looks the same twice' );
foreach ( array( 1, 256, 511 ) as $position ) {
	$changed = $sealed;
	$changed[ $position ] = chr( ord( $changed[ $position ] ) ^ 1 );
	check( refused( $changed, $private ), "A message changed at byte {$position} is refused" );
}
check( refused( $sealed, $other_private ), 'Another key cannot read the message' );

// A message sealed by OpenSSL itself, with SHA-256 for the label and the mask.
$files = array();
foreach ( array( 'key' => $public, 'in' => $message, 'out' => '' ) as $name => $content ) {
	$files[ $name ] = (string) tempnam( sys_get_temp_dir(), 'mmg' );
	file_put_contents( $files[ $name ], $content );
}
exec( sprintf( 'openssl pkeyutl -encrypt -pubin -inkey %s -in %s -out %s -pkeyopt rsa_padding_mode:oaep -pkeyopt rsa_oaep_md:sha256 -pkeyopt rsa_mgf1_md:sha256 2>&1', escapeshellarg( $files['key'] ), escapeshellarg( $files['in'] ), escapeshellarg( $files['out'] ) ), $output, $exit );
if ( $exit === 0 ) {
	check( MMGWC_Crypto::decrypt_oaep_sha256( (string) file_get_contents( $files['out'] ), $private ) === $message, 'A message sealed by OpenSSL is read' );
} else {
	echo "Skipped: the openssl command is not available.\n";
}
array_map( 'unlink', $files );

if ( $failures > 0 ) {
	exit( 1 );
}
echo "Encryption tests passed\n";
