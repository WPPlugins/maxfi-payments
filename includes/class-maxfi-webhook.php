<?php
/**
 * MAXFI webhook receiver and the widget session endpoint.
 *
 * Webhook URL: https://<site>/?wc-api=maxfi
 *
 * @package MaxfiPayments
 */

defined( 'ABSPATH' ) || exit;

/**
 * Public endpoints.
 */
class Maxfi_Webhook {

	const EVENT_TTL = 7 * DAY_IN_SECONDS;

	/**
	 * Registers hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_api_' . Maxfi_Plugin::GATEWAY_ID, array( __CLASS__, 'handle' ) );
		add_action( 'wp_ajax_maxfi_widget_session', array( __CLASS__, 'widget_session' ) );
		add_action( 'wp_ajax_nopriv_maxfi_widget_session', array( __CLASS__, 'widget_session' ) );
	}

	/**
	 * Checks the X-MAXFI-Signature header: sha256=<hex HMAC-SHA256(secret, raw body)>.
	 *
	 * @param string $raw    Raw request body, exactly as received.
	 * @param string $header Header value.
	 * @param string $secret Webhook secret.
	 * @return bool
	 */
	public static function verify_signature( $raw, $header, $secret ) {
		$secret = (string) $secret;
		$header = trim( (string) $header );
		if ( '' === $secret || 0 !== strpos( $header, 'sha256=' ) ) {
			return false;
		}
		$given = strtolower( substr( $header, 7 ) );
		if ( ! preg_match( '/^[0-9a-f]{64}$/', $given ) ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', (string) $raw, $secret );
		return hash_equals( $expected, $given );
	}

	/**
	 * Handles a webhook delivery.
	 */
	public static function handle() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			self::respond( 405, 'method_not_allowed' );
		}

		// The raw body is used only for the signature check, byte for byte as MAXFI signed it.
		// Fields taken from it are sanitized below (Maxfi_Orders::clean_id and friends).
		$raw       = (string) file_get_contents( 'php://input' );
		$signature = isset( $_SERVER['HTTP_X_MAXFI_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_MAXFI_SIGNATURE'] ) ) : '';
		$creds     = Maxfi_Plugin::credentials();

		if ( ! self::verify_signature( $raw, $signature, $creds['webhook_secret'] ) ) {
			Maxfi_Plugin::update_state(
				array(
					'webhook_ok'             => false,
					'last_webhook_failed_at' => gmdate( 'c' ),
				)
			);
			Maxfi_Gateway::log( 'Webhook rejected: invalid or missing signature', 'warning' );
			self::respond( 401, 'invalid_signature' );
		}

		$event = json_decode( $raw, true );
		if ( ! is_array( $event ) ) {
			self::respond( 400, 'invalid_payload' );
		}
		$event_id   = isset( $event['id'] ) ? Maxfi_Orders::clean_id( $event['id'] ) : '';
		$event_type = isset( $event['type'] ) && is_string( $event['type'] ) ? sanitize_key( str_replace( '.', '_', $event['type'] ) ) : '';
		if ( '' === $event_id || '' === $event_type ) {
			self::respond( 400, 'invalid_payload' );
		}

		Maxfi_Plugin::update_state(
			array(
				'webhook_ok'      => true,
				'last_webhook_at' => gmdate( 'c' ),
			)
		);

		$dedupe_key = 'maxfi_evt_' . md5( $event_id );
		if ( get_transient( $dedupe_key ) ) {
			self::respond( 200, 'duplicate' );
		}

		$result = self::process_event( $event );
		set_transient( $dedupe_key, $result, self::EVENT_TTL );
		Maxfi_Gateway::log( 'Webhook ' . $event_type . ' ' . $event_id . ': ' . $result );
		self::respond( 200, $result );
	}

	/**
	 * Applies a verified event to its order.
	 *
	 * @param array $event Event envelope {id, type, livemode, created_at, data}.
	 * @return string
	 */
	public static function process_event( array $event ) {
		$type = isset( $event['type'] ) && is_string( $event['type'] ) ? sanitize_text_field( $event['type'] ) : '';
		$data = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();
		$map  = array(
			'payment.succeeded' => 'succeeded',
			'payment.failed'    => 'failed',
			'payment.expired'   => 'expired',
			'payment.refunded'  => 'refunded',
		);
		if ( ! isset( $map[ $type ] ) ) {
			return 'ignored_type';
		}

		$session_id = '';
		foreach ( array( 'session_id', 'payment_id' ) as $field ) {
			$candidate = isset( $data[ $field ] ) ? Maxfi_Orders::clean_id( $data[ $field ] ) : '';
			if ( 0 === strpos( $candidate, 'cs_' ) ) {
				$session_id = $candidate;
				break;
			}
		}
		$order = Maxfi_Orders::find_by_session( $session_id );
		if ( ! $order ) {
			return 'order_not_found';
		}
		if ( isset( $event['livemode'] ) && ! isset( $data['livemode'] ) ) {
			$data['livemode'] = (bool) $event['livemode'];
		}
		return Maxfi_Orders::apply_status( $order, $map[ $type ], $data, 'webhook' );
	}

	/**
	 * Creates a widget session for an order (called by maxfi.js on the order-pay page).
	 *
	 * The order key from the order-pay URL proves that the visitor owns the order.
	 */
	public static function widget_session() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the order key authorises the request, like the order-pay page itself.
		$order_id  = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$order_key = isset( $_GET['order_key'] ) ? sanitize_text_field( wp_unslash( $_GET['order_key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$order = $order_id ? wc_get_order( $order_id ) : null;

		if ( ! $order || ! hash_equals( $order->get_order_key(), $order_key ) || Maxfi_Plugin::GATEWAY_ID !== $order->get_payment_method() ) {
			wp_send_json( array( 'error' => 'order_not_found' ), 404 );
		}
		if ( $order->is_paid() || ! $order->needs_payment() ) {
			wp_send_json( array( 'error' => 'order_not_payable' ), 409 );
		}
		$gateway = new Maxfi_Gateway();
		try {
			$session = $gateway->create_session( $order, 'widget' );
		} catch ( Maxfi_Api_Error $e ) {
			Maxfi_Gateway::log( 'Widget session failed: ' . $e->error_code . ' ' . $e->getMessage() . ' request_id=' . $e->request_id, 'error' );
			wp_send_json( array( 'error' => Maxfi_Gateway::customer_error( $e ) ), 502 );
		}
		wp_send_json( array( 'session_id' => $session['id'] ) );
	}

	/**
	 * Sends a JSON response and stops.
	 *
	 * @param int    $status HTTP status.
	 * @param string $result Result.
	 */
	private static function respond( $status, $result ) {
		status_header( $status );
		nocache_headers();
		wp_send_json( array( 'result' => $result ), $status );
	}
}
