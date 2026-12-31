<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class MMGWC_Blocks {

	private static $initialized = false;

	/**
	 * Initialise Blocks integration early.
	 *
	 * Some WooCommerce versions fire Blocks hooks very early, so we hook directly into
	 * woocommerce_blocks_payment_method_type_registration rather than relying on woocommerce_blocks_loaded.
	 */
	public static function init() {
		if ( self::$initialized ) {
			return;
		}
		self::$initialized = true;

		add_action( 'woocommerce_blocks_payment_method_type_registration', array( __CLASS__, 'register' ), 10, 1 );
		add_action( 'woocommerce_blocks_checkout_enqueue_data', array( __CLASS__, 'enqueue_style' ) );
	}

	/**
	 * WooCommerce asks a payment method for its scripts on every page, so the style is added here,
	 * where a Checkout block is shown.
	 */
	public static function enqueue_style(): void {
		wp_enqueue_style( 'mmgwc-gateway-frontend', MMGWC_PLUGIN_URL . 'assets/css/gateway.css', array(), MMGWC_VERSION );
	}

	/**
	 * Register the MMG payment method with WooCommerce Blocks.
	 *
	 * @param mixed $payment_method_registry Payment method registry instance.
	 */
	public static function register( $payment_method_registry ) {
		if ( ! class_exists( AbstractPaymentMethodType::class ) ) {
			return;
		}

		require_once MMGWC_PLUGIN_DIR . 'includes/blocks/class-mmgwc-blocks-integration.php';
		require_once MMGWC_PLUGIN_DIR . 'includes/blocks/class-mmgwc-initiated-blocks-integration.php';

		if ( is_object( $payment_method_registry ) && method_exists( $payment_method_registry, 'register' ) ) {
			$payment_method_registry->register( new MMGWC_Blocks_Integration() );
			$payment_method_registry->register( new MMGWC_Initiated_Blocks_Integration() );
		}
	}
}
