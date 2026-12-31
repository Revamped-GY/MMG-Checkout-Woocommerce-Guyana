<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MMGWC_Payment_Requests {
	private const CAP = 'mmgwc_access_payment_requests';

	public static function init(): void {
		// These run on the store's order-pay page. A changed price must be set
		// before WooCommerce takes the payment at priority 20.
		add_action( 'wp', array( __CLASS__, 'refresh_prices_on_pay_page' ), 6 );
		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'filter_available_gateways' ), 20, 1 );

		if ( ! is_admin() ) {
			return;
		}

		add_action( 'admin_post_mmgwc_create_payment_request', array( __CLASS__, 'handle_create_request' ) );
		add_action( 'admin_post_mmgwc_send_payment_request', array( __CLASS__, 'handle_send_request' ) );

		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ), 20 ); // After WooCommerce registers its scripts.
	}

	public static function enqueue_assets( string $hook ): void {
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		if ( $page !== 'mmgwc-payment-requests' && $page !== 'mmgwc-payment-request-create' ) {
			return;
		}

		// WooCommerce enhanced select (SelectWoo) for product and customer search fields.
		if ( wp_script_is( 'wc-enhanced-select', 'registered' ) ) {
			wp_enqueue_script( 'wc-enhanced-select' );
		}
		if ( wp_style_is( 'woocommerce_admin_styles', 'registered' ) ) {
			wp_enqueue_style( 'woocommerce_admin_styles' );
		}

		wp_enqueue_script(
			'mmgwc-admin-payment-requests',
			MMGWC_PLUGIN_URL . 'assets/js/admin-payment-requests.js',
			array( 'jquery' ),
			MMGWC_VERSION,
			true
		);
	}

	/**
	 * Status filters on the list. Each maps to one or more WooCommerce statuses.
	 *
	 * @return array<string,array{0:string,1:array<int,string>}>
	 */
	private static function list_filters(): array {
		return array(
			''          => array( 'All', array() ),
			'unpaid'    => array( 'Unpaid', array( 'pending', 'failed' ) ),
			'on-hold'   => array( 'On hold', array( 'on-hold' ) ),
			'paid'      => array( 'Paid', array( 'processing', 'completed' ) ),
			'cancelled' => array( 'Cancelled', array( 'cancelled' ) ),
		);
	}

	private static function request_query( array $statuses, array $extra = array() ) {
		$args = array_merge( array(
			'paginate'   => true,
			'orderby'    => 'date_created',
			'order'      => 'DESC',
			'meta_query' => array(
				array(
					'key'   => MMGWC_META_PAYMENT_REQUEST,
					'value' => 'yes',
				),
			),
		), $extra );
		if ( ! empty( $statuses ) ) {
			$args['status'] = $statuses;
		}
		return wc_get_orders( $args );
	}

	public static function render_list(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'mmg-checkout-woocommerce' ) );
		}

		$filters = self::list_filters();
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		if ( isset( $filters[ $status ] ) ) {
			$statuses = $filters[ $status ][1];
		} else {
			// Older links name a single WooCommerce status.
			$statuses = $status !== '' ? array( $status ) : array();
		}
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$create_url = admin_url( 'admin.php?page=mmgwc-payment-request-create' );
		$base_url = admin_url( 'admin.php?page=mmgwc-payment-requests' );

		echo '<div class="wrap mmgwc-wrap">';
		MMGWC_Admin_UI::brandbar( 'Payment requests', array(
			'lead'    => 'Invoices that customers pay through an MMG link.',
			'actions' => array( array( 'label' => 'Create payment request', 'url' => $create_url, 'primary' => true, 'icon' => 'dashicons-plus-alt2' ) ),
		) );

		$notice = isset( $_GET['mmgwc_notice'] ) ? sanitize_key( wp_unslash( $_GET['mmgwc_notice'] ) ) : '';
		if ( $notice === 'created' ) {
			$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
			if ( $order_id ) {
				echo '<div class="notice notice-success"><p>Payment request created for order #' . esc_html( (string) $order_id ) . '.</p></div>';
			}
		} elseif ( $notice === 'sent' ) {
			echo '<div class="notice notice-success"><p>Payment request email sent.</p></div>';
		} elseif ( $notice === 'send_failed' ) {
			echo '<div class="notice notice-error"><p>The email was not sent. Check the site\'s email settings.</p></div>';
		}

		if ( ! function_exists( 'wc_get_orders' ) ) {
			echo '<p>WooCommerce is not active.</p></div>';
			return;
		}

		$results = self::request_query( $statuses, array( 'limit' => 25, 'page' => $paged ) );
		$orders = is_object( $results ) && isset( $results->orders ) ? (array) $results->orders : array();
		$total = is_object( $results ) && isset( $results->total ) ? (int) $results->total : 0;
		$total_pages = is_object( $results ) && isset( $results->max_num_pages ) ? (int) $results->max_num_pages : 1;

		echo '<section class="mmgwc-card is-flush" aria-label="Payment requests">';
		echo '<div class="mmgwc-toolbar"><ul class="mmgwc-segments">';
		foreach ( $filters as $key => $filter ) {
			// The list already holds the count for the selected filter.
			$count = $filter[1] === $statuses ? $total : self::request_query( $filter[1], array( 'limit' => 1, 'return' => 'ids' ) );
			$count = is_object( $count ) ? (int) $count->total : (int) $count;
			$url = $key === '' ? $base_url : add_query_arg( 'status', $key, $base_url );
			echo '<li><a href="' . esc_url( $url ) . '"' . ( $key === $status ? ' aria-current="page"' : '' ) . '>' . esc_html( $filter[0] ) . ' <span class="mmgwc-count">' . esc_html( number_format_i18n( $count ) ) . '</span></a></li>';
		}
		echo '</ul></div>';

		if ( empty( $orders ) ) {
			if ( $status === '' ) {
				MMGWC_Admin_UI::empty_state( 'dashicons-email-alt', 'No payment requests yet', 'Create an invoice and send the customer a link to pay it with MMG.', '<a class="button button-primary" href="' . esc_url( $create_url ) . '">Create payment request</a>' );
			} else {
				MMGWC_Admin_UI::empty_state( 'dashicons-filter', 'No requests with this status', 'Choose another status above to see more requests.' );
			}
			echo '</section></div>';
			return;
		}

		echo '<div class="mmgwc-table-scroll"><table class="mmgwc-table is-stack"><thead><tr>';
		echo '<th scope="col">Request</th><th scope="col">Status</th><th scope="col" class="is-num">Total</th><th scope="col">Created</th><th scope="col">Expires</th><th scope="col" class="is-end"><span class="screen-reader-text">Actions</span></th>';
		echo '</tr></thead><tbody>';

		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$order_id = $order->get_id();
			$email = (string) $order->get_billing_email();
			if ( $email === '' ) {
				$email = (string) $order->get_meta( '_mmg_payment_request_customer_email' );
			}
			$name = trim( $order->get_formatted_billing_full_name() );
			$created = $order->get_date_created();
			$expires_at = (int) $order->get_meta( MMGWC_META_PR_EXPIRES_AT );
			$unpaid = in_array( $order->get_status(), array( 'pending', 'failed' ), true );
			if ( ! $expires_at ) {
				$expires = '<span class="mmgwc-sub">No expiry</span>';
			} elseif ( $unpaid && time() > $expires_at ) {
				$expires = MMGWC_Admin_UI::badge( 'Expired', 'bad' );
			} else {
				$expires = esc_html( wp_date( 'j M Y', $expires_at ) );
			}
			$pay_url = $order->get_checkout_payment_url();

			echo '<tr>';
			echo '<td class="is-title"><a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>';
			echo '<span class="mmgwc-sub">' . esc_html( $name !== '' ? $name . ', ' . $email : ( $email !== '' ? $email : 'No customer email' ) ) . '</span></td>';
			echo '<td data-label="Status">' . MMGWC_Admin_UI::order_status_badge( $order->get_status() ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge escapes.
			echo '<td class="is-num" data-label="Total">' . wp_kses_post( $order->get_formatted_order_total() ) . '</td>';
			echo '<td data-label="Created">' . esc_html( $created ? $created->date_i18n( 'j M Y' ) : '' ) . '</td>';
			echo '<td data-label="Expires">' . $expires . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.

			echo '<td class="is-actions"><div class="mmgwc-actions">';
			echo '<button type="button" class="button" data-mmgwc-copy="' . esc_attr( $pay_url ) . '" hidden>Copy link</button>';
			echo '<details class="mmgwc-menu"><summary aria-label="More actions for order #' . esc_attr( $order->get_order_number() ) . '"><span class="dashicons dashicons-ellipsis" aria-hidden="true"></span></summary><div class="mmgwc-menu-list">';
			echo '<a href="' . esc_url( $pay_url ) . '" target="_blank" rel="noopener">Open payment page</a>';
			echo '<a href="' . esc_url( $order->get_edit_order_url() ) . '">Edit order</a>';
			if ( $email !== '' && $unpaid ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				echo '<input type="hidden" name="action" value="mmgwc_send_payment_request" />';
				echo '<input type="hidden" name="order_id" value="' . esc_attr( (string) $order_id ) . '" />';
				wp_nonce_field( 'mmgwc_send_payment_request_' . $order_id );
				echo '<button type="submit">Email the link to the customer</button>';
				echo '</form>';
			}
			echo '</div></details>';
			echo '</div></td>';
			echo '</tr>';
		}

		echo '</tbody></table></div>';
		MMGWC_Admin_UI::table_foot( sprintf( _n( '%s request', '%s requests', $total, 'mmg-checkout-woocommerce' ), number_format_i18n( $total ) ), $paged, $total_pages, $base_url, array( 'status' => $status ) );
		echo '</section></div>';
	}

	public static function render_create(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'mmg-checkout-woocommerce' ) );
		}

		$created_order_id = isset( $_GET['created_order_id'] ) ? absint( $_GET['created_order_id'] ) : 0;
		$order = $created_order_id ? wc_get_order( $created_order_id ) : null;
		if ( ! self::is_payment_request_order( $order ) ) {
			$order = null;
		}
		$list_url = admin_url( 'admin.php?page=mmgwc-payment-requests' );

		echo '<div class="wrap mmgwc-wrap">';
		MMGWC_Admin_UI::brandbar( 'Create payment request', array(
			'lead'    => 'Make an invoice order and send the customer a link to pay it with MMG. The order updates when MMG confirms the payment.',
			'actions' => array( array( 'label' => 'All requests', 'url' => $list_url ) ),
		) );

		$notice = isset( $_GET['mmgwc_notice'] ) ? sanitize_key( wp_unslash( $_GET['mmgwc_notice'] ) ) : '';
		if ( $notice === 'missing_email' ) {
			echo '<div class="notice notice-error"><p>Choose a customer or enter the customer\'s email address.</p></div>';
		} elseif ( $notice === 'nothing_to_pay' ) {
			echo '<div class="notice notice-error"><p>No request was created, because there is nothing to pay. Add a published product or a custom item with an amount.</p></div>';
		} elseif ( $notice === 'products_left_out' ) {
			echo '<div class="notice notice-warning"><p>One or more products were left out, because they are not published. Check the total before you send the request.</p></div>';
		}

		if ( $order instanceof WC_Order ) {
			$pay_url = $order->get_checkout_payment_url();
			echo '<section class="mmgwc-status is-live"><p class="mmgwc-status-title"><span class="mmgwc-status-dot" aria-hidden="true"></span>Request created for order #' . esc_html( $order->get_order_number() ) . '</p>';
			echo '<p>Send the customer this link, or email it from here.</p>';
			echo '<div class="mmgwc-copyfield"><input type="text" readonly value="' . esc_attr( $pay_url ) . '" aria-label="Payment link">';
			echo '<button type="button" class="button" data-mmgwc-copy="' . esc_attr( $pay_url ) . '" hidden>Copy link</button></div>';
			$email = (string) $order->get_billing_email();
			if ( $email !== '' && in_array( $order->get_status(), array( 'pending', 'failed' ), true ) ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mmgwc-form-actions">';
				echo '<input type="hidden" name="action" value="mmgwc_send_payment_request" />';
				echo '<input type="hidden" name="order_id" value="' . esc_attr( (string) $order->get_id() ) . '" />';
				wp_nonce_field( 'mmgwc_send_payment_request_' . $order->get_id() );
				echo '<button class="button button-primary">Email the link to ' . esc_html( $email ) . '</button>';
				echo '</form>';
			}
			echo '</section>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mmgwc-stack mmgwc-narrow">';
		echo '<input type="hidden" name="action" value="mmgwc_create_payment_request" />';
		wp_nonce_field( 'mmgwc_create_payment_request' );

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Customer</h2><p>Choose a customer account or enter an email address.</p></div></div>';
		echo '<div class="mmgwc-grid">';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-pr-customer-id">Customer account</label>';
		echo '<select id="mmgwc-pr-customer-id" class="wc-customer-search" name="customer_id" data-placeholder="Search by name or email" data-allow_clear="true"></select>';
		echo '<p class="mmgwc-hint">Optional.</p></div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-pr-customer-email">Email address</label>';
		echo '<input id="mmgwc-pr-customer-email" type="email" name="customer_email" placeholder="customer@example.com" autocomplete="off" />';
		echo '<p class="mmgwc-hint">Needed if you do not choose an account.</p></div>';
		echo '</div></section>';

		$product_row = '<div class="mmgwc-item-row is-product">'
			. '<label><span class="mmgwc-label">Product</span><select class="wc-product-search" name="products[0][product_id]" data-placeholder="Search products" data-action="woocommerce_json_search_products_and_variations"></select></label>'
			. '<label><span class="mmgwc-label">Quantity</span><input type="number" min="1" step="1" name="products[0][qty]" value="1" /></label>'
			. '<button type="button" class="button mmgwc-pr-remove" aria-label="Remove product">Remove</button></div>';
		$custom_row = '<div class="mmgwc-item-row is-custom">'
			. '<label><span class="mmgwc-label">Item</span><input type="text" name="custom_items[0][name]" placeholder="Service fee" /></label>'
			. '<label><span class="mmgwc-label">Description</span><input type="text" name="custom_items[0][desc]" placeholder="Optional" /></label>'
			. '<label><span class="mmgwc-label">Amount</span><input type="number" step="0.01" min="0" name="custom_items[0][amount]" placeholder="0.00" /></label>'
			. '<button type="button" class="button mmgwc-pr-remove-custom" aria-label="Remove item">Remove</button></div>';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Products</h2><p>Prices are copied onto the invoice when you create it.</p></div></div>';
		echo '<div class="mmgwc-items" id="mmgwc-pr-products">' . $product_row . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup.
		echo '<template id="mmgwc-pr-product-template">' . $product_row . '</template>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup.
		echo '<div class="mmgwc-form-actions"><button type="button" class="button" id="mmgwc-pr-add-product"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>Add product</button></div>';
		echo '</section>';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Other items</h2><p>Charges that are not products in your store, such as a service fee. They are not added to your catalogue.</p></div></div>';
		echo '<div class="mmgwc-items" id="mmgwc-pr-custom">' . $custom_row . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup.
		echo '<template id="mmgwc-pr-custom-template">' . $custom_row . '</template>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup.
		echo '<div class="mmgwc-form-actions"><button type="button" class="button" id="mmgwc-pr-add-custom"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>Add item</button></div>';
		echo '</section>';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Options</h2></div></div>';
		echo '<div class="mmgwc-grid">';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-pr-expires-date">Expiry date</label><input id="mmgwc-pr-expires-date" type="date" name="expires_date" /><p class="mmgwc-hint">Optional. The link stops working after this date.</p></div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-pr-shipping-amount">Shipping</label><input id="mmgwc-pr-shipping-amount" type="number" step="0.01" min="0" name="shipping_amount" placeholder="0.00" /><p class="mmgwc-hint">Optional. Adds a fixed shipping charge.</p></div>';
		echo '</div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-pr-customer-note">Note to the customer</label><textarea id="mmgwc-pr-customer-note" name="customer_note" rows="3"></textarea><p class="mmgwc-hint">Optional. Shown on the invoice.</p></div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-pr-admin-note">Private note</label><textarea id="mmgwc-pr-admin-note" name="admin_note" rows="2"></textarea><p class="mmgwc-hint">Optional. Only staff see it.</p></div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-checkline"><input type="checkbox" name="lock_prices" value="yes" checked /><span><strong>Keep these prices</strong>The invoice keeps today\'s product prices even if you change them later. Recommended.</span></label></div>';
		echo '</section>';

		echo '<div class="mmgwc-form-actions"><button class="button button-primary" data-mmgwc-once>Create payment request</button><a class="button" href="' . esc_url( $list_url ) . '">Cancel</a></div>';
		echo '</form>';
		echo '</div>';
	}

	public static function handle_create_request(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed.' );
		}

		check_admin_referer( 'mmgwc_create_payment_request' );

		$customer_id = isset( $_POST['customer_id'] ) ? absint( $_POST['customer_id'] ) : 0;
		$customer_email = isset( $_POST['customer_email'] ) ? sanitize_email( wp_unslash( $_POST['customer_email'] ) ) : '';
		$expires_date = isset( $_POST['expires_date'] ) ? sanitize_text_field( wp_unslash( $_POST['expires_date'] ) ) : '';
		$customer_note = isset( $_POST['customer_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['customer_note'] ) ) : '';
		$admin_note = isset( $_POST['admin_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['admin_note'] ) ) : '';
		$lock_prices = ( isset( $_POST['lock_prices'] ) && sanitize_text_field( wp_unslash( $_POST['lock_prices'] ) ) === 'yes' ) ? 'yes' : 'no';
		$shipping_amount = isset( $_POST['shipping_amount'] ) ? (float) wc_format_decimal( wp_unslash( $_POST['shipping_amount'] ) ) : 0.0;

		$products = isset( $_POST['products'] ) && is_array( $_POST['products'] ) ? (array) $_POST['products'] : array();
		$custom_items = isset( $_POST['custom_items'] ) && is_array( $_POST['custom_items'] ) ? (array) $_POST['custom_items'] : array();

		// Cap array sizes so a malformed / abusive submission can't create thousands of line items.
		if ( count( $products ) > 100 ) {
			$products = array_slice( $products, 0, 100 );
		}
		if ( count( $custom_items ) > 100 ) {
			$custom_items = array_slice( $custom_items, 0, 100 );
		}

		if ( $customer_id === 0 && $customer_email === '' ) {
			wp_safe_redirect( add_query_arg( array( 'page' => 'mmgwc-payment-request-create', 'mmgwc_notice' => 'missing_email' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		if ( ! function_exists( 'wc_create_order' ) ) {
			wp_die( 'WooCommerce is required.' );
		}

		$order = wc_create_order( array( 'customer_id' => $customer_id ) );
		if ( ! $order || is_wp_error( $order ) || ! $order->get_id() ) {
			MMGWC_Logger::error( 'Payment request order could not be saved' );
			wp_die( 'WooCommerce could not save the order. Nothing was created. Please try again.' );
		}

		// Payment method: force MMG Checkout.
		$order->set_payment_method( 'mmg_checkout' );
		$order->set_payment_method_title( 'MMG Checkout' );

		// Billing email.
		if ( $customer_id > 0 ) {
			$user = get_user_by( 'id', $customer_id );
			if ( $user && ! empty( $user->user_email ) ) {
				$order->set_billing_email( (string) $user->user_email );
			}
		} else {
			$order->set_billing_email( $customer_email );
			$order->update_meta_data( '_mmg_payment_request_customer_email', $customer_email );
		}

		if ( $customer_note !== '' ) {
			$order->set_customer_note( $customer_note );
		}

		// Add product line items.
		$left_out = 0;
		foreach ( $products as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$product_id = isset( $row['product_id'] ) ? absint( $row['product_id'] ) : 0;
			$qty = isset( $row['qty'] ) ? max( 1, absint( $row['qty'] ) ) : 1;
			if ( ! $product_id ) {
				continue;
			}
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				$left_out++;
				continue;
			}
			// Only allow published products in payment requests. Drafts/private/trash are skipped.
			if ( $product->get_status() !== 'publish' ) {
				$left_out++;
				continue;
			}
			$order->add_product( $product, $qty );
		}

		// Add custom fee items.
		foreach ( $custom_items as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$name = isset( $row['name'] ) ? sanitize_text_field( wp_unslash( $row['name'] ) ) : '';
			$desc = isset( $row['desc'] ) ? sanitize_text_field( wp_unslash( $row['desc'] ) ) : '';
			$amount = isset( $row['amount'] ) ? (float) wc_format_decimal( wp_unslash( $row['amount'] ) ) : 0.0;
			if ( $name === '' || $amount <= 0 ) {
				continue;
			}
			$item = new WC_Order_Item_Fee();
			$item->set_name( $name );
			$item->set_amount( $amount );
			$item->set_total( $amount );
			$item->set_tax_status( 'none' );
			if ( $desc !== '' ) {
				$item->add_meta_data( 'Description', $desc, true );
			}
			$order->add_item( $item );
		}

		// Shipping (fixed amount).
		if ( $shipping_amount > 0 ) {
			$ship = new WC_Order_Item_Shipping();
			$ship->set_method_title( 'Shipping' );
			$ship->set_method_id( 'mmgwc_fixed_shipping' );
			$ship->set_total( $shipping_amount );
			$order->add_item( $ship );
		}

		$order->update_meta_data( MMGWC_META_PAYMENT_REQUEST, 'yes' );
		$order->update_meta_data( MMGWC_META_PR_LOCK_PRICES, $lock_prices );

		if ( $expires_date !== '' ) {
			$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
			try {
				$dt = new DateTimeImmutable( $expires_date . ' 23:59:59', $tz );
				$expires_at = $dt->setTimezone( new DateTimeZone( 'UTC' ) )->getTimestamp();
				$order->update_meta_data( MMGWC_META_PR_EXPIRES_AT, (string) $expires_at );
			} catch ( Exception $e ) {
				// Ignore.
			}
		}

		if ( $admin_note !== '' ) {
			$order->add_order_note( $admin_note );
		}

		$order->set_status( 'pending' );
		$order->set_created_via( 'mmg_payment_request' );

		$order->calculate_totals( true );
		if ( (float) $order->get_total() <= 0 ) {
			$order->delete( true );
			wp_safe_redirect( add_query_arg( array( 'page' => 'mmgwc-payment-request-create', 'mmgwc_notice' => 'nothing_to_pay' ), admin_url( 'admin.php' ) ) );
			exit;
		}
		$order->save();

		$redirect = add_query_arg(
			array(
				'page'             => 'mmgwc-payment-request-create',
				'created_order_id' => $order->get_id(),
				'mmgwc_notice'     => $left_out > 0 ? 'products_left_out' : false,
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $redirect );
		exit;
	}

	public static function handle_send_request(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed.' );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		if ( ! $order_id ) {
			wp_die( 'Missing order_id.' );
		}

		check_admin_referer( 'mmgwc_send_payment_request_' . $order_id );

		$order = wc_get_order( $order_id );
		if ( ! self::is_payment_request_order( $order, true ) ) {
			wp_die( 'Order not found.' );
		}

		$email = (string) $order->get_billing_email();
		if ( $email === '' ) {
			$email = (string) $order->get_meta( '_mmg_payment_request_customer_email' );
		}

		$ok = self::send_payment_request_email( $order, $email );

		$redirect = add_query_arg(
			array(
				'page'         => 'mmgwc-payment-requests',
				'mmgwc_notice' => $ok ? 'sent' : 'send_failed',
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $redirect );
		exit;
	}

	private static function send_payment_request_email( WC_Order $order, string $email ): bool {
		if ( ! self::is_payment_request_order( $order, true ) || $email === '' || ! is_email( $email ) ) {
			return false;
		}

		$strip_crlf = static function ( string $v ): string {
			return preg_replace( '/[\r\n]+/', ' ', $v ) ?? '';
		};

		$site_name = $strip_crlf( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		$order_no  = $strip_crlf( (string) $order->get_order_number() );
		$subject   = sprintf( '[%s] Payment request for order #%s', $site_name, $order_no );
		$pay_url   = $order->get_checkout_payment_url();

		if ( preg_match( '/[\r\n]/', $pay_url ) ) {
			return false;
		}

		$customer_name = $strip_crlf( trim( (string) $order->get_formatted_billing_full_name() ) );
		if ( $customer_name === '' ) {
			$customer_name = 'there';
		}

		$body  = "Hi {$customer_name},\n\n";
		$body .= sprintf( "Here is your secure MMG payment link for order #%s:\n%s\n\n", $order_no, $pay_url );
		$body .= "Click the link to pay on MMG. Once payment is completed, your order will update automatically.\n\n";
		$body .= "If you already paid, you can ignore this message.\n\n";
		$body .= "Thanks\n";
		$body .= $site_name;

		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		$sent = (bool) wp_mail( $email, $subject, $body, $headers );

		if ( $sent ) {
			$order->add_order_note( 'MMG payment request email sent to ' . $email );
		}

		return $sent;
	}

	/**
	 * Confirm that a supplied order belongs to this module before exposing its
	 * order-pay capability or sending a branded payment request.
	 */
	private static function is_payment_request_order( $order, bool $require_payable = false ): bool {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}
		if ( (string) $order->get_meta( MMGWC_META_PAYMENT_REQUEST ) !== 'yes' ) {
			return false;
		}
		if ( ! in_array( (string) $order->get_payment_method(), array( 'mmg_checkout', 'mmg_initiated' ), true ) ) {
			return false;
		}
		if ( ! $require_payable ) {
			return true;
		}
		if ( $order->is_paid() || ! in_array( (string) $order->get_status(), array( 'pending', 'failed' ), true ) ) {
			return false;
		}

		$expires_at = absint( $order->get_meta( MMGWC_META_PR_EXPIRES_AT ) );
		return $expires_at <= 0 || time() <= $expires_at;
	}

	/**
	 * "Lock prices" off: use today's product prices the first time the customer
	 * opens the link.
	 */
	public static function refresh_prices_on_pay_page(): void {
		$order = MMGWC_Payment_Context::pay_page_order();
		if ( $order && (string) $order->get_meta( MMGWC_META_PAYMENT_REQUEST ) === 'yes' ) {
			self::maybe_refresh_prices_on_pay_page( $order );
		}
	}

	private static function maybe_refresh_prices_on_pay_page( WC_Order $order ): void {
		$lock = (string) $order->get_meta( MMGWC_META_PR_LOCK_PRICES );
		if ( $lock !== 'no' ) {
			return;
		}
		if ( ! in_array( $order->get_status(), array( 'pending', 'failed' ), true ) ) {
			return;
		}
		$refreshed = (string) $order->get_meta( '_mmg_payment_request_prices_refreshed_at' );
		if ( $refreshed !== '' || (string) $order->get_meta( MMGWC_META_MERCHANT_TXN_ID ) !== '' ) {
			return;
		}

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product ) {
				continue;
			}
			$qty = max( 1, (int) $item->get_quantity() );
			if ( (float) $product->get_price() <= 0 ) {
				continue;
			}
			$line_total = (float) wc_get_price_excluding_tax( $product, array( 'qty' => $qty, 'order' => $order ) );
			$item->set_subtotal( $line_total );
			$item->set_total( $line_total );
			$item->save();
		}

		$order->calculate_totals( true );
		$order->update_meta_data( '_mmg_payment_request_prices_refreshed_at', (string) time() );
		$order->save();
	}

	public static function filter_available_gateways( $gateways ) {
		if ( ! is_array( $gateways ) ) {
			return $gateways;
		}
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-pay' ) ) {
			return $gateways;
		}

		$order_id = absint( get_query_var( 'order-pay' ) );
		if ( ! $order_id ) {
			return $gateways;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return $gateways;
		}

		if ( (string) $order->get_meta( MMGWC_META_PAYMENT_REQUEST ) !== 'yes' ) {
			return $gateways;
		}

		return array_intersect_key( $gateways, array( 'mmg_checkout' => true, 'mmg_initiated' => true ) );
	}
}
