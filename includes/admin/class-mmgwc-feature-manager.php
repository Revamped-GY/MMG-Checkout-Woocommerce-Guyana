<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MMGWC_Feature_Manager {
	private const CAP = 'mmgwc_manage_features';

	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_post_mmgwc_save_features', array( __CLASS__, 'handle_save' ) );
	}

	public static function render_page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'mmg-checkout-woocommerce' ) );
		}

		$registry = MMGWC_Features::registry();
		$flags    = get_option( MMGWC_Features::OPTION_FLAGS );
		if ( ! is_array( $flags ) ) {
			$flags = array();
		}

		echo '<div class="wrap mmgwc-wrap">';
		MMGWC_Admin_UI::brandbar( 'Features', array(
			'lead' => 'Turn off the parts of MMG Checkout this store does not use. They leave the menu and stop running. Their saved data stays.',
		) );

		if ( isset( $_GET['updated'] ) && $_GET['updated'] === '1' ) {
			echo '<div class="notice notice-success"><p>Features saved.</p></div>';
		}

		$action = admin_url( 'admin-post.php' );
		echo '<form method="post" action="' . esc_url( $action ) . '" class="mmgwc-stack mmgwc-narrow">';
		echo '<input type="hidden" name="action" value="mmgwc_save_features">';
		wp_nonce_field( 'mmgwc_save_features', 'mmgwc_nonce' );

		$optional = array();
		$always   = array();
		foreach ( $registry as $slug => $def ) {
			if ( ! empty( $def['locked'] ) ) {
				$always[ $slug ] = $def;
			} else {
				$optional[ $slug ] = $def;
			}
		}

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Optional parts</h2></div></div>';
		echo '<div class="mmgwc-switches">';
		foreach ( $optional as $slug => $def ) {
			$enabled = isset( $flags[ $slug ] ) ? (bool) $flags[ $slug ] : ! empty( $def['default'] );
			$id = 'mmgwc-feature-' . $slug;
			echo '<div class="mmgwc-field mmgwc-toggle"><label for="' . esc_attr( $id ) . '"><span class="mmgwc-label">' . esc_html( (string) ( $def['label'] ?? $slug ) ) . '</span>';
			echo '<input type="checkbox" role="switch" id="' . esc_attr( $id ) . '" name="features[' . esc_attr( $slug ) . ']" value="1" aria-describedby="' . esc_attr( $id ) . '-hint"' . checked( $enabled, true, false ) . '></label>';
			echo '<p class="mmgwc-hint" id="' . esc_attr( $id ) . '-hint">' . esc_html( (string) ( $def['desc'] ?? '' ) ) . '</p></div>';
		}
		echo '</div></section>';

		echo '<section class="mmgwc-card"><div class="mmgwc-card-head"><div><h2>Always on</h2><p>MMG Checkout needs these to work.</p></div></div>';
		echo '<ul class="mmgwc-checks">';
		foreach ( $always as $slug => $def ) {
			echo '<li><span class="dashicons dashicons-lock" aria-hidden="true"></span><span><strong>' . esc_html( (string) ( $def['label'] ?? $slug ) ) . '</strong>' . esc_html( (string) ( $def['desc'] ?? '' ) ) . '</span>';
			echo '<input type="hidden" name="features[' . esc_attr( $slug ) . ']" value="1"></li>';
		}
		echo '</ul></section>';

		echo '<div class="mmgwc-form-actions"><button type="submit" class="button button-primary">Save features</button></div>';
		echo '</form>';
		echo '</div>';
	}

	public static function handle_save(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'mmg-checkout-woocommerce' ) );
		}
		check_admin_referer( 'mmgwc_save_features', 'mmgwc_nonce' );

		$features = isset( $_POST['features'] ) ? (array) wp_unslash( $_POST['features'] ) : array();
		$registry = MMGWC_Features::registry();
		$new = array();
		foreach ( $features as $k => $v ) {
			$slug = sanitize_key( (string) $k );
			if ( ! array_key_exists( $slug, $registry ) ) {
				// Drop unknown slugs so the database only ever stores known flags.
				continue;
			}
			$new[ $slug ] = (bool) $v;
		}
		MMGWC_Features::update_flags( $new );

		MMGWC_Logger::info( 'MMG feature flags updated', array( 'user_id' => get_current_user_id() ) );

		wp_safe_redirect( admin_url( 'admin.php?page=mmgwc-features&updated=1' ) );
		exit;
	}
}
