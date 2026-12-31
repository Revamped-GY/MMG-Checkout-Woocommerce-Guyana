<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MMGWC_Subscriptions_Admin {
	private const CAP = 'mmgwc_access_subscriptions';

	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}

		add_action( 'admin_post_mmgwc_subscriptions_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_mmgwc_subscriptions_send_now', array( __CLASS__, 'handle_send_now' ) );
		add_action( 'admin_post_mmgwc_subscriptions_set_status', array( __CLASS__, 'handle_set_status' ) );
		add_action( 'admin_post_mmgwc_subscriptions_lock_price', array( __CLASS__, 'handle_lock_price' ) );
		add_action( 'admin_post_mmgwc_subscriptions_update_due', array( __CLASS__, 'handle_update_due' ) );
		add_action( 'admin_post_mmgwc_subscriptions_export_csv', array( __CLASS__, 'handle_export_csv' ) );
		add_action( 'admin_post_mmgwc_subscriptions_bulk_product', array( __CLASS__, 'handle_bulk_product' ) );

		// Product settings panel.
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'add_product_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'render_product_panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product_panel' ) );

		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ), 20 ); // After WooCommerce registers its scripts.
	}

	public static function enqueue_assets( string $hook ): void {
		if ( $hook !== 'toplevel_page_mmgwc' && strpos( $hook, 'mmgwc' ) === false ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		if ( $page !== 'mmgwc-subscriptions' ) {
			return;
		}
		if ( wp_script_is( 'wc-enhanced-select', 'registered' ) ) {
			wp_enqueue_script( 'wc-enhanced-select' );
		}
		if ( wp_style_is( 'woocommerce_admin_styles', 'registered' ) ) {
			wp_enqueue_style( 'woocommerce_admin_styles' );
		}
	}

	public static function render_page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'mmg-checkout-woocommerce' ) );
		}

		$tab = isset( $_GET['tab'] ) && sanitize_key( wp_unslash( $_GET['tab'] ) ) === 'settings' ? 'settings' : 'subscribers';
		$export_url = wp_nonce_url( admin_url( 'admin-post.php?action=mmgwc_subscriptions_export_csv' ), 'mmgwc_subs_export' );

		echo '<div class="wrap mmgwc-wrap">';
		MMGWC_Admin_UI::brandbar( 'Subscriptions', array(
			'lead'    => 'Renewal reminders for products customers pay for each week, month or year. Customers pay each renewal through a link. Nothing is charged automatically.',
			'actions' => array( array( 'label' => 'Download CSV', 'url' => $export_url, 'icon' => 'dashicons-download' ) ),
		) );

		// Only surface a fixed set of notice keys so an attacker can't inject free text via URL.
		$notice_key = isset( $_GET['mmgwc_notice'] ) ? sanitize_key( wp_unslash( $_GET['mmgwc_notice'] ) ) : '';
		$known_notices = array(
			'settings_saved'   => 'Settings saved.',
			'reminder_sent'    => 'Reminder sent.',
			'reminder_waiting' => 'No reminder was sent. The last renewal payment still has no final result. Complete its order if it was paid or cancel it if it was not.',
			'reminder_failed'  => 'The reminder could not be sent. Check the subscriber and the logs.',
			'due_updated'      => 'Next due date updated.',
			'select_product'   => 'Select a product first. Choose the product itself, not one of its variations.',
			'product_saved'    => 'Saved subscription settings to product.',
		);
		if ( isset( $known_notices[ $notice_key ] ) ) {
			$notice_type = in_array( $notice_key, array( 'reminder_waiting', 'reminder_failed', 'select_product' ), true ) ? 'warning' : 'success';
			echo '<div class="notice notice-' . esc_attr( $notice_type ) . '"><p>' . esc_html( $known_notices[ $notice_key ] ) . '</p></div>';
		}

		echo '<nav class="mmgwc-pagetabs" aria-label="Subscription pages">';
		self::tab_link( 'subscribers', 'Subscribers', $tab );
		self::tab_link( 'settings', 'Reminder settings', $tab );
		echo '</nav>';

		if ( $tab === 'settings' ) {
			self::render_settings();
		} else {
			self::render_subscribers();
		}

		echo '</div>';
	}

	private static function tab_link( string $key, string $label, string $active ): void {
		$url = admin_url( 'admin.php?page=mmgwc-subscriptions&tab=' . $key );
		echo '<a href="' . esc_url( $url ) . '"' . ( $active === $key ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
	}

	private static function status_tones(): array {
		return array(
			'active'    => 'good',
			'due'       => 'warn',
			'overdue'   => 'bad',
			'paused'    => 'neutral',
			'stopped'   => 'neutral',
			'cancelled' => 'neutral',
		);
	}

	private static function render_subscribers(): void {
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$tones = self::status_tones();
		if ( ! isset( $tones[ $status ] ) ) {
			$status = '';
		}
		$q     = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;

		$results = MMGWC_Subscriptions::get_subscriptions( array(
			'status' => $status,
			'q'      => $q,
			'page'   => $paged,
			'limit'  => 25,
		) );
		$rows = $results['rows'] ?? array();
		$total = (int) ( $results['total'] ?? 0 );
		$total_pages = (int) ( $results['pages'] ?? 1 );
		$counts = MMGWC_Subscriptions::status_counts( $q );
		$base_url = admin_url( 'admin.php?page=mmgwc-subscriptions' );

		echo '<section class="mmgwc-card is-flush" aria-label="Subscribers">';
		echo '<div class="mmgwc-toolbar"><ul class="mmgwc-segments">';
		$all = array_sum( $counts );
		echo '<li><a href="' . esc_url( add_query_arg( 'q', $q !== '' ? $q : false, $base_url ) ) . '"' . ( $status === '' ? ' aria-current="page"' : '' ) . '>All <span class="mmgwc-count">' . esc_html( number_format_i18n( $all ) ) . '</span></a></li>';
		foreach ( array_keys( $tones ) as $key ) {
			if ( empty( $counts[ $key ] ) && $status !== $key ) {
				continue;
			}
			$url = add_query_arg( array( 'status' => $key, 'q' => $q !== '' ? $q : false ), $base_url );
			echo '<li><a href="' . esc_url( $url ) . '"' . ( $status === $key ? ' aria-current="page"' : '' ) . '>' . esc_html( ucfirst( $key ) ) . ' <span class="mmgwc-count">' . esc_html( number_format_i18n( (int) ( $counts[ $key ] ?? 0 ) ) ) . '</span></a></li>';
		}
		echo '</ul>';
		echo '<form method="get" class="mmgwc-toolbar-end" role="search">';
		echo '<input type="hidden" name="page" value="mmgwc-subscriptions" />';
		if ( $status !== '' ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( $status ) . '" />';
		}
		echo '<input type="search" name="q" aria-label="Search by email" value="' . esc_attr( $q ) . '" placeholder="Search by email" /> ';
		echo '<button type="submit" class="button">Search</button>';
		echo '</form></div>';

		if ( empty( $rows ) ) {
			if ( $q !== '' || $status !== '' ) {
				MMGWC_Admin_UI::empty_state( 'dashicons-search', 'No subscribers match', 'Try another email address or status.', '<a class="button" href="' . esc_url( $base_url ) . '">Show all subscribers</a>' );
			} else {
				MMGWC_Admin_UI::empty_state( 'dashicons-update', 'No subscribers yet', 'A customer becomes a subscriber when they buy a subscription product. Turn a product into one below.' );
			}
		} else {
			echo '<div class="mmgwc-table-scroll"><table class="mmgwc-table is-stack"><thead><tr>';
			echo '<th scope="col">Customer</th><th scope="col">Product</th><th scope="col">Status</th><th scope="col" class="is-num">Missed</th><th scope="col">Last paid</th><th scope="col">Next due</th><th scope="col" class="is-end"><span class="screen-reader-text">Actions</span></th>';
			echo '</tr></thead><tbody>';
			foreach ( $rows as $r ) {
				$id = absint( $r['id'] ?? 0 );
				$row_status = (string) ( $r['status'] ?? '' );
				$user_id = absint( $r['user_id'] ?? 0 );
				$product_id = absint( $r['product_id'] ?? 0 );
				$variation_id = absint( $r['variation_id'] ?? 0 );
				$product = wc_get_product( $variation_id > 0 ? $variation_id : $product_id );
				if ( ! $product && $variation_id > 0 ) {
					$product = wc_get_product( $product_id );
				}
				$pname = $product ? $product->get_name() : 'Product #' . $product_id;
				$lock_price = absint( $r['lock_price'] ?? 0 ) === 1;
				$locked = $lock_price && isset( $r['locked_unit_price'] ) && $r['locked_unit_price'] !== '';

				echo '<tr>';
				echo '<td class="is-title"><strong>' . esc_html( (string) ( $r['email'] ?? '' ) ) . '</strong>';
				if ( $user_id > 0 ) {
					echo '<span class="mmgwc-sub"><a href="' . esc_url( get_edit_user_link( $user_id ) ) . '">Customer account #' . esc_html( (string) $user_id ) . '</a></span>';
				}
				echo '</td>';
				echo '<td data-label="Product">' . esc_html( $pname );
				if ( $locked ) {
					echo '<span class="mmgwc-sub">Price locked at ' . wp_kses_post( wc_price( (float) $r['locked_unit_price'] ) ) . '</span>';
				}
				echo '</td>';
				echo '<td data-label="Status">' . MMGWC_Admin_UI::badge( ucfirst( $row_status ), $tones[ $row_status ] ?? 'neutral' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge escapes.
				echo '<td class="is-num" data-label="Missed">' . esc_html( (string) absint( $r['missed_cycles'] ?? 0 ) ) . '</td>';
				echo '<td data-label="Last paid">' . esc_html( self::format_date( (string) ( $r['last_paid'] ?? '' ) ) ) . '</td>';
				echo '<td data-label="Next due">' . esc_html( self::format_date( (string) ( $r['next_due'] ?? '' ) ) ) . '</td>';
				echo '<td class="is-actions">' . self::row_actions( $id, $row_status, (string) ( $r['next_due'] ?? '' ), (string) ( $r['email'] ?? '' ), $lock_price ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
				echo '</tr>';
			}
			echo '</tbody></table></div>';
			MMGWC_Admin_UI::table_foot( sprintf( _n( '%s subscriber', '%s subscribers', $total, 'mmg-checkout-woocommerce' ), number_format_i18n( $total ) ), $paged, $total_pages, $base_url, array( 'status' => $status, 'q' => $q ) );
		}
		echo '</section>';

		self::render_bulk_product_form();
	}

	private static function format_date( string $mysql ): string {
		if ( $mysql === '' || strpos( $mysql, '0000' ) === 0 ) {
			return '';
		}
		$time = strtotime( $mysql );
		return $time ? date_i18n( 'j M Y', $time ) : $mysql;
	}

	private static function render_bulk_product_form(): void {
		$nonce = wp_create_nonce( 'mmgwc_subs_bulk_product' );
		echo '<section class="mmgwc-card mmgwc-narrow"><div class="mmgwc-card-head"><div><h2>Turn a product into a subscription</h2><p>Customers who buy it get renewal reminders. You can also change this on the product\'s own page, under MMG Subscription.</p></div></div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mmgwc_subscriptions_bulk_product" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '" />';

		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-sub-product-id">Product</label>';
		echo '<select id="mmgwc-sub-product-id" name="product_id" class="wc-product-search" data-placeholder="Search products" data-action="woocommerce_json_search_products"></select><p class="mmgwc-hint">Applies to all variations of the product.</p></div>';

		echo '<div class="mmgwc-grid">';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-sub-interval-count">Renews every</label><div class="mmgwc-inline-fields">';
		echo '<input id="mmgwc-sub-interval-count" type="number" name="interval_count" value="1" min="1" />';
		echo '<select name="interval_type" aria-label="Period"><option value="week">Weeks</option><option value="month" selected>Months</option><option value="year">Years</option></select></div></div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-sub-grace-days">Grace period</label><input id="mmgwc-sub-grace-days" type="number" name="grace_days" value="3" min="0" /><p class="mmgwc-hint">Days after the due date before it counts as overdue.</p></div>';
		echo '</div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-sub-reminders">Send reminders</label><input id="mmgwc-sub-reminders" type="text" name="reminders" value="7,1,0,-3" /><p class="mmgwc-hint">Days before the due date, separated by commas. 0 is the due date and -3 is three days after it.</p></div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-checkline"><input type="checkbox" name="lock_price" value="1" /><span><strong>Lock the renewal price</strong>Renewals keep the price the customer first paid, before coupons.</span></label></div>';
		echo '<div class="mmgwc-form-actions"><button type="submit" class="button button-primary">Save to product</button></div>';
		echo '</form></section>';
	}

	private static function row_actions( int $id, string $status, string $next_due, string $email, bool $lock_price ): string {
		$post_form = static function ( string $label, string $action, array $fields, string $nonce_action, string $class = '', string $confirm = '' ): string {
			$html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$html .= '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
			foreach ( $fields as $k => $v ) {
				$html .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '" />';
			}
			$html .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( $nonce_action ) ) . '" />';
			$html .= '<button type="submit"' . ( $class !== '' ? ' class="' . esc_attr( $class ) . '"' : '' ) . ( $confirm !== '' ? ' data-mmgwc-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>' . esc_html( $label ) . '</button>';
			$html .= '</form>';
			return $html;
		};
		$fields = array( 'id' => (string) $id );

		$out  = '<div class="mmgwc-actions">';
		if ( $status !== 'cancelled' ) {
			$out .= $post_form( 'Send reminder', 'mmgwc_subscriptions_send_now', $fields, 'mmgwc_subs_send_' . $id, 'button' );
		}
		$out .= '<details class="mmgwc-menu"><summary aria-label="' . esc_attr( 'More actions for ' . $email ) . '"><span class="dashicons dashicons-ellipsis" aria-hidden="true"></span></summary><div class="mmgwc-menu-list">';
		$out .= $post_form(
			$lock_price ? 'Unlock price' : 'Lock price',
			'mmgwc_subscriptions_lock_price',
			array( 'id' => (string) $id, 'lock' => $lock_price ? '0' : '1' ),
			'mmgwc_subs_lock_' . $id
		);
		if ( in_array( $status, array( 'paused', 'cancelled' ), true ) ) {
			$out .= $post_form( 'Resume', 'mmgwc_subscriptions_set_status', array( 'id' => (string) $id, 'status' => 'active' ), 'mmgwc_subs_status_' . $id );
		} else {
			$out .= $post_form( 'Pause', 'mmgwc_subscriptions_set_status', array( 'id' => (string) $id, 'status' => 'paused' ), 'mmgwc_subs_status_' . $id );
		}
		$date_id = 'mmgwc-due-' . $id;
		$out .= '<hr><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mmgwc-menu-date">'
			. '<input type="hidden" name="action" value="mmgwc_subscriptions_update_due" />'
			. '<input type="hidden" name="id" value="' . esc_attr( (string) $id ) . '" />'
			. '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'mmgwc_subs_due_' . $id ) ) . '" />'
			. '<label for="' . esc_attr( $date_id ) . '">Next due date</label>'
			. '<div><input type="date" id="' . esc_attr( $date_id ) . '" name="next_due_date" value="' . esc_attr( $next_due ? substr( $next_due, 0, 10 ) : '' ) . '" />'
			. '<button class="button" type="submit">Save</button></div>'
			. '</form>';
		if ( $status !== 'cancelled' ) {
			$out .= '<hr>' . $post_form( 'Cancel subscription', 'mmgwc_subscriptions_set_status', array( 'id' => (string) $id, 'status' => 'cancelled' ), 'mmgwc_subs_status_' . $id, 'is-danger', 'Cancel this subscription? The customer gets no more reminders.' );
		}
		$out .= '</div></details></div>';
		return $out;
	}

	private static function render_settings(): void {
		$settings = MMGWC_Subscriptions::get_settings();

		$nonce = wp_create_nonce( 'mmgwc_subs_settings' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mmgwc-stack mmgwc-narrow">';
		echo '<input type="hidden" name="action" value="mmgwc_subscriptions_save_settings" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '" />';

		echo '<section class="mmgwc-card">';
		echo '<div class="mmgwc-field mmgwc-toggle"><label for="mmgwc-subs-enabled"><span class="mmgwc-label">Send renewal reminders</span>';
		echo '<input type="checkbox" role="switch" id="mmgwc-subs-enabled" name="enabled" value="yes"' . checked( (string) $settings['enabled'], 'yes', false ) . '></label>';
		echo '<p class="mmgwc-hint">Emails customers before and after each due date with a link to pay.</p></div>';
		echo '</section>';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Defaults for new subscription products</h2></div></div>';
		echo '<div class="mmgwc-grid">';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-subs-interval-count">Renews every</label><div class="mmgwc-inline-fields">';
		echo '<input type="number" id="mmgwc-subs-interval-count" name="default_interval_count" value="' . esc_attr( (string) $settings['default_interval_count'] ) . '" min="1" />';
		echo '<select aria-label="Period" name="default_interval_type">';
		foreach ( array( 'week' => 'Weeks', 'month' => 'Months', 'year' => 'Years' ) as $k => $lbl ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( (string) $settings['default_interval_type'], $k, false ) . '>' . esc_html( $lbl ) . '</option>';
		}
		echo '</select></div></div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-subs-grace">Grace period</label><input type="number" id="mmgwc-subs-grace" name="default_grace_days" value="' . esc_attr( (string) $settings['default_grace_days'] ) . '" min="0" /><p class="mmgwc-hint">Days after the due date before it counts as overdue.</p></div>';
		echo '</div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-subs-reminders">Send reminders</label><input type="text" id="mmgwc-subs-reminders" name="default_reminders" value="' . esc_attr( (string) $settings['default_reminders'] ) . '" /><p class="mmgwc-hint">Days before the due date, separated by commas. 0 is the due date and -3 is three days after it.</p></div>';
		echo '</section>';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Renewal links and stopping</h2></div></div>';
		echo '<div class="mmgwc-grid">';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-subs-expiry">Renewal link works for</label><input type="number" id="mmgwc-subs-expiry" name="renewal_link_expiry_days" value="' . esc_attr( (string) $settings['renewal_link_expiry_days'] ) . '" min="1" /><p class="mmgwc-hint">Days.</p></div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-subs-cycles">Stop after missed periods</label><input type="number" id="mmgwc-subs-cycles" name="stop_after_cycles" value="' . esc_attr( (string) ( $settings['stop_after_cycles'] ?? 0 ) ) . '" min="0" /><p class="mmgwc-hint">A full period that passes without payment. 0 means never stop.</p></div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-subs-attempts">Stop after reminders</label><input type="number" id="mmgwc-subs-attempts" name="stop_after_attempts" value="' . esc_attr( (string) $settings['stop_after_attempts'] ) . '" min="0" /><p class="mmgwc-hint">0 means never stop.</p></div>';
		echo '</div></section>';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Reminder email</h2></div></div>';
		echo '<div class="mmgwc-grid">';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-subs-from-name">From name</label><input type="text" id="mmgwc-subs-from-name" name="from_name" value="' . esc_attr( (string) $settings['from_name'] ) . '" /></div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-subs-from-email">From email</label><input type="email" id="mmgwc-subs-from-email" name="from_email" value="' . esc_attr( (string) $settings['from_email'] ) . '" /></div>';
		echo '</div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-subs-subject">Subject</label><input type="text" id="mmgwc-subs-subject" name="email_subject" value="' . esc_attr( (string) $settings['email_subject'] ) . '" /></div>';
		echo '<div class="mmgwc-field"><label class="mmgwc-label" for="mmgwc-subs-body">Message</label><textarea id="mmgwc-subs-body" name="email_body" rows="8">' . esc_textarea( (string) $settings['email_body'] ) . '</textarea>';
		echo '<p class="mmgwc-hint">You can use {customer_name}, {product_name}, {due_date}, {amount} and {pay_link}.</p></div>';
		echo '</section>';

		echo '<div class="mmgwc-form-actions"><button type="submit" class="button button-primary">Save settings</button></div>';
		echo '</form>';
	}

	public static function handle_save_settings(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Forbidden' );
		}
		check_admin_referer( 'mmgwc_subs_settings' );

		$settings = MMGWC_Subscriptions::get_settings();

		$settings['enabled'] = isset( $_POST['enabled'] ) ? 'yes' : 'no';
		$settings['default_interval_type'] = isset( $_POST['default_interval_type'] ) ? sanitize_text_field( wp_unslash( $_POST['default_interval_type'] ) ) : $settings['default_interval_type'];
		$settings['default_interval_count'] = isset( $_POST['default_interval_count'] ) ? max( 1, absint( $_POST['default_interval_count'] ) ) : $settings['default_interval_count'];
		$settings['default_reminders'] = isset( $_POST['default_reminders'] ) ? sanitize_text_field( wp_unslash( $_POST['default_reminders'] ) ) : $settings['default_reminders'];
		$settings['default_grace_days'] = isset( $_POST['default_grace_days'] ) ? max( 0, absint( $_POST['default_grace_days'] ) ) : $settings['default_grace_days'];
		$settings['renewal_link_expiry_days'] = isset( $_POST['renewal_link_expiry_days'] ) ? max( 1, absint( $_POST['renewal_link_expiry_days'] ) ) : $settings['renewal_link_expiry_days'];
		$settings['stop_after_cycles'] = isset( $_POST['stop_after_cycles'] ) ? absint( $_POST['stop_after_cycles'] ) : (int) ( $settings['stop_after_cycles'] ?? 0 );
		$settings['stop_after_attempts'] = isset( $_POST['stop_after_attempts'] ) ? max( 0, absint( $_POST['stop_after_attempts'] ) ) : $settings['stop_after_attempts'];
		$settings['email_subject'] = isset( $_POST['email_subject'] ) ? sanitize_text_field( wp_unslash( $_POST['email_subject'] ) ) : $settings['email_subject'];
		$settings['email_body'] = isset( $_POST['email_body'] ) ? wp_kses_post( wp_unslash( $_POST['email_body'] ) ) : $settings['email_body'];
		$settings['from_name'] = isset( $_POST['from_name'] ) ? sanitize_text_field( wp_unslash( $_POST['from_name'] ) ) : $settings['from_name'];
		$settings['from_email'] = isset( $_POST['from_email'] ) ? sanitize_email( wp_unslash( $_POST['from_email'] ) ) : $settings['from_email'];

		MMGWC_Subscriptions::save_settings( $settings );

		wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-subscriptions&tab=settings&mmgwc_notice=settings_saved' ) );
		exit;
	}

	public static function handle_send_now(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Forbidden' );
		}
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		check_admin_referer( 'mmgwc_subs_send_' . $id );

		$notice = 'reminder_sent';
		if ( $id <= 0 || ! MMGWC_Subscriptions::send_reminder_now( $id ) ) {
			$notice = MMGWC_Subscriptions::is_renewal_payment_waiting( $id ) ? 'reminder_waiting' : 'reminder_failed';
		}

		wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-subscriptions&mmgwc_notice=' . $notice ) );
		exit;
	}

	public static function handle_set_status(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Forbidden' );
		}
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$status = isset( $_POST['status'] ) ? sanitize_text_field( wp_unslash( $_POST['status'] ) ) : '';
		check_admin_referer( 'mmgwc_subs_status_' . $id );

		if ( $id > 0 && in_array( $status, array( 'active', 'paused', 'cancelled' ), true ) ) {
			MMGWC_Subscriptions::update_status( $id, $status );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-subscriptions' ) );
		exit;
	}
	public static function handle_lock_price(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Forbidden' );
		}
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$lock = isset( $_POST['lock'] ) ? absint( $_POST['lock'] ) : 0;
		check_admin_referer( 'mmgwc_subs_lock_' . $id );

		if ( $id > 0 ) {
			MMGWC_Subscriptions::set_lock_price( $id, $lock === 1 );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-subscriptions' ) );
		exit;
	}

	public static function handle_update_due(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Forbidden' );
		}

		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		check_admin_referer( 'mmgwc_subs_due_' . $id );

		$date = isset( $_POST['next_due_date'] ) ? sanitize_text_field( wp_unslash( $_POST['next_due_date'] ) ) : '';
		if ( $id > 0 && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			MMGWC_Subscriptions::update_next_due( $id, $date . ' 00:00:00' );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-subscriptions&mmgwc_notice=due_updated' ) );
		exit;
	}

	public static function handle_export_csv(): void {
		check_admin_referer( 'mmgwc_subs_export' );
		MMGWC_Subscriptions::export_subscribers_csv();
	}

	public static function handle_bulk_product(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Forbidden' );
		}
		check_admin_referer( 'mmgwc_subs_bulk_product' );

		$product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
		$product = $product_id > 0 ? wc_get_product( $product_id ) : null;
		// Subscriptions belong to the product. Settings on one variation have no effect.
		if ( ! $product || $product->get_parent_id() > 0 ) {
			wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-subscriptions&mmgwc_notice=select_product' ) );
			exit;
		}

		$interval_type = isset( $_POST['interval_type'] ) ? sanitize_text_field( wp_unslash( $_POST['interval_type'] ) ) : 'month';
		$interval_type = in_array( $interval_type, array( 'week', 'month', 'year' ), true ) ? $interval_type : 'month';
		$interval_count = isset( $_POST['interval_count'] ) ? max( 1, absint( $_POST['interval_count'] ) ) : 1;
		$reminders = isset( $_POST['reminders'] ) ? sanitize_text_field( wp_unslash( $_POST['reminders'] ) ) : '7,1,0,-3';
		$grace_days = isset( $_POST['grace_days'] ) ? self::posted_grace_days( sanitize_text_field( wp_unslash( $_POST['grace_days'] ) ) ) : '3';
		$lock_price = isset( $_POST['lock_price'] ) ? 'yes' : 'no';

		update_post_meta( $product_id, MMGWC_META_SUBSCRIPTION_ENABLED, 'yes' );
		update_post_meta( $product_id, MMGWC_META_SUBSCRIPTION_INTERVAL_TYPE, $interval_type );
		update_post_meta( $product_id, MMGWC_META_SUBSCRIPTION_INTERVAL_COUNT, $interval_count );
		update_post_meta( $product_id, MMGWC_META_SUBSCRIPTION_REMINDERS, $reminders );
		update_post_meta( $product_id, MMGWC_META_SUBSCRIPTION_GRACE_DAYS, $grace_days );
		update_post_meta( $product_id, MMGWC_META_SUBSCRIPTION_LOCK_PRICE, $lock_price );

		wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-subscriptions&mmgwc_notice=product_saved' ) );
		exit;
	}

	// Product data tab.
	public static function add_product_tab( array $tabs ): array {
		$tabs['mmgwc_subscription'] = array(
			'label'    => 'MMG Subscription',
			'target'   => 'mmgwc_subscription_data',
			'class'    => array(),
			'priority' => 90,
		);
		return $tabs;
	}

	public static function render_product_panel(): void {
		$value = self::product_panel_values( absint( get_the_ID() ) );
		echo '<div id="mmgwc_subscription_data" class="panel woocommerce_options_panel hidden">';
		echo '<div class="options_group">';
		woocommerce_wp_checkbox( array(
			'id'          => MMGWC_META_SUBSCRIPTION_ENABLED,
			'label'       => 'Enable subscription reminders',
			'description' => 'When enabled, paid orders create subscriber records and send renewal reminders.',
		) );

		woocommerce_wp_select( array(
			'id'      => MMGWC_META_SUBSCRIPTION_INTERVAL_TYPE,
			'value'   => $value[ MMGWC_META_SUBSCRIPTION_INTERVAL_TYPE ],
			'label'   => 'Interval type',
			'options' => array(
				'week'  => 'Weekly',
				'month' => 'Monthly',
				'year'  => 'Yearly',
			),
		) );

		woocommerce_wp_text_input( array(
			'id'                => MMGWC_META_SUBSCRIPTION_INTERVAL_COUNT,
			'value'             => $value[ MMGWC_META_SUBSCRIPTION_INTERVAL_COUNT ],
			'label'             => 'Interval count',
			'type'              => 'number',
			'custom_attributes' => array( 'min' => 1, 'step' => 1 ),
			'description'       => 'Example: 1 month, 3 months, 12 months.',
		) );

		woocommerce_wp_text_input( array(
			'id'          => MMGWC_META_SUBSCRIPTION_REMINDERS,
			'value'       => $value[ MMGWC_META_SUBSCRIPTION_REMINDERS ],
			'label'       => 'Reminder schedule (days)',
			'type'        => 'text',
			'description' => 'Comma-separated days. Example: 7,1,0,-3',
		) );

		woocommerce_wp_text_input( array(
			'id'                => MMGWC_META_SUBSCRIPTION_GRACE_DAYS,
			'value'             => $value[ MMGWC_META_SUBSCRIPTION_GRACE_DAYS ],
			'label'             => 'Grace period (days)',
			'type'              => 'number',
			'custom_attributes' => array( 'min' => 0, 'step' => 1 ),
			'description'       => 'Mark as overdue after this many days past due.',
		) );

		woocommerce_wp_checkbox( array(
			'id'          => MMGWC_META_SUBSCRIPTION_LOCK_PRICE,
			'label'       => 'Lock renewal price',
			'description' => 'If enabled, renewal orders keep the price paid when the lock started. Coupons are not counted.',
		) );

		echo '</div></div>';
	}

	/**
	 * Every product save before 2.21 stored weekly and 0 days for products that were
	 * never subscriptions. Those are not a choice, so the store defaults show instead.
	 */
	private static function product_panel_values( int $product_id ): array {
		$settings = MMGWC_Subscriptions::get_settings();
		$defaults = array(
			MMGWC_META_SUBSCRIPTION_INTERVAL_TYPE  => (string) $settings['default_interval_type'],
			MMGWC_META_SUBSCRIPTION_INTERVAL_COUNT => (string) $settings['default_interval_count'],
			MMGWC_META_SUBSCRIPTION_REMINDERS      => (string) $settings['default_reminders'],
			MMGWC_META_SUBSCRIPTION_GRACE_DAYS     => (string) $settings['default_grace_days'],
		);
		$saved = array();
		foreach ( $defaults as $key => $default ) {
			$saved[ $key ] = (string) get_post_meta( $product_id, $key, true );
		}
		$grace = $saved[ MMGWC_META_SUBSCRIPTION_GRACE_DAYS ];
		$saved[ MMGWC_META_SUBSCRIPTION_GRACE_DAYS ] = array( '0' => '', 'none' => '0' )[ $grace ] ?? $grace;
		$untouched = get_post_meta( $product_id, MMGWC_META_SUBSCRIPTION_ENABLED, true ) !== 'yes' && in_array( implode( '|', $saved ), array( '|||', 'week|1||' ), true );
		foreach ( $saved as $key => $value ) {
			$saved[ $key ] = $untouched || $value === '' ? $defaults[ $key ] : $value;
		}
		return $saved;
	}

	/**
	 * A blank field means the store default, and a typed 0 means no grace period.
	 */
	private static function posted_grace_days( string $value ): string {
		return $value === '' ? '' : ( (string) absint( $value ) ?: 'none' );
	}

	public static function save_product_panel( WC_Product $product ): void {
		$enabled = isset( $_POST[ MMGWC_META_SUBSCRIPTION_ENABLED ] ) ? 'yes' : 'no';
		$product->update_meta_data( MMGWC_META_SUBSCRIPTION_ENABLED, $enabled );

		$interval_type = isset( $_POST[ MMGWC_META_SUBSCRIPTION_INTERVAL_TYPE ] ) ? sanitize_text_field( wp_unslash( $_POST[ MMGWC_META_SUBSCRIPTION_INTERVAL_TYPE ] ) ) : '';
		$product->update_meta_data( MMGWC_META_SUBSCRIPTION_INTERVAL_TYPE, $interval_type );

		$interval_count = isset( $_POST[ MMGWC_META_SUBSCRIPTION_INTERVAL_COUNT ] ) ? max( 1, absint( $_POST[ MMGWC_META_SUBSCRIPTION_INTERVAL_COUNT ] ) ) : 1;
		$product->update_meta_data( MMGWC_META_SUBSCRIPTION_INTERVAL_COUNT, $interval_count );

		$reminders = isset( $_POST[ MMGWC_META_SUBSCRIPTION_REMINDERS ] ) ? sanitize_text_field( wp_unslash( $_POST[ MMGWC_META_SUBSCRIPTION_REMINDERS ] ) ) : '';
		$product->update_meta_data( MMGWC_META_SUBSCRIPTION_REMINDERS, $reminders );

		$grace = isset( $_POST[ MMGWC_META_SUBSCRIPTION_GRACE_DAYS ] ) ? self::posted_grace_days( sanitize_text_field( wp_unslash( $_POST[ MMGWC_META_SUBSCRIPTION_GRACE_DAYS ] ) ) ) : '';
		$product->update_meta_data( MMGWC_META_SUBSCRIPTION_GRACE_DAYS, $grace );

		$lock = isset( $_POST[ MMGWC_META_SUBSCRIPTION_LOCK_PRICE ] ) ? 'yes' : 'no';
		$product->update_meta_data( MMGWC_META_SUBSCRIPTION_LOCK_PRICE, $lock );
	}
}
