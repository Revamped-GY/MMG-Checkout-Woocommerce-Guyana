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
	 * A payment MMG itself confirmed (MMG Checkout, an approval request, Transaction Lookup) outranks a transaction ID
	 * a customer typed for an MMG transfer order. When a transfer order holds the claim, the confirmed order takes it
	 * and the transfer order is held for staff with a note. Any other holder keeps it.
	 */
	public static function take_from_transfer_order( string $transaction_id, int $order_id ): bool {
		$key = self::key( $transaction_id );
		// A cancelled transfer order can free the claim between the read and the swap, so look again.
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$owner = MMGWC_Atomic_Option::reserved_value( $key );
			if ( $owner === null ) {
				if ( self::reserve( $transaction_id, $order_id ) ) {
					return true;
				}
				continue;
			}
			if ( (int) $owner === $order_id ) {
				return true;
			}
			$holder = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $owner ) : false;
			if ( ! $holder instanceof WC_Order || $holder->get_payment_method() !== 'mmg_transfer' ) {
				return false;
			}
			if ( ! MMGWC_Atomic_Option::replace_reserved_value( $key, $owner, (string) $order_id ) ) {
				continue;
			}
			$note = sprintf( 'MMG confirmed that transaction %1$s paid order #%2$d, so it cannot pay this order. Contact the customer before you ship.', $transaction_id, $order_id );
			if ( $holder->has_status( array( 'on-hold', 'pending' ) ) ) {
				$holder->add_order_note( $note );
			} else {
				$holder->update_status( 'on-hold', $note );
			}
			return true;
		}
		return false;
	}

	/**
	 * The order holding the claim, or 0 when the ID is free.
	 */
	public static function owner( string $transaction_id ): int {
		return (int) MMGWC_Atomic_Option::reserved_value( self::key( $transaction_id ) );
	}
}
