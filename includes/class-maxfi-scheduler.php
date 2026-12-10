<?php
/**
 * Background jobs (Action Scheduler): reconciliation and heartbeat.
 *
 * @package MaxfiPayments
 */

defined( 'ABSPATH' ) || exit;

/**
 * Scheduler.
 */
class Maxfi_Scheduler {

	const RECONCILE_EVERY = 15 * MINUTE_IN_SECONDS;
	const RECONCILE_AFTER = 15 * MINUTE_IN_SECONDS;
	const RECONCILE_LIMIT = 50;

	/**
	 * Registers hooks.
	 */
	public static function init() {
		add_action( Maxfi_Plugin::HOOK_RECONCILE, array( __CLASS__, 'reconcile' ) );
		add_action( Maxfi_Plugin::HOOK_HEARTBEAT, array( __CLASS__, 'heartbeat' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/**
	 * Schedules recurring jobs if they are missing.
	 */
	public static function ensure_scheduled() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( Maxfi_Plugin::HOOK_RECONCILE, array(), Maxfi_Plugin::AS_GROUP ) ) {
			as_schedule_recurring_action( time() + 60, self::RECONCILE_EVERY, Maxfi_Plugin::HOOK_RECONCILE, array(), Maxfi_Plugin::AS_GROUP );
		}
		if ( ! as_has_scheduled_action( Maxfi_Plugin::HOOK_HEARTBEAT, array(), Maxfi_Plugin::AS_GROUP ) ) {
			as_schedule_recurring_action( time() + 120, DAY_IN_SECONDS, Maxfi_Plugin::HOOK_HEARTBEAT, array(), Maxfi_Plugin::AS_GROUP );
		}
	}

	/**
	 * One heartbeat soon (after an update or a new connection).
	 */
	public static function schedule_heartbeat_soon() {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( Maxfi_Plugin::HOOK_HEARTBEAT, array(), Maxfi_Plugin::AS_GROUP );
		}
	}

	/**
	 * Checks orders that wait for payment longer than 15 minutes without a webhook.
	 *
	 * @return array<int,string> Order id => result.
	 */
	public static function reconcile() {
		$creds = Maxfi_Plugin::credentials();
		if ( '' === $creds['secret_key'] ) {
			return array();
		}
		$orders  = wc_get_orders(
			array(
				'limit'          => self::RECONCILE_LIMIT,
				'type'           => 'shop_order',
				'payment_method' => Maxfi_Plugin::GATEWAY_ID,
				'status'         => array( 'wc-pending' ),
				'date_created'   => ( time() - 3 * DAY_IN_SECONDS ) . '...' . ( time() - self::RECONCILE_AFTER ),
				'orderby'        => 'date',
				'order'          => 'ASC',
			)
		);
		$api     = Maxfi_Plugin::api();
		$results = array();
		foreach ( $orders as $order ) {
			$session_id = (string) $order->get_meta( Maxfi_Plugin::META_SESSION );
			if ( '' === $session_id ) {
				continue;
			}
			try {
				$session = $api->get( '/v2/payments/checkout/' . rawurlencode( $session_id ) );
			} catch ( Maxfi_Api_Error $e ) {
				// 404: the session belongs to the other mode (test/live) or another key.
				$results[ $order->get_id() ] = 'error:' . $e->error_code;
				Maxfi_Gateway::log( 'Reconcile ' . $session_id . ' failed: ' . $e->error_code . ' request_id=' . $e->request_id );
				continue;
			}
			$status                      = isset( $session['status'] ) && is_string( $session['status'] ) ? sanitize_key( $session['status'] ) : '';
			$results[ $order->get_id() ] = Maxfi_Orders::apply_status( $order, $status, $session, 'reconcile' );
		}
		return $results;
	}

	/**
	 * Problems the merchant should see in the MAXFI merchant portal.
	 *
	 * @return string[]
	 */
	public static function problems() {
		$creds    = Maxfi_Plugin::credentials();
		$problems = array();
		$currency = get_woocommerce_currency();
		if ( ! empty( $creds['allowed_currencies'] ) && ! in_array( $currency, $creds['allowed_currencies'], true ) ) {
			$problems[] = sprintf( 'Store currency %s is not enabled for the MAXFI channel of this website', $currency );
		}
		$settings = Maxfi_Plugin::settings();
		if ( isset( $settings['enabled'] ) && 'yes' !== $settings['enabled'] ) {
			$problems[] = 'MAXFI payment method is disabled in WooCommerce';
		}
		if ( 'live' === Maxfi_Plugin::setting( 'mode', 'test' ) && 'live' !== $creds['mode'] ) {
			$problems[] = 'Live mode is selected, but live payments are not available; the module works in test mode';
		}
		if ( 'https' !== wp_parse_url( Maxfi_Plugin::site_url(), PHP_URL_SCHEME ) ) {
			$problems[] = 'Website does not use https';
		}
		if ( 'widget' === Maxfi_Plugin::setting( 'checkout_type', 'redirect' ) && '' === $creds['publishable_key'] ) {
			$problems[] = 'Widget is selected, but there is no publishable key; the payment page is used';
		}
		$state = Maxfi_Plugin::state();
		if ( isset( $state['webhook_ok'] ) && false === $state['webhook_ok'] ) {
			$problems[] = 'The last MAXFI event had an invalid signature';
		}
		return array_slice( $problems, 0, 20 );
	}

	/**
	 * Daily heartbeat for connected websites.
	 *
	 * @return string Result.
	 */
	public static function heartbeat() {
		$creds = Maxfi_Plugin::credentials();
		if ( 'connect' !== $creds['source'] || '' === $creds['secret_key'] ) {
			return 'not_connected';
		}
		$state = Maxfi_Plugin::state();
		$body  = array(
			'plugin_version'  => MAXFI_PAYMENTS_VERSION,
			'cms_version'     => Maxfi_Plugin::cms_version(),
			'runtime_version' => substr( 'PHP ' . PHP_VERSION, 0, 40 ),
			'site_url'        => Maxfi_Plugin::site_url(),
			'problems'        => self::problems(),
		);
		if ( ! empty( $state['last_webhook_at'] ) ) {
			$body['last_webhook_at'] = (string) $state['last_webhook_at'];
		}
		if ( isset( $state['webhook_ok'] ) ) {
			$body['webhook_ok'] = (bool) $state['webhook_ok'];
		}
		try {
			Maxfi_Plugin::api()->post( '/v2/integrations/heartbeat', $body );
		} catch ( Maxfi_Api_Error $e ) {
			if ( 'SITE_NOT_FOUND' === $e->error_code || 404 === $e->http_status || 401 === $e->http_status ) {
				Maxfi_Plugin::update_state( array( 'site_disconnected' => true ) );
				return 'site_disconnected';
			}
			Maxfi_Gateway::log( 'Heartbeat failed: ' . $e->error_code . ' request_id=' . $e->request_id );
			return 'error:' . $e->error_code;
		}
		Maxfi_Plugin::update_state(
			array(
				'site_disconnected' => false,
				'last_heartbeat_at' => gmdate( 'c' ),
			)
		);
		return 'ok';
	}
}
