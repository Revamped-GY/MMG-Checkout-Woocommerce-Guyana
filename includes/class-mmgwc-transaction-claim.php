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
	// The transaction ID an MMG transfer order recorded (WC_Gateway_MMGWC_Transfer::META_TXN_ID).
	public const TRANSFER_META = '_mmg_transfer_transaction_id';

	public static function canonical( string $transaction_id ): string {
		$id = ltrim( strtoupper( (string) preg_replace( '/[\s\-.\/#]+/', '', $transaction_id ) ), '0' );
		return $id === '' ? '0' : $id;
	}

	public static function key( string $transaction_id ): string {
		return self::PREFIX . hash( 'sha256', self::canonical( $transaction_id ) );
	}

	/**
	 * Takes the claim for this order. A claim left by an order that no longer exists (deleted, or its bin emptied
	 * before this version could release it) is taken over, because that order can no longer be paid or shipped;
	 * $replaced then names that order, so the caller can ask staff to check the payment date.
	 */
	public static function reserve( string $transaction_id, int $order_id, ?int &$replaced = null ): bool {
		$replaced = 0;
		$key = self::key( $transaction_id );
		if ( MMGWC_Atomic_Option::reserve( $key, (string) $order_id ) ) {
			return true;
		}
		$owner = MMGWC_Atomic_Option::reserved_value( $key );
		if ( $owner === null ) {
			return MMGWC_Atomic_Option::reserve( $key, (string) $order_id );
		}
		if ( (int) $owner > 0 && function_exists( 'wc_get_order' ) && ! wc_get_order( (int) $owner ) && MMGWC_Atomic_Option::replace_reserved_value( $key, $owner, (string) $order_id ) ) {
			$replaced = (int) $owner;
			return true;
		}
		return (int) $owner > 0 && (int) $owner !== $order_id && self::is_closed_transfer( (int) $owner, $transaction_id )
			&& MMGWC_Atomic_Option::replace_reserved_value( $key, $owner, (string) $order_id );
	}

	/** A cancelled or failed transfer order frees its ID. This finds one whose release did not run. */
	private static function is_closed_transfer( int $owner, string $transaction_id ): bool {
		$holder = function_exists( 'wc_get_order' ) ? wc_get_order( $owner ) : false;
		if ( ! $holder instanceof WC_Order || ! in_array( $holder->get_status(), array( 'cancelled', 'failed' ), true ) ) {
			return false;
		}
		foreach ( array( MMGWC_META_PROCESSED_TXN_ID, MMGWC_META_REVIEW_TXN_ID ) as $meta_key ) {
			$recorded = (string) $holder->get_meta( $meta_key );
			if ( $recorded !== '' && self::canonical( $recorded ) === self::canonical( $transaction_id ) ) {
				return false;
			}
		}
		$typed = (string) $holder->get_meta( self::TRANSFER_META );
		return $typed !== '' ? self::canonical( $typed ) === self::canonical( $transaction_id ) : $holder->get_payment_method() === 'mmg_transfer';
	}

	public static function release( string $transaction_id, int $order_id ): void {
		MMGWC_Atomic_Option::delete_if_owned( self::key( $transaction_id ), (string) $order_id );
	}

	/**
	 * A payment MMG tied to its order (a hosted checkout callback, an approval request's own reference) outranks a
	 * transaction ID a customer typed for an MMG transfer order. When an order that recorded this ID as an MMG transfer
	 * holds the claim (even if staff changed its payment method since), the confirmed order takes it. The transfer
	 * order gets a note and, when it was already marked paid, goes back on hold. Any other holder keeps the claim.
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
			if ( ! $holder instanceof WC_Order || self::canonical( (string) $holder->get_meta( self::TRANSFER_META ) ) !== self::canonical( $transaction_id ) ) {
				return false;
			}
			if ( ! MMGWC_Atomic_Option::replace_reserved_value( $key, $owner, (string) $order_id ) ) {
				continue;
			}
			$note = sprintf( 'MMG confirmed that transaction %1$s paid order #%2$d, so it cannot pay this order. Contact the customer before you ship.', $transaction_id, $order_id );
			// Staff may have saved this order as paid since it was read: decide on the stored order.
			$fresh = class_exists( 'MMGWC_Payment_Context' ) && method_exists( 'MMGWC_Payment_Context', 'fresh_order' ) ? MMGWC_Payment_Context::fresh_order( (int) $owner ) : false;
			$holder = $fresh instanceof WC_Order ? $fresh : $holder;
			$paid = function_exists( 'wc_get_is_paid_statuses' ) ? (array) wc_get_is_paid_statuses() : array( 'processing', 'completed' );
			if ( in_array( $holder->get_status(), $paid, true ) ) {
				$holder->update_status( 'on-hold', $note );
			} else {
				// Not marked paid: leave on-hold, pending, binned, cancelled or refunded orders where they are.
				$holder->add_order_note( $note );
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
