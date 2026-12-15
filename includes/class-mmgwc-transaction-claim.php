<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One live MMG payment pays one order, whichever payment method recorded it. MMG Checkout, approval requests and
 * MMG transfer all reserve this claim before they accept a transaction ID. It is keyed on the ID without spaces,
 * hyphens, dots, slashes, "#" or leading zeros, so "0123-4567" and "1234567" are the same payment.
 */
final class MMGWC_Transaction_Claim {
	private const PREFIX = 'mmgwc_payment_claim_';

	public static function canonical( string $transaction_id ): string {
		$id = ltrim( strtoupper( (string) preg_replace( '/[\s\-.\/#]+/', '', $transaction_id ) ), '0' );
		return $id === '' ? '0' : $id;
	}

	public static function key( string $transaction_id ): string {
		return self::PREFIX . hash( 'sha256', self::canonical( $transaction_id ) );
	}

	public static function reserve( string $transaction_id, int $order_id ): bool {
		return MMGWC_Atomic_Option::reserve( self::key( $transaction_id ), (string) $order_id );
	}

	public static function release( string $transaction_id, int $order_id ): void {
		MMGWC_Atomic_Option::delete_if_owned( self::key( $transaction_id ), (string) $order_id );
	}

	/**
	 * The order holding the claim, or 0 when the ID is free.
	 */
	public static function owner( string $transaction_id ): int {
		return (int) MMGWC_Atomic_Option::reserved_value( self::key( $transaction_id ) );
	}
}
