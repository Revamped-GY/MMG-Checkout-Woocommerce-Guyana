<?php
/**
 * QR codes for payment links. The expected values come from another QR library (qrcode for
 * Python), one for each code size at its longest text.
 * Usage: php tests/run-qr-code-tests.php
 */
define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/includes/class-mmgwc-qr-generator.php';

$expected = array(
	14 => 'faa0d29fb95151f0', // version 1
	26 => '101bd5c02976f731', // version 2
	42 => '26b2b2939faded20', // version 3
	62 => 'cb8b27da5bfa2a7e', // version 4
	84 => '63d1aa9e303adae5', // version 5
	106 => '576e8de7947812d4', // version 6
	122 => 'dbcb68695ce389c9', // version 7
	152 => '10d2f6cf32a1375a', // version 8
	180 => '9efaa16f409322fe', // version 9
	213 => '01c441b1493a4a52', // version 10
);
$failures = 0;
foreach ( $expected as $length => $hash ) {
	$text = substr( 'https://shop.example/?mmgwc_qr=' . str_repeat( '0123456789abcdef', 12 ), 0, $length );
	$rows = array_map( 'implode', MMGWC_QR_Generator::encode( $text ) );
	if ( substr( hash( 'sha256', implode( "\n", $rows ) ), 0, 16 ) !== $hash ) {
		$failures++;
		echo "FAIL: The code for {$length} characters differs from the standard\n";
	}
}
if ( MMGWC_QR_Generator::svg( str_repeat( 'a', 214 ) ) !== '' ) {
	$failures++;
	echo "FAIL: A text that does not fit gives no code\n";
}
echo $failures > 0 ? "{$failures} QR code checks failed.\n" : "All QR code checks passed.\n";
exit( $failures > 0 ? 1 : 0 );
