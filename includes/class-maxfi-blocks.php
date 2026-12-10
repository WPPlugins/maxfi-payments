<?php
/**
 * Block checkout (WooCommerce Blocks) integration.
 *
 * The block checkout calls Maxfi_Gateway::process_payment() on the server and follows
 * its redirect, so the payment flow is the same as in the classic checkout.
 *
 * @package MaxfiPayments
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * MAXFI payment method for the block checkout.
 */
final class Maxfi_Blocks extends AbstractPaymentMethodType {

	/**
	 * Payment method name; must match the gateway id.
	 *
	 * @var string
	 */
	protected $name = 'maxfi';

	/**
	 * Gateway instance.
	 *
	 * @var Maxfi_Gateway|null
	 */
	private $gateway = null;

	/**
	 * Loads settings.
	 */
	public function initialize() {
		$this->settings = Maxfi_Plugin::settings();
		$gateways       = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		$this->gateway  = isset( $gateways[ Maxfi_Plugin::GATEWAY_ID ] ) ? $gateways[ Maxfi_Plugin::GATEWAY_ID ] : null;
	}

	/**
	 * Whether the method is shown.
	 *
	 * @return bool
	 */
	public function is_active() {
		return $this->gateway ? $this->gateway->is_available() : false;
	}

	/**
	 * Script handles.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'maxfi-blocks',
			MAXFI_PAYMENTS_URL . 'assets/js/blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			MAXFI_PAYMENTS_VERSION,
			true
		);
		return array( 'maxfi-blocks' );
	}

	/**
	 * Data available to the script as getSetting( 'maxfi_data' ).
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		return array(
			'title'       => $this->gateway ? $this->gateway->get_title() : __( 'Bank card', 'maxfi-payments' ),
			'description' => $this->gateway ? $this->gateway->get_description() : '',
			'testMode'    => Maxfi_Plugin::is_test_mode(),
			'testLabel'   => __( 'Test mode', 'maxfi-payments' ),
			'supports'    => $this->gateway ? array_values( array_filter( $this->gateway->supports, array( $this->gateway, 'supports' ) ) ) : array( 'products' ),
		);
	}
}
