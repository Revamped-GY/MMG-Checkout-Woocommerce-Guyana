<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MMGWC_QR_Payments_Admin {
	private const CAP = 'mmgwc_access_qr_payments';

	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}

		add_action( 'admin_post_mmgwc_qr_create', array( __CLASS__, 'handle_create' ) );
		add_action( 'admin_post_mmgwc_qr_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_mmgwc_qr_settings', array( __CLASS__, 'handle_settings' ) );
	}

	public static function handle_create(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'mmg-checkout-woocommerce' ) );
		}
		check_admin_referer( 'mmgwc_qr_create' );

		$type = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['type'] ) ) : 'amount';
		$label = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['label'] ) ) : 'MMG Payment';
		$amount = isset( $_POST['amount'] ) ? wc_format_decimal( wp_unslash( (string) $_POST['amount'] ), wc_get_price_decimals() ) : '';
		$product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
		$variation_id = isset( $_POST['variation_id'] ) ? absint( $_POST['variation_id'] ) : 0;
		$qty = isset( $_POST['qty'] ) ? max( 1, absint( $_POST['qty'] ) ) : 1;

		$expires_days = isset( $_POST['expires_days'] ) ? max( 1, absint( $_POST['expires_days'] ) ) : 7;
		$expires_days = min( $expires_days, 30 );
		$one_time = isset( $_POST['one_time'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['one_time'] ) ) : 'yes';

		$tpl = array(
			'type'         => $type,
			'label'        => $label,
			'amount'       => $amount,
			'product_id'   => $product_id,
			'variation_id' => $variation_id,
			'qty'          => $qty,
			'one_time'     => ( $one_time === 'no' ) ? 'no' : 'yes',
			'order_id'     => 0,
			'created_at'   => time(),
			'expires_at'   => time() + ( DAY_IN_SECONDS * $expires_days ),
		);

		$valid = MMGWC_QR_Payments::validate_template_for_admin( $tpl );
		if ( is_wp_error( $valid ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-qr-payments&notice=error&msg=' . rawurlencode( $valid->get_error_message() ) ) );
			exit;
		}

		$ttl   = (int) ( DAY_IN_SECONDS * $expires_days );
		$token = MMGWC_QR_Payments::create_template( $tpl, $ttl );

		// If checkout fallback mode is enabled, create the WooCommerce order now so the generated link is a normal
		// /checkout/order-pay/... URL instead of the custom mmgwc_qr query token.
		if ( MMGWC_QR_Payments::should_use_checkout_fallback() ) {
			$order = MMGWC_QR_Payments::maybe_create_checkout_order_for_token( $token, $tpl, $ttl );
			if ( ! $order ) {
				wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-qr-payments&notice=error&msg=' . rawurlencode( 'Could not create the checkout order for this QR. Please try again or contact support.' ) ) );
				exit;
			}
		}

		wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-qr-payments&notice=created&token=' . rawurlencode( $token ) ) );
		exit;
	}

	public static function handle_delete(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'mmg-checkout-woocommerce' ) );
		}
		check_admin_referer( 'mmgwc_qr_delete' );

		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['token'] ) ) : '';
		if ( $token ) {
			MMGWC_QR_Payments::delete_template( $token );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-qr-payments&notice=deleted' ) );
		exit;
	}

	
	public static function handle_settings(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'mmg-checkout-woocommerce' ) );
		}
		check_admin_referer( 'mmgwc_qr_settings' );

		$enabled = isset( $_POST['qr_checkout_fallback'] ) ? 'yes' : 'no';

		// Merge-style update so gateway/secret settings are never overwritten.
		MMGWC_Settings::update_partial( array( 'qr_checkout_fallback' => $enabled ) );

		wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-qr-payments&notice=settings_saved' ) );
		exit;
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'mmg-checkout-woocommerce' ) );
		}

		$notice = isset( $_GET['notice'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		// Only allow a fixed set of notice keys so an attacker can't plant arbitrary content via URL.
		if ( ! in_array( $notice, array( 'created', 'settings_saved', 'deleted', 'error' ), true ) ) {
			$notice = '';
		}
		$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $token !== '' && ! preg_match( '/^[A-Za-z0-9]{10,128}$/', $token ) ) {
			$token = '';
		}

		echo '<div class="wrap mmgwc-wrap">';
		MMGWC_Admin_UI::brandbar( 'QR payments', array( 'lead' => 'Links and QR codes that take customers straight to pay for an amount or a product.' ) );

		$messages = array(
			'settings_saved' => array( 'success', 'Link type saved.' ),
			'deleted'        => array( 'success', 'QR link deleted.' ),
			'error'          => array( 'error', 'That did not work. Check the details and try again.' ),
		);
		if ( isset( $messages[ $notice ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $messages[ $notice ][0] ) . '"><p>' . esc_html( $messages[ $notice ][1] ) . '</p></div>';
		}

		if ( $notice === 'created' && $token ) {
			$link = MMGWC_QR_Payments::public_link( $token );
			$qr   = MMGWC_QR_Payments::qr_image_url( $link );
			// Allow the local SVG data: URI for the QR image only.
			$qr_src = strpos( $qr, 'data:image/svg+xml;base64,' ) === 0 ? $qr : esc_url( $qr );
			echo '<section class="mmgwc-status is-live"><p class="mmgwc-status-title"><span class="mmgwc-status-dot" aria-hidden="true"></span>QR link created</p>';
			echo '<div class="mmgwc-qr-result">';
			if ( $qr_src !== '' ) {
				echo '<img src="' . esc_attr( $qr_src ) . '" alt="QR code for the new payment link" width="160" height="160">';
			}
			echo '<div><p>Share the link or the QR code with your customer.</p>';
			echo '<div class="mmgwc-copyfield"><input type="text" readonly value="' . esc_attr( $link ) . '" aria-label="Payment link">';
			echo '<button type="button" class="button" data-mmgwc-copy="' . esc_attr( $link ) . '" hidden>Copy link</button></div>';
			echo '<p><a href="' . esc_url( $link ) . '" target="_blank" rel="noopener noreferrer">Open the link</a></p></div>';
			echo '</div></section>';
		}

		echo '<div class="mmgwc-columns is-wide-start">';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Create a QR link</h2><p>For a set amount, such as a deposit, or for one of your products.</p></div></div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mmgwc_qr_create" />';
		wp_nonce_field( 'mmgwc_qr_create' );
		echo '<div class="mmgwc-grid">';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-qr-type">Customer pays for</label><select id="mmgwc-qr-type" name="type"><option value="amount">A set amount</option><option value="product">A product</option></select></div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-qr-label">Name</label><input id="mmgwc-qr-label" type="text" name="label" value="MMG Payment" /><p class="mmgwc-hint">The customer sees this.</p></div>';
		echo '</div>';
		echo '<div class="mmgwc-field" data-mmgwc-when="mmgwc-qr-type=amount"><label class="mmgwc-label" for="mmgwc-qr-amount">Amount</label><input type="text" id="mmgwc-qr-amount" name="amount" inputmode="decimal" placeholder="5000" /><p class="mmgwc-hint">In your store currency.</p></div>';
		echo '<div class="mmgwc-grid" data-mmgwc-when="mmgwc-qr-type=product">';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-qr-product-id">Product ID</label><input id="mmgwc-qr-product-id" type="number" name="product_id" min="1" /><p class="mmgwc-hint">Shown under the product name in Products.</p></div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-qr-variation-id">Variation ID</label><input type="number" id="mmgwc-qr-variation-id" name="variation_id" min="1" /><p class="mmgwc-hint">Only for a product with variations.</p></div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-qr-qty">Quantity</label><input id="mmgwc-qr-qty" type="number" name="qty" value="1" min="1" /></div>';
		echo '</div>';
		echo '<div class="mmgwc-grid">';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-qr-expires-days">Link works for</label><input type="number" id="mmgwc-qr-expires-days" name="expires_days" value="7" min="1" max="30" /><p class="mmgwc-hint">Days, from 1 to 30.</p></div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-qr-one-time">Each scan</label><select id="mmgwc-qr-one-time" name="one_time"><option value="yes">Reuses one order until it is paid (recommended)</option><option value="no">Creates a new order</option></select></div>';
		echo '</div>';
		echo '<div class="mmgwc-form-actions"><button class="button button-primary" type="submit">Create QR link</button></div>';
		echo '</form></section>';

		echo '<div class="mmgwc-stack">';
		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>How it works</h2></div></div>';
		echo '<ol class="mmgwc-steps">';
		echo '<li>Create a link for an amount or a product.</li>';
		echo '<li>Share the link or the QR code with your customer.</li>';
		echo '<li>Scanning it creates an order and opens MMG Checkout. With WooCommerce checkout links on, the customer sees your checkout first.</li>';
		echo '<li>The order updates here once MMG confirms the payment.</li>';
		echo '</ol></section>';

		$settings = get_option( MMGWC_SETTINGS_OPTION_KEY, array() );
		$fallback = is_array( $settings ) && isset( $settings['qr_checkout_fallback'] ) && (string) $settings['qr_checkout_fallback'] === 'yes';
		echo '<section class="mmgwc-card"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mmgwc_qr_settings">';
		wp_nonce_field( 'mmgwc_qr_settings' );
		echo '<div class="mmgwc-field mmgwc-toggle"><label for="mmgwc-qr-fallback"><span class="mmgwc-label">Use WooCommerce checkout links</span>';
		echo '<input type="checkbox" role="switch" id="mmgwc-qr-fallback" name="qr_checkout_fallback" value="1" aria-describedby="mmgwc-qr-fallback-hint"' . checked( $fallback, true, false ) . '></label>';
		echo '<p class="mmgwc-hint" id="mmgwc-qr-fallback-hint">Turn this on if QR links stop at an error page. Security plugins, caching or host rules sometimes block the direct link. New links then open your checkout page first.</p></div>';
		echo '<div class="mmgwc-form-actions"><button class="button" type="submit">Save link type</button></div>';
		echo '</form></section>';
		echo '</div>';

		echo '</div>';

		$index = get_option( MMGWC_QR_Payments::INDEX_OPTION, array() );
		$index = is_array( $index ) ? $index : array();
		echo '<section class="mmgwc-card is-flush"><div class="mmgwc-card-head"><div><h2>Recent QR links</h2></div></div>';
		if ( empty( $index ) ) {
			MMGWC_Admin_UI::empty_state( 'dashicons-smartphone', 'No QR links yet', 'Links you create appear here.' );
		} else {
			echo '<div class="mmgwc-table-scroll"><table class="mmgwc-table is-stack"><thead><tr><th scope="col">Name</th><th scope="col">Type</th><th scope="col">Expires</th><th scope="col" class="is-end"><span class="screen-reader-text">Actions</span></th></tr></thead><tbody>';
			foreach ( array_reverse( $index, true ) as $tok => $row ) {
				$link = MMGWC_QR_Payments::public_link( (string) $tok );
				$expires_at = (int) ( $row['expires_at'] ?? 0 );
				if ( ! $expires_at ) {
					$expires = '<span class="mmgwc-sub">No expiry</span>';
				} elseif ( $expires_at < time() ) {
					$expires = MMGWC_Admin_UI::badge( 'Expired', 'bad' );
				} else {
					$expires = esc_html( wp_date( 'j M Y, g:i a', $expires_at ) );
				}
				$type = (string) ( $row['type'] ?? '' ) === 'product' ? 'Product' : 'Set amount';
				$label = (string) ( $row['label'] ?? '' );
				echo '<tr>';
				echo '<td class="is-title"><strong>' . esc_html( $label !== '' ? $label : 'QR link' ) . '</strong></td>';
				echo '<td data-label="Type">' . esc_html( $type ) . '</td>';
				echo '<td data-label="Expires">' . $expires . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				echo '<td class="is-actions"><div class="mmgwc-actions">';
				echo '<button type="button" class="button" data-mmgwc-copy="' . esc_attr( $link ) . '" hidden>Copy link</button>';
				echo '<details class="mmgwc-menu"><summary aria-label="More actions for ' . esc_attr( $label ) . '"><span class="dashicons dashicons-ellipsis" aria-hidden="true"></span></summary><div class="mmgwc-menu-list">';
				echo '<a href="' . esc_url( $link ) . '" target="_blank" rel="noopener noreferrer">Open the link</a>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				echo '<input type="hidden" name="action" value="mmgwc_qr_delete" />';
				echo '<input type="hidden" name="token" value="' . esc_attr( (string) $tok ) . '" />';
				wp_nonce_field( 'mmgwc_qr_delete' );
				echo '<button type="submit" class="is-danger" data-mmgwc-confirm="Delete this QR link? Customers who have it can no longer pay with it.">Delete</button>';
				echo '</form>';
				echo '</div></details>';
				echo '</div></td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</section>';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Link generator on a page</h2><p>These shortcodes show store managers a form that makes payment links. Customers see nothing there. To let customers pay from a page, add a button with the link of a QR payment. A link lasts 30 days at most.</p></div></div>';
		echo '<p class="mmgwc-hint">For a set amount:</p>';
		echo '<pre class="mmgwc-code">[mmgwc_qr_pay type="amount" label="Pay with MMG" amount="5000" auto_redirect="no" show_qr="yes"]</pre>';
		echo '<p class="mmgwc-hint">For a product:</p>';
		echo '<pre class="mmgwc-code">[mmgwc_qr_pay type="product" label="Buy now" product_id="123" qty="1" auto_redirect="no" show_qr="yes"]</pre>';
		echo '</section>';

		echo '</div>';
	}
}
