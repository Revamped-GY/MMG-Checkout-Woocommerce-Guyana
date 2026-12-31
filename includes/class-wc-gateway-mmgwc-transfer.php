<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Payment by MMG transfer: the customer, or someone paying for them, sends the order total to the store's MMG
 * merchant number in the MMG app and enters the transaction ID at checkout. The order waits on hold until staff
 * find the payment in the MMG merchant portal. Nothing is sent to MMG.
 */
final class WC_Gateway_MMGWC_Transfer extends WC_Payment_Gateway {
	public const ID = 'mmg_transfer';
	public const META_TXN_ID = '_mmg_transfer_transaction_id';
	public const META_PAYER_HINT = '_mmg_transfer_payer_hint';
	public const META_MERCHANT_NUMBER = '_mmg_transfer_merchant_number';
	public const META_REFUSED_ORDERS = '_mmg_transfer_refused_orders';
	public const META_PAYMENT_REFUSED_FOR = '_mmg_transfer_payment_refused_for';
	private const ORDER_LOCK_PREFIX = 'mmgwc_transfer_order_lock_';

	public function __construct() {
		$this->id = self::ID;
		$this->method_title = 'MMG Transfer with Transaction ID';
		$this->method_description = 'The customer, or someone paying for them, sends the order total to your MMG merchant number in the MMG app and enters the MMG transaction ID at checkout. The order waits on hold until you find the payment in the MMG merchant portal. Classic checkout only.';
		$this->has_fields = true;
		$this->supports = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title = (string) $this->get_option( 'title' );
		$this->description = (string) $this->get_option( 'description' );
		$this->enabled = (string) $this->get_option( 'enabled' );
		$this->icon = class_exists( 'WC_Gateway_MMGWC' ) ? WC_Gateway_MMGWC::get_gateway_icon_url() : '';

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Hooks that must work without the gateway object (emails, order screens, status changes).
	 */
	public static function init(): void {
		add_filter( 'pre_update_option_woocommerce_' . self::ID . '_settings', array( __CLASS__, 'keep_account_fields' ), 10, 2 );
		add_action( 'woocommerce_thankyou_' . self::ID, array( __CLASS__, 'thank_you' ) );
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'email_details' ), 10, 3 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'admin_details' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'release_claim' ) );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'release_claim' ) );
		add_action( 'woocommerce_before_order_object_save', array( __CLASS__, 'reclaim_before_save' ) );
		add_action( 'woocommerce_before_delete_order', array( __CLASS__, 'release_claim_on_delete' ) );
		// Classic order storage deletes orders (Empty Trash, Delete permanently, the 30-day bin clean-up) as posts.
		add_action( 'before_delete_post', array( __CLASS__, 'release_claim_for_post' ), 10, 2 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'confirm_after_save' ), 10, 4 );
		add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', array( __CLASS__, 'payment_complete_statuses' ), 10, 2 );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled' => array(
				'title' => 'Enable',
				'type' => 'checkbox',
				'label' => 'Offer payment by MMG transfer with a transaction ID',
				'default' => 'no',
			),
			'title' => array(
				'title' => 'Title',
				'type' => 'text',
				'default' => 'Pay by MMG transfer',
				'desc_tip' => true,
				'description' => 'Name of the payment method at checkout. Only administrators can change it.',
			),
			'description' => array(
				'title' => 'Description',
				'type' => 'textarea',
				'default' => 'Send the total to our MMG merchant number in the MMG app, then enter the transaction ID from the MMG receipt. Someone else can pay for you from their own MMG account.',
				'description' => 'Shown above the payment steps. Only administrators can change it, because it tells customers where to send money.',
			),
			'merchant_number' => array(
				'title' => 'MMG merchant number',
				'type' => 'text',
				'default' => '',
				'description' => 'The number customers send the payment to in the MMG app. The payment method is hidden until this is set. Only administrators can change it.',
			),
			'merchant_name' => array(
				'title' => 'Name shown in MMG',
				'type' => 'text',
				'default' => '',
				'description' => 'The business name customers see in the MMG app when they send the payment, so they can check they are paying you.',
			),
		);
	}

	public function get_icon() {
		$icon = $this->icon ? '<img class="mmgwc-gateway-icon" src="' . esc_url( WC_HTTPS::force_https_url( $this->icon ) ) . '" alt="" width="20" height="20">' : '';
		return apply_filters( 'woocommerce_gateway_icon', $icon, $this->id );
	}

	public function is_available() {
		if ( ! parent::is_available() || self::merchant_number() === '' ) {
			return false;
		}
		// Classic checkout only: the block checkout (Store API) does not show the steps or send the merchant number.
		if ( function_exists( 'WC' ) && is_object( WC() ) && method_exists( WC(), 'is_rest_api_request' ) && WC()->is_rest_api_request() ) {
			return false;
		}
		$currency = class_exists( 'MMGWC_Payment_Context' ) ? MMGWC_Payment_Context::current_checkout_currency() : '';
		return $currency === 'GYD';
	}

	public static function merchant_number(): string {
		$settings = get_option( 'woocommerce_' . self::ID . '_settings', array() );
		return is_array( $settings ) ? trim( (string) ( $settings['merchant_number'] ?? '' ) ) : '';
	}

	private static function merchant_name(): string {
		$settings = get_option( 'woocommerce_' . self::ID . '_settings', array() );
		return is_array( $settings ) ? trim( (string) ( $settings['merchant_name'] ?? '' ) ) : '';
	}

	/**
	 * Total to pay: the order's on the pay-for-order page, the cart's at checkout.
	 */
	private static function amount_due_html(): string {
		if ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ) {
			$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
			if ( $order instanceof WC_Order ) {
				return (string) $order->get_formatted_order_total();
			}
		}
		return function_exists( 'WC' ) && WC()->cart ? (string) WC()->cart->get_total() : '';
	}

	public function payment_fields() {
		if ( trim( $this->description ) !== '' ) {
			echo '<p class="mmgwc-transfer-description">' . wp_kses_post( $this->description ) . '</p>';
		}
		$name = self::merchant_name();
		echo '<p class="mmgwc-transfer-step"><strong>Step 1.</strong> In the MMG app, send <strong>' . wp_kses_post( self::amount_due_html() ) . '</strong> to merchant number <strong class="mmgwc-transfer-number">' . esc_html( self::merchant_number() ) . '</strong>' . ( $name !== '' ? ' (' . esc_html( $name ) . ')' : '' ) . '.</p>';
		echo '<p class="mmgwc-transfer-step"><strong>Step 2.</strong> Enter the transaction ID from the MMG receipt below.</p>';
		echo '<input type="hidden" name="mmgwc_transfer_to" value="' . esc_attr( self::merchant_number() ) . '">';
		woocommerce_form_field(
			'mmgwc_transfer_txn',
			array(
				'type' => 'text',
				'label' => 'MMG transaction ID',
				'required' => true,
				'class' => array( 'form-row-wide', 'mmgwc-transfer-txn-field' ),
				'input_class' => array( 'input-text' ),
				'custom_attributes' => array(
					'autocomplete' => 'off',
					'inputmode' => 'numeric',
					'spellcheck' => 'false',
					'maxlength' => '60',
				),
			),
			self::posted( 'mmgwc_transfer_txn' )
		);
		woocommerce_form_field(
			'mmgwc_transfer_payer',
			array(
				'type' => 'tel',
				'label' => 'MMG number that paid',
				'required' => false,
				'class' => array( 'form-row-wide', 'mmgwc-transfer-payer-field' ),
				'input_class' => array( 'input-text' ),
				'custom_attributes' => array(
					'inputmode' => 'numeric',
					'autocomplete' => 'off',
					'maxlength' => '18',
				),
				'description' => 'Helps us find the payment. Only the last four digits are kept.',
			),
			self::posted( 'mmgwc_transfer_payer' )
		);
		echo '<p class="mmgwc-transfer-note">Your order is confirmed when we see the payment in MMG.</p>';
	}

	/**
	 * A text field from the checkout form. WooCommerce checks the checkout nonce.
	 */
	private static function posted( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? (string) wc_clean( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	/**
	 * MMG transaction IDs are numbers, as MMG's own API reports them. Spaces, hyphens, dots, slashes and "#" copied
	 * from a receipt are removed. Leading zeros are kept for display; the shared claim ignores them.
	 */
	public static function normalise_transaction_id( string $value ): string {
		$value = (string) preg_replace( '/[\s\-.\/#]+/', '', $value );
		return preg_match( '/^\d{6,40}$/', $value ) ? $value : '';
	}

	public static function normalise_payer( string $value ): string {
		$digits = preg_replace( '/\D+/', '', $value );
		return strlen( $digits ) >= 7 && strlen( $digits ) <= 15 ? $digits : '';
	}

	public function validate_fields() {
		$txn = self::posted( 'mmgwc_transfer_txn' );
		$payer = self::posted( 'mmgwc_transfer_payer' );
		if ( self::normalise_transaction_id( $txn ) === '' ) {
			wc_add_notice( 'Enter the MMG transaction ID from the MMG receipt. It is a number of at least 6 digits.', 'error' );
			return false;
		}
		if ( trim( $payer ) !== '' && self::normalise_payer( $payer ) === '' ) {
			wc_add_notice( 'Enter the MMG number that paid as digits only, or leave it empty.', 'error' );
			return false;
		}
		return true;
	}

	/**
	 * Another order that carries a transaction ID in its order data, or 0 (-1 when orders cannot be searched). The
	 * shared claim is the real guard; this search also finds orders paid before the claim existed. It looks at
	 * transfer orders in the given statuses and at every order, binned ones included, that MMG Checkout or an
	 * approval request recorded with the ID.
	 *
	 * @param string        $transaction_id    Transaction ID.
	 * @param int           $current_order_id  Order to leave out.
	 * @param string[]|null $transfer_statuses Transfer order statuses to search; null for all but cancelled and failed.
	 * @param bool          $hosted            Whether to search MMG Checkout and approval-request orders.
	 */
	private static function order_using( string $transaction_id, int $current_order_id, ?array $transfer_statuses = null, bool $hosted = true ): int {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return -1;
		}
		$bare = ltrim( $transaction_id, '0' );
		$values = array_values( array_unique( array( $transaction_id, $bare, '0' . $bare, '00' . $bare ) ) );
		$all = function_exists( 'wc_get_order_statuses' ) ? array_keys( wc_get_order_statuses() ) : array();
		if ( $transfer_statuses === null ) {
			$transfer_statuses = $all ? array_values( array_diff( $all, array( 'wc-cancelled', 'wc-failed' ) ) ) : array( 'any' );
		}
		$searches = array();
		if ( $transfer_statuses ) {
			$searches[] = array( self::META_TXN_ID, $transfer_statuses );
		}
		foreach ( $hosted ? array( 'MMGWC_META_PROCESSED_TXN_ID', 'MMGWC_META_TXN_ID', 'MMGWC_META_REVIEW_TXN_ID' ) : array() as $constant ) {
			if ( defined( $constant ) ) {
				$searches[] = array( (string) constant( $constant ), $all ? array_merge( $all, array( 'trash' ) ) : 'any' );
			}
		}
		foreach ( $searches as $search ) {
			// meta_key, meta_value and meta_compare work with both order stores; classic storage ignores meta_query.
			$ids = wc_get_orders(
				array(
					'limit' => 5,
					'return' => 'ids',
					'status' => $search[1],
					'meta_key' => $search[0],
					'meta_value' => $values,
					'meta_compare' => 'IN',
				)
			);
			if ( ! is_array( $ids ) ) {
				return -1;
			}
			foreach ( $ids as $id ) {
				if ( (int) $id === $current_order_id ) {
					continue;
				}
				// Every match must really carry the ID. If a store or plugin ignored the filter, refuse rather than guess.
				$match = wc_get_order( (int) $id );
				if ( ! $match instanceof WC_Order || ! in_array( (string) $match->get_meta( $search[0] ), $values, true ) ) {
					return -1;
				}
				return (int) $id;
			}
		}
		return 0;
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return array( 'result' => 'failure' );
		}
		if ( ! $order->needs_payment() ) {
			return array(
				'result' => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}
		if ( class_exists( 'MMGWC_Payment_Context' ) ) {
			$closed = MMGWC_Payment_Context::closed_link_message( $order );
			if ( $closed !== '' ) {
				wc_add_notice( $closed, 'error' );
				return array( 'result' => 'failure' );
			}
		}
		if ( strtoupper( (string) $order->get_currency() ) !== 'GYD' ) {
			wc_add_notice( 'MMG transfer is available for orders in Guyana dollars only.', 'error' );
			return array( 'result' => 'failure' );
		}

		$txn = self::normalise_transaction_id( self::posted( 'mmgwc_transfer_txn' ) );
		$payer = self::normalise_payer( self::posted( 'mmgwc_transfer_payer' ) );
		if ( $txn === '' ) {
			wc_add_notice( 'Enter the MMG transaction ID from the MMG receipt.', 'error' );
			return array( 'result' => 'failure' );
		}

		// One request at a time for each order, so two quick submissions cannot each claim an ID.
		$lock_key = self::ORDER_LOCK_PREFIX . $order->get_id();
		$lock = MMGWC_Atomic_Option::acquire_lock( $lock_key, 60 );
		if ( $lock === '' ) {
			wc_add_notice( 'This order is already being placed. Wait a moment, then check your email or your account before you try again.', 'error' );
			return array( 'result' => 'failure' );
		}
		try {
			// Load the order again inside the lock: another request may have placed it a moment ago.
			$fresh = class_exists( 'MMGWC_Payment_Context' ) && method_exists( 'MMGWC_Payment_Context', 'fresh_order' ) ? MMGWC_Payment_Context::fresh_order( (int) $order->get_id() ) : wc_get_order( $order->get_id() );
			if ( ! $fresh instanceof WC_Order ) {
				return array( 'result' => 'failure' );
			}
			if ( ! $fresh->needs_payment() ) {
				return array(
					'result' => 'success',
					'redirect' => $this->get_return_url( $fresh ),
				);
			}
			return $this->place_on_hold( $fresh, $txn, $payer );
		} finally {
			MMGWC_Atomic_Option::release_lock( $lock_key, $lock );
		}
	}

	private function place_on_hold( WC_Order $order, string $txn, string $payer ): array {
		$shown_to = preg_replace( '/\D+/', '', self::posted( 'mmgwc_transfer_to' ) );
		if ( $shown_to !== preg_replace( '/\D+/', '', self::merchant_number() ) ) {
			wc_add_notice( 'Our MMG merchant number changed while you were paying. If you already sent the money, contact us with the transaction ID. Otherwise check the new number and try again.', 'error' );
			return array( 'result' => 'failure' );
		}
		$used_message = 'This MMG transaction ID is already used on another order. Check the receipt, or contact us if you think this is wrong.';
		// One MMG payment pays one order, whichever MMG payment method recorded it.
		$holder = self::order_using( $txn, (int) $order->get_id() );
		$deleted = 0;
		if ( $holder === 0 && ! MMGWC_Transaction_Claim::reserve( $txn, (int) $order->get_id(), $deleted ) ) {
			$holder = MMGWC_Transaction_Claim::owner( $txn );
			$holder = $holder > 0 ? $holder : -1;
		}
		if ( $holder !== 0 ) {
			self::note_refused( $order, $txn, $holder );
			wc_add_notice( $used_message, 'error' );
			return array( 'result' => 'failure' );
		}

		$previous = (string) $order->get_meta( self::META_TXN_ID );
		if ( $previous !== '' && MMGWC_Transaction_Claim::key( $previous ) !== MMGWC_Transaction_Claim::key( $txn ) ) {
			MMGWC_Transaction_Claim::release( $previous, (int) $order->get_id() );
		}
		// An ID freed by a cancelled or failed order may be a payment that was refunded in MMG since.
		$earlier = self::order_using( $txn, (int) $order->get_id(), array( 'wc-cancelled', 'wc-failed' ), false );
		$order->update_meta_data( self::META_TXN_ID, $txn );
		$order->update_meta_data( self::META_MERCHANT_NUMBER, self::merchant_number() );
		if ( $payer !== '' ) {
			$order->update_meta_data( self::META_PAYER_HINT, '***' . substr( $payer, -4 ) );
		} else {
			$order->delete_meta_data( self::META_PAYER_HINT );
		}
		if ( $earlier > 0 ) {
			$order->add_order_note( sprintf( 'This MMG transaction ID was also entered on order #%d, which was cancelled or failed. Check that the payment was not refunded in MMG.', $earlier ) );
		}
		if ( $deleted > 0 ) {
			$order->add_order_note( 'Warning: ' . self::deleted_warning( $txn, $deleted ) );
		}
		$order->update_status(
			'on-hold',
			sprintf(
				'MMG transfer reported. Transaction ID %1$s%2$s. Before you mark this order Processing, check in the MMG merchant portal that this transaction paid %3$s to %4$s.',
				$txn,
				$payer !== '' ? ', paid from ***' . substr( $payer, -4 ) : '',
				html_entity_decode( wp_strip_all_tags( wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' ),
				self::merchant_number()
			)
		);

		// WooCommerce logs a failed save and carries on, so read the order back before the cart is emptied.
		$saved = MMGWC_Payment_Context::fresh_order( (int) $order->get_id() );
		if ( ! $saved instanceof WC_Order || (string) $saved->get_meta( self::META_TXN_ID ) !== $txn ) {
			MMGWC_Transaction_Claim::release( $txn, (int) $order->get_id() );
			MMGWC_Logger::error( 'MMG transfer order could not be saved', array( 'order_id' => (int) $order->get_id() ) );
			wc_add_notice( 'We could not save your order. Your transaction ID is not used yet. Please try again or contact us.', 'error' );
			return array( 'result' => 'failure' );
		}

		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return array(
			'result' => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	private static function deleted_warning( string $txn, int $deleted_order_id ): string {
		return sprintf( 'MMG transaction ID %1$s was used on order #%2$d, which has since been deleted and may have been paid. Check the payment date in the MMG merchant portal before you ship.', $txn, $deleted_order_id );
	}

	/**
	 * Tells staff on both orders that a customer entered an ID another order holds, so neither ships unchecked.
	 * The holding order gets one note for each refused order, however often that customer tries again.
	 */
	private static function note_refused( WC_Order $order, string $txn, int $holder_id ): void {
		$id = (int) $order->get_id();
		$holder = $holder_id > 0 ? wc_get_order( $holder_id ) : false;
		if ( ! $holder instanceof WC_Order ) {
			return;
		}
		$refused = $holder->get_meta( self::META_REFUSED_ORDERS );
		$refused = is_array( $refused ) ? array_map( 'intval', $refused ) : array();
		if ( in_array( $id, $refused, true ) ) {
			return;
		}
		$order->add_order_note( sprintf( 'Checkout refused: the customer entered MMG transaction ID %1$s, which order #%2$d holds.', $txn, $holder_id ) );
		$holder->add_order_note( sprintf( 'Warning: the customer on order #%1$d entered MMG transaction ID %2$s at checkout and was refused because this order holds it. If both customers say they paid, check the MMG merchant portal before you ship.', $id, $txn ) );
		$refused[] = $id;
		$holder->update_meta_data( self::META_REFUSED_ORDERS, array_slice( $refused, -20 ) );
		$holder->save();
	}

	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		return new WP_Error( 'mmgwc_refunds_not_supported', 'Refunds must be processed in MMG.' );
	}

	/**
	 * A cancelled, failed or deleted order frees the transaction ID it recorded, even if staff changed its payment
	 * method since, so the payment can be used for a new order. Only the order that holds the claim frees it.
	 */
	public static function release_claim( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$txn = (string) $order->get_meta( self::META_TXN_ID );
		if ( $txn !== '' ) {
			MMGWC_Transaction_Claim::release( $txn, (int) $order->get_id() );
		}
	}

	/**
	 * Deleting an order that was never paid frees its ID. A paid order keeps the claim after it is deleted, so the
	 * old receipt cannot pay a new order unnoticed: the next order to use the ID takes it with a warning note.
	 *
	 * @param int $order_id Order being deleted.
	 */
	public static function release_claim_on_delete( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order && ! $order->get_date_paid() ) {
			self::release_claim( $order_id );
		}
	}

	/**
	 * @param int          $post_id Post being deleted.
	 * @param WP_Post|null $post    The post.
	 */
	public static function release_claim_for_post( $post_id, $post = null ): void {
		if ( $post instanceof WP_Post && $post->post_type !== 'shop_order' ) {
			return;
		}
		self::release_claim_on_delete( $post_id );
	}

	/**
	 * Another system (the REST API's set_paid, a point-of-sale or fulfilment plugin) may call payment_complete() on a
	 * transfer order. While another order holds its transaction ID, WooCommerce records no payment for it: no paid
	 * date, no "Payment via" note, no woocommerce_payment_complete action (stock, access, fulfilment). When the ID
	 * belonged to a paid order that was deleted, the first call takes the ID with a warning and records nothing; a
	 * second call goes through. Staff get one note for each order that blocks it, however often the call is retried.
	 *
	 * @param array         $statuses Statuses payment_complete() accepts.
	 * @param WC_Order|null $order    The order.
	 * @return array
	 */
	public static function payment_complete_statuses( $statuses, $order = null ) {
		if ( ! $order instanceof WC_Order || $order->get_payment_method() !== self::ID ) {
			return $statuses;
		}
		$txn = (string) $order->get_meta( self::META_TXN_ID );
		$id = (int) $order->get_id();
		$owner = $txn !== '' ? MMGWC_Transaction_Claim::owner( $txn ) : 0;
		if ( $owner <= 0 || $owner === $id ) {
			return $statuses;
		}
		$replaced = 0;
		if ( ! wc_get_order( $owner ) && MMGWC_Transaction_Claim::reserve( $txn, $id, $replaced ) && $replaced === 0 ) {
			return $statuses;
		}
		if ( $replaced === 0 ) {
			// Another order may have taken the ID in the meantime: name the order that holds it now.
			$owner = MMGWC_Transaction_Claim::owner( $txn );
		}
		$note = $replaced > 0
			? 'Payment not recorded. ' . self::deleted_warning( $txn, $replaced )
			: sprintf( 'Payment not recorded: MMG transaction ID %1$s is used on order #%2$d. One MMG payment pays one order.', $txn, $owner );
		if ( (int) $order->get_meta( self::META_PAYMENT_REFUSED_FOR ) !== $owner ) {
			$order->add_order_note( $note );
			$order->update_meta_data( self::META_PAYMENT_REFUSED_FOR, (string) $owner );
			$order->save_meta_data();
		}
		return array();
	}

	/**
	 * Checks again once a transfer order was saved as paid. A payment MMG tied to another order can take the ID in the
	 * moment between the check before the save and the save itself; the order then goes straight back on hold.
	 *
	 * @param int           $order_id Order ID.
	 * @param string        $from     Old status.
	 * @param string        $to       New status.
	 * @param WC_Order|null $order    The order.
	 */
	public static function confirm_after_save( $order_id, $from, $to, $order = null ): void {
		$paid = function_exists( 'wc_get_is_paid_statuses' ) ? (array) wc_get_is_paid_statuses() : array( 'processing', 'completed' );
		if ( ! in_array( (string) $to, $paid, true ) || in_array( (string) $from, $paid, true ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $order->get_payment_method() !== self::ID ) {
			return;
		}
		$txn = (string) $order->get_meta( self::META_TXN_ID );
		$id = (int) $order->get_id();
		$replaced = 0;
		if ( $txn === '' || ( MMGWC_Transaction_Claim::reserve( $txn, $id, $replaced ) && $replaced === 0 ) ) {
			return;
		}
		if ( $replaced > 0 ) {
			$order->update_status( 'on-hold', 'Put back on hold. ' . self::deleted_warning( $txn, $replaced ) );
			return;
		}
		$owner = MMGWC_Transaction_Claim::owner( $txn );
		if ( $owner === 0 && MMGWC_Transaction_Claim::reserve( $txn, $id ) ) {
			return;
		}
		$order->update_status( 'on-hold', sprintf( 'Put back on hold. MMG transaction ID %1$s is used on order #%2$d. One MMG payment pays one order. Check both orders in the MMG merchant portal before you ship either.', $txn, $owner ) );
	}

	/**
	 * A transfer order may only be paid, or reopened on hold, while it holds the claim on its transaction ID. A move
	 * into a paid status (Processing, Completed and any custom paid status), or into on-hold from cancelled, failed or
	 * pending, takes the claim. When another order holds the ID, a move to a paid status keeps the order's saved status
	 * (no "processing" email), a reopen to on-hold goes ahead with a warning, and both orders get a note, so staff
	 * check the payment before they ship either. This runs before the order is saved, so no later save of another
	 * copy undoes it.
	 *
	 * @param WC_Order $order Order about to be saved.
	 */
	public static function reclaim_before_save( $order ): void {
		if ( ! $order instanceof WC_Order || ! $order->get_id() || $order->get_payment_method() !== self::ID ) {
			return;
		}
		$changes = $order->get_changes();
		if ( ! isset( $changes['status'] ) ) {
			return;
		}
		$saved = method_exists( $order, 'get_base_data' ) ? $order->get_base_data() : $order->get_data();
		$from = (string) ( $saved['status'] ?? '' );
		$to = (string) $changes['status'];
		$paid = function_exists( 'wc_get_is_paid_statuses' ) ? (array) wc_get_is_paid_statuses() : array( 'processing', 'completed' );
		$to_paid = in_array( $to, $paid, true ) && ! in_array( $from, $paid, true );
		$reopened = $to === 'on-hold' && in_array( $from, array( 'cancelled', 'failed', 'pending' ), true );
		if ( ! $to_paid && ! $reopened ) {
			return;
		}
		$txn = (string) $order->get_meta( self::META_TXN_ID );
		if ( $txn === '' ) {
			return;
		}
		$id = (int) $order->get_id();
		$other = self::order_using( $txn, $id );
		$replaced = 0;
		if ( MMGWC_Transaction_Claim::reserve( $txn, $id, $replaced ) ) {
			if ( $other === 0 && $replaced === 0 ) {
				return;
			}
		} else {
			$owner = MMGWC_Transaction_Claim::owner( $txn );
			$other = $owner > 0 && $owner !== $id ? $owner : $other;
		}
		if ( $other > 0 ) {
			$warning = sprintf( 'MMG transaction ID %1$s is also used on order #%2$d. One MMG payment pays one order. Check both orders in the MMG merchant portal before you ship either.', $txn, $other );
		} elseif ( $replaced > 0 ) {
			// This order now holds the ID, so staff can mark it paid again once they have checked the payment.
			$warning = self::deleted_warning( $txn, $replaced );
		} else {
			$warning = sprintf( 'Could not confirm that MMG transaction ID %s is not used on another order. Check the MMG merchant portal before you ship.', $txn );
		}
		if ( $to === 'on-hold' ) {
			$order->add_order_note( 'Warning: ' . $warning );
		} else {
			// Keep the saved status, quietly: no status note and no email, as the customer's payment pays another order.
			$order->set_status( $from, false );
			$order->add_order_note( 'Not marked paid. ' . $warning );
			// Moving to a paid status stamped new payment and completion dates; keep the saved ones.
			$order->set_date_paid( $saved['date_paid'] ?? null );
			$order->set_date_completed( $saved['date_completed'] ?? null );
		}
		$other_order = $other > 0 ? wc_get_order( $other ) : false;
		if ( $other_order instanceof WC_Order ) {
			$other_order->add_order_note( sprintf( 'Warning: MMG transaction ID %1$s was also entered on order #%2$d. Check both orders in the MMG merchant portal before you ship either.', $txn, $id ) );
		}
	}

	/**
	 * The merchant number decides who receives the money, so only administrators change it, on every route that
	 * saves these settings (WooCommerce's Payments screen, its REST APIs, options.php).
	 *
	 * @param mixed $value     New settings.
	 * @param mixed $old_value Saved settings.
	 * @return mixed
	 */
	public static function keep_account_fields( $value, $old_value ) {
		if ( ! is_array( $value ) || ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() || current_user_can( 'manage_options' ) ) {
			return $value;
		}
		$old_value = is_array( $old_value ) ? $old_value : array();
		foreach ( array( 'merchant_number', 'merchant_name', 'title', 'description' ) as $key ) {
			if ( array_key_exists( $key, $old_value ) ) {
				$value[ $key ] = $old_value[ $key ];
			} else {
				unset( $value[ $key ] );
			}
		}
		return $value;
	}

	public static function thank_you( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $order->get_payment_method() !== self::ID ) {
			return;
		}
		$txn = (string) $order->get_meta( self::META_TXN_ID );
		if ( $order->has_status( 'on-hold' ) ) {
			echo '<p class="mmgwc-transfer-thanks">We have your MMG transaction ID <strong>' . esc_html( $txn ) . '</strong>. Your order is confirmed when we see the payment in MMG, and we email you then.</p>';
		}
	}

	/**
	 * @param WC_Order $order         Order.
	 * @param bool     $sent_to_admin Whether the email goes to the store.
	 * @param bool     $plain_text    Plain text email.
	 */
	public static function email_details( $order, $sent_to_admin = false, $plain_text = false ): void {
		if ( ! $order instanceof WC_Order || $order->get_payment_method() !== self::ID ) {
			return;
		}
		$txn = (string) $order->get_meta( self::META_TXN_ID );
		if ( $txn === '' ) {
			return;
		}
		if ( $sent_to_admin ) {
			$text = 'MMG transfer, transaction ID ' . $txn . '. Check it in the MMG merchant portal before you mark the order Processing.';
		} elseif ( $order->has_status( 'on-hold' ) ) {
			$text = 'Payment by MMG transfer, transaction ID ' . $txn . '. Your order is confirmed when we see the payment in MMG.';
		} else {
			$text = 'Payment by MMG transfer, transaction ID ' . $txn . '.';
		}
		if ( $plain_text ) {
			echo esc_html( $text ) . "\n\n";
		} else {
			echo '<p>' . esc_html( $text ) . '</p>';
		}
	}

	public static function admin_details( $order ): void {
		if ( ! $order instanceof WC_Order || $order->get_payment_method() !== self::ID ) {
			return;
		}
		$txn = (string) $order->get_meta( self::META_TXN_ID );
		$payer = (string) $order->get_meta( self::META_PAYER_HINT );
		echo '<div class="mmgwc-transfer-admin" style="clear:both;padding:12px 0 0">';
		echo '<h3>MMG transfer</h3>';
		echo '<p style="margin:0">Transaction ID: <code>' . esc_html( $txn !== '' ? $txn : 'N/A' ) . '</code><br>';
		echo 'Paid from: ' . esc_html( $payer !== '' ? $payer : 'not given' ) . '<br>';
		$paid_to = (string) $order->get_meta( self::META_MERCHANT_NUMBER );
		$paid_to = $paid_to !== '' ? $paid_to : self::merchant_number();
		echo 'Paid to: ' . esc_html( $paid_to !== '' ? $paid_to : 'N/A' ) . '</p>';
		if ( $order->has_status( 'on-hold' ) ) {
			echo '<p class="description" style="margin:8px 0 0">Find this transaction in the MMG merchant portal. When it paid the order total, change the status to Processing. If it did not, contact the customer before you cancel.</p>';
		}
		echo '</div>';
	}
}
