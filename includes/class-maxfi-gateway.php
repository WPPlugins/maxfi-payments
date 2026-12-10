<?php
/**
 * WooCommerce payment gateway.
 *
 * @package MaxfiPayments
 */

defined( 'ABSPATH' ) || exit;

/**
 * MAXFI gateway: payment on the MAXFI payment page or in the MAXFI widget.
 */
class Maxfi_Gateway extends WC_Payment_Gateway {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = Maxfi_Plugin::GATEWAY_ID;
		$this->has_fields         = false;
		$this->method_title       = __( 'MAXFI', 'maxfi-payments' );
		$this->method_description = __( 'Card payments on the MAXFI payment page or in the MAXFI widget. Card details are entered only on the MAXFI side and never reach your website.', 'maxfi-payments' );
		$this->supports           = array( 'products', 'refunds' );
		$this->icon               = '';

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'receipt_page' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
	}

	/**
	 * Settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'              => array(
				'title'   => __( 'Enable', 'maxfi-payments' ),
				'type'    => 'checkbox',
				'label'   => __( 'Accept payments with MAXFI', 'maxfi-payments' ),
				'default' => 'no',
			),
			'connection'           => array(
				'title' => __( 'Connection', 'maxfi-payments' ),
				'type'  => 'maxfi_connection',
			),
			'title'                => array(
				'title'   => __( 'Title', 'maxfi-payments' ),
				'type'    => 'text',
				'default' => __( 'Bank card', 'maxfi-payments' ),
			),
			'description'          => array(
				'title'   => __( 'Description', 'maxfi-payments' ),
				'type'    => 'textarea',
				'default' => __( 'You will enter your card details on the secure MAXFI payment page.', 'maxfi-payments' ),
			),
			'mode'                 => array(
				'title'       => __( 'Mode', 'maxfi-payments' ),
				'type'        => 'select',
				'default'     => 'test',
				'options'     => array(
					'test' => __( 'Test (no money is charged)', 'maxfi-payments' ),
					'live' => __( 'Live', 'maxfi-payments' ),
				),
				'description' => __( 'Live mode works only after MAXFI enables live payments for your account. Until then the module stays in test mode.', 'maxfi-payments' ),
			),
			'checkout_type'        => array(
				'title'       => __( 'Payment form', 'maxfi-payments' ),
				'type'        => 'select',
				'default'     => 'redirect',
				'options'     => array(
					'redirect' => __( 'MAXFI payment page (redirect)', 'maxfi-payments' ),
					'widget'   => __( 'MAXFI widget over your site', 'maxfi-payments' ),
				),
				'description' => __( 'In both cases the card form belongs to MAXFI; the widget opens it in a window over the order page.', 'maxfi-payments' ),
			),
			'manual'               => array(
				'title'       => __( 'Keys entered by hand', 'maxfi-payments' ),
				'type'        => 'title',
				'description' => __( 'Use only if "Connect website" is not possible. Create the keys in the MAXFI merchant portal (Developers → API keys) and set the webhook URL shown above there.', 'maxfi-payments' ),
			),
			'test_secret_key'      => array(
				'title' => __( 'Test secret key', 'maxfi-payments' ),
				'type'  => 'password',
			),
			'test_publishable_key' => array(
				'title' => __( 'Test publishable key (widget)', 'maxfi-payments' ),
				'type'  => 'text',
			),
			'live_secret_key'      => array(
				'title' => __( 'Live secret key', 'maxfi-payments' ),
				'type'  => 'password',
			),
			'live_publishable_key' => array(
				'title' => __( 'Live publishable key (widget)', 'maxfi-payments' ),
				'type'  => 'text',
			),
			'webhook_secret'       => array(
				'title' => __( 'Webhook secret', 'maxfi-payments' ),
				'type'  => 'password',
			),
			'debug'                => array(
				'title'   => __( 'Log', 'maxfi-payments' ),
				'type'    => 'checkbox',
				'label'   => __( 'Write MAXFI requests to the WooCommerce log (keys and card data are never logged)', 'maxfi-payments' ),
				'default' => 'no',
			),
		);
	}

	/**
	 * Validates secret keys entered by hand.
	 *
	 * @param string $key   Field key.
	 * @param string $value Value.
	 * @return string
	 */
	public function validate_password_field( $key, $value ) {
		$value = trim( (string) wp_unslash( $value ) );
		if ( '' === $value ) {
			return '';
		}
		if ( 'webhook_secret' === $key ) {
			return sanitize_text_field( $value );
		}
		$prefix = 'test_secret_key' === $key ? 'test' : 'live';
		if ( ! preg_match( '/^(sk|rk)_' . $prefix . '_[A-Za-z0-9_]+$/', $value ) ) {
			/* translators: %s: expected key prefix */
			WC_Admin_Settings::add_error( sprintf( __( 'The key must start with sk_%1$s_ or rk_%1$s_. The key was not saved.', 'maxfi-payments' ), $prefix ) );
			return (string) $this->get_option( $key );
		}
		return $value;
	}

	/**
	 * Validates publishable keys.
	 *
	 * @param string $key   Field key.
	 * @param string $value Value.
	 * @return string
	 */
	public function validate_text_field( $key, $value ) {
		$value = trim( (string) wp_unslash( $value ) );
		if ( in_array( $key, array( 'test_publishable_key', 'live_publishable_key' ), true ) && '' !== $value && 0 !== strpos( $value, 'pk_' ) ) {
			WC_Admin_Settings::add_error( __( 'A publishable key starts with pk_. Never put a secret key here.', 'maxfi-payments' ) );
			return (string) $this->get_option( $key );
		}
		return parent::validate_text_field( $key, $value );
	}

	/**
	 * Renders the connection block (status, connect / disconnect buttons).
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_maxfi_connection_html( $key, $data ) {
		ob_start();
		Maxfi_Connect::render_settings_block( isset( $data['title'] ) ? $data['title'] : '' );
		return (string) ob_get_clean();
	}

	/**
	 * Admin options with a test mode banner.
	 */
	public function admin_options() {
		if ( Maxfi_Plugin::is_test_mode() ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Test mode.', 'maxfi-payments' ) . '</strong> ' . esc_html__( 'Payments go to the MAXFI sandbox; no money is charged. Use the MAXFI test cards.', 'maxfi-payments' ) . '</p></div>';
		}
		parent::admin_options();
	}

	/**
	 * Available only with a key and a supported currency format.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! parent::is_available() ) {
			return false;
		}
		$creds = Maxfi_Plugin::credentials();
		if ( '' === $creds['secret_key'] ) {
			return false;
		}
		$currency = get_woocommerce_currency();
		if ( ! empty( $creds['allowed_currencies'] ) && ! in_array( $currency, $creds['allowed_currencies'], true ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Description on the checkout with a test mode notice.
	 *
	 * @return string
	 */
	public function get_description() {
		$description = parent::get_description();
		if ( Maxfi_Plugin::is_test_mode() ) {
			$description = trim( $description . ' ' . __( 'Test mode: no money will be charged.', 'maxfi-payments' ) );
		}
		return $description;
	}

	/**
	 * Creates a payment session and sends the customer to MAXFI.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wc_add_notice( __( 'Order not found.', 'maxfi-payments' ), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( 'widget' === $this->get_option( 'checkout_type', 'redirect' ) && '' !== Maxfi_Plugin::credentials()['publishable_key'] ) {
			// The widget opens on the order-pay page; the session is created there by AJAX.
			return array(
				'result'   => 'success',
				'redirect' => $order->get_checkout_payment_url( true ),
			);
		}

		try {
			$session = $this->create_session( $order, 'checkout' );
		} catch ( Maxfi_Api_Error $e ) {
			self::log( 'Checkout session failed: ' . $e->error_code . ' ' . $e->getMessage() . ' request_id=' . $e->request_id );
			wc_add_notice( self::customer_error( $e ), 'error' );
			return array( 'result' => 'failure' );
		}

		return array(
			'result'   => 'success',
			'redirect' => $session['checkout_url'],
		);
	}

	/**
	 * Creates or reuses a MAXFI session for the order.
	 *
	 * An unexpired session for the same amount is reused, so a double click or a page
	 * reload does not create a second payment link.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $kind  checkout (payment page) or widget.
	 * @return array{id:string,checkout_url:string}
	 * @throws Maxfi_Api_Error On API error.
	 */
	public function create_session( WC_Order $order, $kind ) {
		$currency = $order->get_currency();
		$amount   = Maxfi_Plugin::to_minor( $order->get_total(), $currency );
		$sum_key  = $kind . '|' . $amount . '|' . $currency . '|' . Maxfi_Plugin::credentials()['mode'];

		$existing = (string) $order->get_meta( Maxfi_Plugin::META_SESSION );
		$expires  = (int) $order->get_meta( Maxfi_Plugin::META_SESSION_EXP );
		if ( '' !== $existing && $order->get_meta( Maxfi_Plugin::META_SESSION_SUM ) === $sum_key && $expires > time() + 300 ) {
			return array(
				'id'           => $existing,
				'checkout_url' => (string) $order->get_meta( Maxfi_Plugin::META_SESSION_URL ),
			);
		}

		$attempt = (int) $order->get_meta( Maxfi_Plugin::META_ATTEMPT ) + 1;
		$creds   = Maxfi_Plugin::credentials();
		$body    = array(
			'amount'      => $amount,
			'currency'    => $currency,
			/* translators: %s: order number */
			'description' => substr( sprintf( __( 'Order %s', 'maxfi-payments' ), $order->get_order_number() ), 0, 500 ),
			'order_id'    => substr( (string) $order->get_id(), 0, 128 ),
			'language'    => Maxfi_Plugin::language(),
			'success_url' => $this->get_return_url( $order ),
			'cancel_url'  => $order->get_checkout_payment_url( false ),
			'metadata'    => array(
				'wc_order_id'     => (string) $order->get_id(),
				'wc_order_number' => (string) $order->get_order_number(),
				'source'          => 'woocommerce',
			),
		);
		if ( 'checkout' === $kind ) {
			// The payment page session can carry its own webhook URL; the widget session uses the channel webhook.
			$body['webhook_url'] = Maxfi_Plugin::webhook_url();
			$email               = $order->get_billing_email();
			if ( is_email( $email ) ) {
				$body['customer'] = array( 'email' => $email );
			}
		}

		$site    = '' !== $creds['site_id'] ? $creds['site_id'] : md5( home_url() );
		$key     = 'wc-' . substr( $site, 0, 32 ) . '-' . $order->get_id() . '-' . $attempt;
		$api     = Maxfi_Plugin::api();
		$path    = 'checkout' === $kind ? '/v2/payments/checkout' : '/widget/v1/session';
		$result  = $api->post( $path, $body, 'checkout' === $kind ? $key : null );
		$payload = isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : $result;

		$session_id = isset( $payload['id'] ) ? Maxfi_Orders::clean_id( $payload['id'] ) : '';
		if ( '' === $session_id && isset( $payload['session_id'] ) ) {
			$session_id = Maxfi_Orders::clean_id( $payload['session_id'] );
		}
		if ( '' === $session_id ) {
			throw new Maxfi_Api_Error( 'MAXFI did not return a session id', 'NO_SESSION_ID', 200 );
		}
		$url        = isset( $payload['checkout_url'] ) && is_string( $payload['checkout_url'] ) ? esc_url_raw( $payload['checkout_url'], array( 'https' ) ) : '';
		$expires_at = isset( $payload['expires_at'] ) && is_string( $payload['expires_at'] ) ? strtotime( sanitize_text_field( $payload['expires_at'] ) ) : false;

		$order->update_meta_data( Maxfi_Plugin::META_ATTEMPT, $attempt );
		$order->update_meta_data( Maxfi_Plugin::META_SESSION, $session_id );
		$order->update_meta_data( Maxfi_Plugin::META_SESSION_URL, $url );
		$order->update_meta_data( Maxfi_Plugin::META_SESSION_EXP, $expires_at ? $expires_at : time() + 1800 );
		$order->update_meta_data( Maxfi_Plugin::META_SESSION_SUM, $sum_key );
		$order->set_transaction_id( $session_id );
		$order->save();
		/* translators: %s: session id */
		$order->add_order_note( sprintf( __( 'MAXFI payment session created: %s', 'maxfi-payments' ), $session_id ) );

		self::log( 'Session ' . $session_id . ' created for order ' . $order->get_id() );
		return array(
			'id'           => $session_id,
			'checkout_url' => $url,
		);
	}

	/**
	 * Order-pay page in widget mode: opens the MAXFI widget.
	 *
	 * @param int $order_id Order id.
	 */
	public function receipt_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->is_paid() ) {
			return;
		}
		$creds = Maxfi_Plugin::credentials();
		wp_enqueue_script( 'maxfi-widget-sdk', $creds['gateway_url'] . '/widget/v1/maxfi.js', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the SDK is versioned by MAXFI.
		wp_enqueue_script( 'maxfi-widget', MAXFI_PAYMENTS_URL . 'assets/js/widget.js', array( 'maxfi-widget-sdk' ), MAXFI_PAYMENTS_VERSION, true );
		wp_localize_script(
			'maxfi-widget',
			'maxfiWidget',
			array(
				'publishableKey' => $creds['publishable_key'],
				'locale'         => Maxfi_Plugin::language(),
				'sessionUrl'     => add_query_arg(
					array(
						'action'    => 'maxfi_widget_session',
						'order_id'  => $order->get_id(),
						'order_key' => $order->get_order_key(),
					),
					admin_url( 'admin-ajax.php' )
				),
				'returnUrl'      => $this->get_return_url( $order ),
				'i18n'           => array(
					'error' => __( 'The payment could not be completed. Please try again.', 'maxfi-payments' ),
				),
			)
		);
		echo '<p>' . esc_html__( 'Click the button to enter your card details in the secure MAXFI window.', 'maxfi-payments' ) . '</p>';
		if ( Maxfi_Plugin::is_test_mode() ) {
			echo '<p><strong>' . esc_html__( 'Test mode: no money will be charged.', 'maxfi-payments' ) . '</strong></p>';
		}
		echo '<p id="maxfi-widget-error" role="alert" style="display:none"></p>';
		echo '<button type="button" class="button alt" id="maxfi-widget-pay">' . esc_html__( 'Pay', 'maxfi-payments' ) . '</button>';
	}

	/**
	 * Thank-you page: the order is confirmed by MAXFI, not by the return to this page.
	 *
	 * @param int $order_id Order id.
	 */
	public function thankyou_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order && ! $order->is_paid() && $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			echo '<p>' . esc_html__( 'We are waiting for MAXFI to confirm the payment. The order status will update automatically within a few minutes.', 'maxfi-payments' ) . '</p>';
		}
	}

	/**
	 * Refund from the order screen.
	 *
	 * @param int        $order_id Order id.
	 * @param float|null $amount   Amount.
	 * @param string     $reason   Reason.
	 * @return bool|WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'maxfi_refund', __( 'Order not found.', 'maxfi-payments' ) );
		}
		$payment_id = (string) $order->get_meta( Maxfi_Plugin::META_PAYMENT_ID );
		if ( '' === $payment_id ) {
			$payment_id = (string) $order->get_meta( Maxfi_Plugin::META_SESSION );
		}
		if ( '' === $payment_id || ! $order->is_paid() ) {
			return new WP_Error( 'maxfi_refund', __( 'This order has no confirmed MAXFI payment to refund.', 'maxfi-payments' ) );
		}
		if ( null === $amount || (float) $amount <= 0 ) {
			return new WP_Error( 'maxfi_refund', __( 'Enter a refund amount.', 'maxfi-payments' ) );
		}

		// The WooCommerce refund object already exists: its id makes the request idempotent.
		$refund_ids = wc_get_orders(
			array(
				'type'    => 'shop_order_refund',
				'parent'  => $order->get_id(),
				'limit'   => 1,
				'orderby' => 'ID',
				'order'   => 'DESC',
				'return'  => 'ids',
			)
		);
		$refund_id  = ! empty( $refund_ids ) ? (int) $refund_ids[0] : 0;
		$creds      = Maxfi_Plugin::credentials();
		$site       = '' !== $creds['site_id'] ? $creds['site_id'] : md5( home_url() );
		$key        = 'wc-refund-' . substr( $site, 0, 32 ) . '-' . ( $refund_id ? $refund_id : $order->get_id() . '-' . time() );
		$minor      = Maxfi_Plugin::to_minor( $amount, $order->get_currency() );

		// Counted before the call so that the refund webhook does not record it again.
		$known = (int) $order->get_meta( Maxfi_Plugin::META_REFUNDED_SUM );
		$order->update_meta_data( Maxfi_Plugin::META_REFUNDED_SUM, $known + $minor );
		$order->save();

		$body = array(
			'amount'          => $minor,
			'idempotency_key' => $key,
		);
		if ( '' !== (string) $reason ) {
			$body['reason'] = substr( sanitize_text_field( $reason ), 0, 500 );
		}

		try {
			$result = Maxfi_Plugin::api()->post( '/v2/payments/' . rawurlencode( $payment_id ) . '/refund', $body, $key );
		} catch ( Maxfi_Api_Error $e ) {
			if ( ! $e->is_transport_error() ) {
				$order->update_meta_data( Maxfi_Plugin::META_REFUNDED_SUM, $known );
				$order->save();
			}
			self::log( 'Refund failed: ' . $e->error_code . ' ' . $e->getMessage() . ' request_id=' . $e->request_id );
			if ( $e->is_transport_error() ) {
				return new WP_Error( 'maxfi_refund', __( 'MAXFI did not answer. The refund may still have been made: check the payment in the MAXFI merchant portal before trying again.', 'maxfi-payments' ) );
			}
			/* translators: 1: error message, 2: request id */
			return new WP_Error( 'maxfi_refund', sprintf( __( 'MAXFI declined the refund: %1$s (request %2$s)', 'maxfi-payments' ), $e->getMessage(), $e->request_id ) );
		}

		$status = isset( $result['status'] ) && is_string( $result['status'] ) ? sanitize_key( $result['status'] ) : '';
		if ( 'refund_pending' === $status ) {
			/* translators: %s: amount */
			$order->add_order_note( sprintf( __( 'MAXFI accepted the refund of %s and is confirming it with the bank. Do not repeat it; check the payment in the MAXFI merchant portal.', 'maxfi-payments' ), wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ) );
		} else {
			/* translators: %s: amount */
			$order->add_order_note( sprintf( __( 'Refund of %s made through MAXFI.', 'maxfi-payments' ), wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ) );
		}
		return true;
	}

	/**
	 * Message for the customer: never shows internal details.
	 *
	 * @param Maxfi_Api_Error $e Error.
	 * @return string
	 */
	public static function customer_error( Maxfi_Api_Error $e ) {
		if ( 'CURRENCY_NOT_ALLOWED' === $e->error_code ) {
			return __( 'Payment in this currency is not available. Please contact the store.', 'maxfi-payments' );
		}
		return __( 'The payment could not be started. Please try again in a minute or choose another payment method.', 'maxfi-payments' );
	}

	/**
	 * Writes to the WooCommerce log when logging is enabled. Never pass keys or card data.
	 *
	 * @param string $message Message.
	 * @param string $level   Level.
	 */
	public static function log( $message, $level = 'info' ) {
		if ( 'yes' !== Maxfi_Plugin::setting( 'debug', 'no' ) && 'error' !== $level ) {
			return;
		}
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'maxfi-payments' ) );
		}
	}
}
