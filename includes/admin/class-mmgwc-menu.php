<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MMGWC_Menu {
	private const CAP = MMGWC_Features::CAP_MENU;

	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 58 );
	}

	public static function register_menu(): void {
		if ( ! function_exists( 'add_menu_page' ) ) {
			return;
		}

		add_menu_page(
			'MMG Checkout',
			'MMG Checkout',
			self::CAP,
			'mmgwc',
			array( __CLASS__, 'render_overview' ),
			'dashicons-cart',
			56
		);

		// Daily work first, then reports, then set-up and tools.
		$pages = array(
			array( '', 'Overview', 'mmgwc', array( __CLASS__, 'render_overview' ), self::CAP ),
			array( 'payment_requests', 'Payment requests', 'mmgwc-payment-requests', array( 'MMGWC_Payment_Requests', 'render_list' ) ),
			array( 'payment_requests', 'Create payment request', 'mmgwc-payment-request-create', array( 'MMGWC_Payment_Requests', 'render_create' ) ),
			array( 'qr_payments', 'QR payments', 'mmgwc-qr-payments', array( 'MMGWC_QR_Payments_Admin', 'render' ) ),
			array( 'subscriptions', 'Subscriptions', 'mmgwc-subscriptions', array( 'MMGWC_Subscriptions_Admin', 'render_page' ) ),
			array( 'analytics', 'Analytics', 'mmgwc-analytics', array( 'MMGWC_Analytics', 'render_page' ) ),
			array( 'exports', 'Exports', 'mmgwc-exports', array( 'MMGWC_Exports', 'render_page' ) ),
			array( 'settings', 'Settings', 'mmgwc-settings', array( 'MMGWC_Settings_Page', 'render' ) ),
			array( 'importer', 'Importer', 'mmgwc-import', array( 'MMGWC_Importer', 'render_page' ), 'manage_options' ),
			array( 'diagnostics', 'Diagnostics', 'mmgwc-diagnostics', array( 'MMGWC_Diagnostics', 'render_page' ) ),
			array( 'logs', 'Logs', 'mmgwc-logs', array( __CLASS__, 'render_logs' ) ),
			array( 'support_bundle', 'Support bundle', 'mmgwc-support-bundle', array( 'MMGWC_Support_Bundle', 'render_page' ) ),
			array( 'features_manager', 'Features', 'mmgwc-features', array( 'MMGWC_Feature_Manager', 'render_page' ) ),
			array( 'role_manager', 'Staff access', 'mmgwc-roles', array( 'MMGWC_Role_Manager', 'render_page' ) ),
			array( 'help', 'Help', 'mmgwc-help', array( __CLASS__, 'render_help' ) ),
		);
		foreach ( $pages as $page ) {
			if ( $page[0] !== '' && $page[0] !== 'settings' && ! MMGWC_Features::is_enabled( $page[0] ) ) {
				continue;
			}
			$cap = $page[4] ?? MMGWC_Features::cap_for( $page[0] );
			$title = $page[2] === 'mmgwc' ? 'MMG Checkout' : $page[1] . ' ‹ MMG Checkout';
			add_submenu_page( 'mmgwc', $title, $page[1], $cap, $page[2], $page[3] );
		}

		// Creating a request starts from the Payment requests page, so it has no menu entry of its own.
		// WordPress checks page access against the menu, so the entry is removed only once that check has passed.
		add_action( 'admin_head', array( __CLASS__, 'hide_create_entry' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'highlight_parent_entry' ) );
	}

	public static function hide_create_entry(): void {
		remove_submenu_page( 'mmgwc', 'mmgwc-payment-request-create' );
	}

	/**
	 * Keep "Payment requests" highlighted while a request is being created.
	 */
	public static function highlight_parent_entry( $submenu_file ) {
		global $plugin_page;
		return $plugin_page === 'mmgwc-payment-request-create' ? 'mmgwc-payment-requests' : $submenu_file;
	}

	public static function render_overview(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'mmg-checkout-woocommerce' ) );
		}

		$can_requests = self::can_open( 'payment_requests' );
		$actions = array();
		if ( $can_requests ) {
			$actions[] = array( 'label' => 'Create payment request', 'url' => admin_url( 'admin.php?page=mmgwc-payment-request-create' ), 'primary' => true, 'icon' => 'dashicons-plus-alt2' );
		}

		echo '<div class="wrap mmgwc-wrap">';
		MMGWC_Admin_UI::brandbar( 'Overview', array( 'lead' => 'MMG payments, requests and tools for this store.', 'actions' => $actions ) );

		if ( MMGWC_Features::user_can( 'settings' ) ) {
			MMGWC_Settings_Page::render_status_card();
		}

		self::render_overview_stats();

		echo '<div class="mmgwc-columns">';
		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Set up MMG</h2><p>From test account to live payments.</p></div></div>';
		echo '<ol class="mmgwc-steps">';
		echo '<li>Ask MMG Merchant Services for your <strong>Sandbox</strong> (test) account files. Include the response URL shown in <strong>Settings</strong>, under Payments.</li>';
		echo '<li>Upload the ZIP file MMG sends you in <strong>Settings</strong>, under MMG account.</li>';
		echo '<li>Keep the payment mode on <strong>Test</strong>, turn on <strong>Accept MMG payments</strong> and place a test order. Check that the order updates and that the MMG IDs are saved on it.</li>';
		echo '<li>Send MMG a short screen recording of a successful test payment. MMG then sends your <strong>Live</strong> account files.</li>';
		echo '<li>Upload the Live files, switch the payment mode to <strong>Live</strong> and make one small real payment.</li>';
		echo '</ol></section>';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>When a payment is stuck</h2><p>Work through these in order.</p></div></div>';
		echo '<ol class="mmgwc-steps">';
		echo '<li>Find the WooCommerce order number and the MMG transaction ID.</li>';
		echo '<li>Open the order and choose <strong>Verify payment</strong>. It asks MMG for the result and updates the order.</li>';
		echo '<li>Look in <strong>Logs</strong> for errors about that order.</li>';
		echo '<li>Still stuck? Download a <strong>Support bundle</strong> and send it to Revamped GY.</li>';
		echo '</ol></section>';
		echo '</div>';

		$tools = array(
			'payment_requests' => array( 'mmgwc-payment-requests', 'dashicons-email-alt', 'Payment requests', 'Send customers a link to pay an invoice.' ),
			'qr_payments'      => array( 'mmgwc-qr-payments', 'dashicons-smartphone', 'QR payments', 'Payment links and QR codes for set amounts or products.' ),
			'subscriptions'    => array( 'mmgwc-subscriptions', 'dashicons-update', 'Subscriptions', 'Renewal reminders and subscriber records.' ),
			'analytics'        => array( 'mmgwc-analytics', 'dashicons-chart-bar', 'Analytics', 'MMG orders and totals for the last 7 and 30 days.' ),
			'exports'          => array( 'mmgwc-exports', 'dashicons-media-spreadsheet', 'Exports', 'CSV files for accounts and reconciliation.' ),
			'settings'         => array( 'mmgwc-settings', 'dashicons-admin-settings', 'Settings', 'MMG account, checkout page, currency and logs.' ),
			'diagnostics'      => array( 'mmgwc-diagnostics', 'dashicons-heart', 'Diagnostics', 'Server checks, response URLs and exchange rates.' ),
			'logs'             => array( 'mmgwc-logs', 'dashicons-list-view', 'Logs', 'The latest events MMG Checkout recorded.' ),
			'support_bundle'   => array( 'mmgwc-support-bundle', 'dashicons-sos', 'Support bundle', 'A ZIP file for support, with keys removed.' ),
			'role_manager'     => array( 'mmgwc-roles', 'dashicons-groups', 'Staff access', 'Choose which staff roles see each page.' ),
		);
		$links = '';
		foreach ( $tools as $feature => $tool ) {
			if ( ! self::can_open( $feature ) ) {
				continue;
			}
			$links .= '<li><a href="' . esc_url( admin_url( 'admin.php?page=' . $tool[0] ) ) . '"><span class="dashicons ' . esc_attr( $tool[1] ) . '" aria-hidden="true"></span><strong>' . esc_html( $tool[2] ) . '</strong><span>' . esc_html( $tool[3] ) . '</span></a></li>';
		}
		if ( $links !== '' ) {
			echo '<section class="mmgwc-section" aria-labelledby="mmgwc-tools-heading"><h2 id="mmgwc-tools-heading" class="mmgwc-section-title">Tools</h2><ul class="mmgwc-tools">' . $links . '</ul></section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Keep your MMG keys safe</h2></div></div>';
		echo '<ul class="mmgwc-bullets">';
		echo '<li>Never email your MMG keys or share the ZIP file. Upload it here only.</li>';
		echo '<li>Give staff only the pages they need in <strong>Staff access</strong>.</li>';
		echo '<li>Keep WordPress, WooCommerce and MMG Checkout up to date.</li>';
		echo '</ul></section>';

		echo '</div>';
	}

	private static function can_open( string $feature ): bool {
		return MMGWC_Features::is_enabled( $feature ) && MMGWC_Features::user_can( $feature );
	}

	/**
	 * Counts for the last 30 days, each linking to the page that deals with it.
	 */
	private static function render_overview_stats(): void {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}
		$since = '>' . ( time() - 30 * DAY_IN_SECONDS );
		$count = static function ( array $args ): int {
			$result = wc_get_orders( array_merge( array( 'limit' => 1, 'paginate' => true, 'return' => 'ids' ), $args ) );
			return is_object( $result ) && isset( $result->total ) ? (int) $result->total : 0;
		};

		$tiles = array();
		$paid = $count( array( 'payment_method' => MMGWC_Payment_Context::METHODS, 'status' => wc_get_is_paid_statuses(), 'date_created' => $since ) );
		$tiles[] = array( 'Paid with MMG', $paid, 'Orders in the last 30 days', self::can_open( 'analytics' ) ? 'mmgwc-analytics' : '' );
		$waiting = $count( array( 'payment_method' => MMGWC_Payment_Context::METHODS, 'status' => array( 'pending', 'on-hold' ), 'date_created' => $since ) );
		$tiles[] = array( 'Waiting for payment', $waiting, 'Pending or on hold', '' );
		if ( self::can_open( 'payment_requests' ) ) {
			$open = $count( array( 'status' => array( 'pending', 'failed' ), 'meta_key' => MMGWC_META_PAYMENT_REQUEST, 'meta_value' => 'yes' ) );
			$tiles[] = array( 'Unpaid payment requests', $open, 'Pending or failed', 'mmgwc-payment-requests&status=unpaid' );
		}
		if ( self::can_open( 'subscriptions' ) && class_exists( 'MMGWC_Subscriptions' ) ) {
			$counts = MMGWC_Subscriptions::status_counts();
			$due = (int) ( $counts['due'] ?? 0 ) + (int) ( $counts['overdue'] ?? 0 );
			$tiles[] = array( 'Renewals due', $due, 'Due or overdue now', 'mmgwc-subscriptions' );
		}

		echo '<div class="mmgwc-stats">';
		foreach ( $tiles as $tile ) {
			$tag = $tile[3] !== '' ? 'a href="' . esc_url( admin_url( 'admin.php?page=' . $tile[3] ) ) . '"' : 'div';
			echo '<' . $tag . ' class="mmgwc-stat">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			echo '<p class="mmgwc-stat-label">' . esc_html( $tile[0] ) . '</p>';
			echo '<p class="mmgwc-stat-value">' . esc_html( number_format_i18n( $tile[1] ) ) . '</p>';
			echo '<p class="mmgwc-stat-note">' . esc_html( $tile[2] ) . '</p>';
			echo '</' . ( $tile[3] !== '' ? 'a' : 'div' ) . '>';
		}
		echo '</div>';
	}

	public static function render_logs(): void {
		if ( ! current_user_can( MMGWC_Features::cap_for( 'logs' ) ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'mmg-checkout-woocommerce' ) );
		}

		$logs_url = admin_url( 'admin.php?page=wc-status&tab=logs' );
		$problems_only = isset( $_GET['level'] ) && sanitize_key( wp_unslash( $_GET['level'] ) ) === 'problems'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.

		echo '<div class="wrap mmgwc-wrap">';
		MMGWC_Admin_UI::brandbar( 'Logs', array(
			'lead'    => 'The latest events MMG Checkout recorded, newest first.',
			'actions' => array( array( 'label' => 'All WooCommerce logs', 'url' => $logs_url ) ),
		) );

		$text = self::latest_log_text( 200 );
		$entries = array_reverse( self::parse_log( $text ) );
		$problem_levels = array( 'WARNING', 'ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY' );
		$problem_count = count( array_filter( $entries, static function ( array $entry ) use ( $problem_levels ): bool {
			return in_array( $entry['level'], $problem_levels, true );
		} ) );
		if ( $problems_only ) {
			$entries = array_values( array_filter( $entries, static function ( array $entry ) use ( $problem_levels ): bool {
				return in_array( $entry['level'], $problem_levels, true );
			} ) );
		}

		echo '<section class="mmgwc-card is-flush" aria-label="Log entries">';
		$base = admin_url( 'admin.php?page=mmgwc-logs' );
		echo '<div class="mmgwc-toolbar"><ul class="mmgwc-segments">';
		echo '<li><a href="' . esc_url( $base ) . '"' . ( $problems_only ? '' : ' aria-current="page"' ) . '>All</a></li>';
		echo '<li><a href="' . esc_url( add_query_arg( 'level', 'problems', $base ) ) . '"' . ( $problems_only ? ' aria-current="page"' : '' ) . '>Warnings and errors <span class="mmgwc-count">' . esc_html( (string) $problem_count ) . '</span></a></li>';
		echo '</ul><span class="mmgwc-toolbar-end">Source: <code>' . esc_html( MMGWC_LOG_SOURCE ) . '</code></span></div>';

		if ( empty( $entries ) ) {
			if ( $problems_only && $text !== '' ) {
				MMGWC_Admin_UI::empty_state( 'dashicons-yes-alt', 'No warnings or errors', 'None of the latest entries is a warning or an error.' );
			} else {
				$settings_link = MMGWC_Features::user_can( 'settings' ) ? '<a class="button" href="' . esc_url( MMGWC_Settings_Page::url( 'orders' ) ) . '">Open log settings</a>' : '';
				MMGWC_Admin_UI::empty_state( 'dashicons-list-view', 'Nothing logged yet', 'Turn on detailed logs in Settings, make a test payment, then look here again.', $settings_link );
			}
		} else {
			$tones = array( 'DEBUG' => 'neutral', 'INFO' => 'info', 'NOTICE' => 'info', 'WARNING' => 'warn' );
			echo '<div class="mmgwc-table-scroll"><table class="mmgwc-table is-stack"><thead><tr><th scope="col" class="is-shrink">Time</th><th scope="col" class="is-shrink">Level</th><th scope="col">Event</th></tr></thead><tbody>';
			foreach ( $entries as $entry ) {
				$time = $entry['time'] !== '' ? strtotime( $entry['time'] ) : false;
				echo '<tr>';
				echo '<td class="mmgwc-log-time" data-label="Time">' . esc_html( $time ? wp_date( 'j M Y, g:i:s a', $time ) : $entry['time'] ) . '</td>';
				echo '<td data-label="Level">' . MMGWC_Admin_UI::badge( ucfirst( strtolower( $entry['level'] ) ), $tones[ $entry['level'] ] ?? 'bad' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
				echo '<td data-label="Event"><div class="mmgwc-log-message">' . esc_html( $entry['message'] ) . '</div>';
				if ( $entry['context'] !== '' ) {
					echo '<details class="mmgwc-log-context"><summary>Details</summary><pre>' . esc_html( $entry['context'] ) . '</pre></details>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
			echo '<div class="mmgwc-table-foot"><span>' . esc_html( sprintf( 'Showing %d of the latest 200 lines.', count( $entries ) ) ) . '</span></div>';
		}
		echo '</section></div>';
	}

	/**
	 * Split WooCommerce log text into entries. Lines without a time stamp belong to the entry above.
	 *
	 * @return array<int,array{time:string,level:string,message:string,context:string}>
	 */
	private static function parse_log( string $text ): array {
		$entries = array();
		foreach ( preg_split( '/\R/', $text ) as $line ) {
			if ( preg_match( '/^(\d{4}-\d{2}-\d{2}T\S+)\s+(DEBUG|INFO|NOTICE|WARNING|ERROR|CRITICAL|ALERT|EMERGENCY)\s+(.*)$/', $line, $m ) ) {
				$parts = explode( ' CONTEXT: ', $m[3], 2 );
				$entries[] = array( 'time' => $m[1], 'level' => $m[2], 'message' => $parts[0], 'context' => self::pretty_context( $parts[1] ?? '' ) );
			} elseif ( trim( $line ) !== '' && ! empty( $entries ) ) {
				$entries[ count( $entries ) - 1 ]['context'] .= ( $entries[ count( $entries ) - 1 ]['context'] === '' ? '' : "\n" ) . $line;
			}
		}
		return $entries;
	}

	private static function pretty_context( string $json ): string {
		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) ) {
			return $json;
		}
		unset( $decoded['source'] );
		return empty( $decoded ) ? '' : (string) wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * The latest lines across the daily files. WooCommerce starts a new file each day,
	 * so the newest one alone can hide what happened minutes ago.
	 */
	private static function latest_log_text( int $lines ): string {
		$text = '';
		foreach ( self::log_files() as $path ) {
			$missing = $lines - substr_count( $text, "\n" );
			if ( $missing <= 0 ) {
				break;
			}
			$text = rtrim( self::tail_file( $path, $missing + 1 ), "\n" ) . "\n" . $text;
		}
		return $text;
	}

	/** @return string[] The plugin's readable log files, newest first. */
	private static function log_files(): array {
		$logging = '\\Automattic\\WooCommerce\\Utilities\\LoggingUtil';
		$directory = method_exists( $logging, 'get_log_directory' ) ? $logging::get_log_directory() : ( defined( 'WC_LOG_DIR' ) ? WC_LOG_DIR : '' );
		if ( (string) $directory === '' ) {
			return array();
		}
		$files = glob( trailingslashit( $directory ) . MMGWC_LOG_SOURCE . '-*.log' );
		$files = array_filter( (array) $files, 'is_readable' );
		usort( $files, static function ( string $a, string $b ): int { return (int) filemtime( $b ) <=> (int) filemtime( $a ); } );
		return $files;
	}

	private static function tail_file( string $path, int $lines = 200 ): string {
		// Hard safety cap so a pathological log file can't exhaust memory while tailing.
		$MAX_BYTES = 2 * 1024 * 1024;

		$fp = @fopen( $path, 'rb' );
		if ( ! $fp ) {
			return '';
		}
		$buffer = '';
		$chunk_size = 4096;
		$line_count = 0;

		if ( fseek( $fp, 0, SEEK_END ) !== 0 ) {
			fclose( $fp );
			return '';
		}
		$filesize = ftell( $fp );
		$pos = (int) $filesize;

		$read_total = 0;
		while ( $pos > 0 && $line_count <= $lines && $read_total < $MAX_BYTES ) {
			$read = min( $chunk_size, $pos, $MAX_BYTES - $read_total );
			$pos -= $read;
			if ( fseek( $fp, $pos ) !== 0 ) { break; }
			$data = fread( $fp, $read );
			if ( $data === false ) { break; }
			$buffer = $data . $buffer;
			$read_total += $read;
			$line_count = substr_count( $buffer, "\n" );
		}
		fclose( $fp );

		$parts = explode( "\n", $buffer );
		$parts = array_slice( $parts, max( 0, count( $parts ) - $lines ) );
		return implode( "\n", $parts );
	}

	public static function render_help(): void {
		if ( ! current_user_can( MMGWC_Features::cap_for( 'help' ) ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'mmg-checkout-woocommerce' ) );
		}

		echo '<div class="wrap mmgwc-wrap">';
		MMGWC_Admin_UI::brandbar( 'Help', array(
			'lead'    => 'Answers to common questions about MMG Checkout.',
			'actions' => array( array( 'label' => 'Plugin details', 'url' => 'https://revamped.gy/mmg-woocommerce-plugin-guyana' ) ),
		) );

		echo '<div class="mmgwc-columns is-wide-start"><div class="mmgwc-stack">';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Getting your MMG account files</h2><p>You test with Sandbox files first, then MMG sends the Live files.</p></div></div>';
		echo '<ol class="mmgwc-steps">';
		echo '<li>Ask MMG Merchant Services for the <strong>Sandbox</strong> (UAT) package. The ZIP file is usually named like <strong>MMG Checkout UAT (#######)</strong>. If MMG asks for a response URL, copy it from <strong>Settings</strong>, under Payments.</li>';
		echo '<li>Upload the ZIP file in <strong>Settings</strong>, under MMG account. If MMG sends the files separately, use <strong>Importer</strong> for setup.cfg and the two key files.</li>';
		echo '<li>Test until a payment works from start to finish.</li>';
		echo '<li>Send a short video of a successful test payment to the MMG contact who sent your Sandbox package.</li>';
		echo '<li>MMG sends the <strong>Live</strong> files. Upload them and switch the payment mode to <strong>Live</strong>.</li>';
		echo '</ol></section>';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Common problems</h2></div></div>';
		echo '<dl class="mmgwc-rows">';
		echo '<div><dt>Order stuck on Pending payment</dt><dd>Open the order and choose Verify payment. Check Logs if it still does not change.</dd></div>';
		echo '<div><dt>Customer paid but closed the tab</dt><dd>Verify payment asks MMG for the transaction and updates the order.</dd></div>';
		echo '<div><dt>Paid on MMG but not updated here</dt><dd>Check that the response URL MMG has matches the one in Settings, under Payments.</dd></div>';
		echo '<div><dt>A saved key cannot be read</dt><dd>The site\'s WordPress security keys changed after the MMG keys were saved. Enter the MMG keys again in Settings.</dd></div>';
		echo '<div><dt>Errors after changing mode</dt><dd>Check that the keys for the selected mode, Test or Live, are the ones MMG sent for that mode.</dd></div>';
		echo '</dl></section>';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>QR payments</h2><p>A link and QR code that takes the customer to pay for a set amount or a product.</p></div></div>';
		echo '<ol class="mmgwc-steps">';
		echo '<li>Open <strong>QR payments</strong> and create a link for an amount or a product.</li>';
		echo '<li>Share the link or the QR code with the customer.</li>';
		echo '<li>The customer pays on MMG and the order is marked paid here.</li>';
		echo '</ol>';
		echo '<p class="mmgwc-hint">This shortcode shows signed-in store managers the same form on a page. Customers see nothing there:</p>';
		echo '<pre class="mmgwc-code">[mmgwc_qr_pay type="amount" label="Pay with MMG" amount="5000" auto_redirect="no" show_qr="yes"]</pre>';
		echo '</section>';

		echo '</div><div class="mmgwc-stack">';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Need support?</h2><p>Have the WooCommerce order number and the MMG transaction ID ready.</p></div></div>';
		echo '<dl class="mmgwc-rows">';
		echo '<div><dt>Email</dt><dd><a href="mailto:contact@revamped.gy">contact@revamped.gy</a></dd></div>';
		echo '<div><dt>WhatsApp</dt><dd><a href="' . esc_url( 'https://wa.me/5927203747' ) . '" target="_blank" rel="noopener">+592 720 3747</a></dd></div>';
		echo '</dl>';
		echo '<div class="mmgwc-form-actions">';
		if ( self::can_open( 'support_bundle' ) ) {
			echo '<a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=mmgwc-support-bundle' ) ) . '">Create support bundle</a>';
		}
		if ( self::can_open( 'diagnostics' ) ) {
			echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=mmgwc-diagnostics' ) ) . '">Open diagnostics</a>';
		}
		echo '</div>';
		echo '</section>';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Where things are</h2></div></div>';
		echo '<dl class="mmgwc-rows">';
		echo '<div><dt>Keys and mode</dt><dd>Settings</dd></div>';
		echo '<div><dt>Response URL</dt><dd>Settings, under Payments</dd></div>';
		echo '<div><dt>Invoices</dt><dd>Payment requests</dd></div>';
		echo '<div><dt>Renewals</dt><dd>Subscriptions</dd></div>';
		echo '<div><dt>Reports</dt><dd>Analytics and Exports</dd></div>';
		echo '<div><dt>Problems</dt><dd>Diagnostics, Logs and Support bundle</dd></div>';
		echo '</dl></section>';

		echo '<p class="mmgwc-hint">Built and updated by <a href="' . esc_url( 'https://revamped.gy' ) . '" target="_blank" rel="noopener">Revamped GY</a>. Version ' . esc_html( MMGWC_VERSION ) . '.</p>';

		echo '</div></div></div>';
	}
}
