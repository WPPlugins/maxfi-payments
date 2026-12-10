<?php
/**
 * Plugin bootstrap and shared helpers.
 *
 * @package MaxfiPayments
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plugin bootstrap.
 */
class Maxfi_Plugin {

	const GATEWAY_ID        = 'maxfi';
	const OPTION_CREDS      = 'maxfi_payments_credentials';
	const OPTION_CONNECT    = 'maxfi_payments_connect_request';
	const OPTION_STATE      = 'maxfi_payments_state';
	const OPTION_VERSION    = 'maxfi_payments_version';
	const AS_GROUP          = 'maxfi-payments';
	const HOOK_RECONCILE    = 'maxfi_payments_reconcile';
	const HOOK_HEARTBEAT    = 'maxfi_payments_heartbeat';
	const META_SESSION      = '_maxfi_session_id';
	const META_SESSION_URL  = '_maxfi_checkout_url';
	const META_SESSION_EXP  = '_maxfi_session_expires_at';
	const META_SESSION_SUM  = '_maxfi_session_amount';
	const META_ATTEMPT      = '_maxfi_attempt';
	const META_PAYMENT_ID   = '_maxfi_payment_id';
	const META_LIVEMODE     = '_maxfi_livemode';
	const META_REFUND_DONE  = '_maxfi_refund_id';
	const META_REFUNDED_SUM = '_maxfi_refunded_minor';

	/**
	 * Initialises the plugin once WooCommerce is loaded.
	 */
	public static function init() {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'notice_woocommerce_missing' ) );
			return;
		}

		require_once MAXFI_PAYMENTS_DIR . 'includes/class-maxfi-api-error.php';
		require_once MAXFI_PAYMENTS_DIR . 'includes/class-maxfi-api.php';
		require_once MAXFI_PAYMENTS_DIR . 'includes/class-maxfi-orders.php';
		require_once MAXFI_PAYMENTS_DIR . 'includes/class-maxfi-gateway.php';
		require_once MAXFI_PAYMENTS_DIR . 'includes/class-maxfi-webhook.php';
		require_once MAXFI_PAYMENTS_DIR . 'includes/class-maxfi-connect.php';
		require_once MAXFI_PAYMENTS_DIR . 'includes/class-maxfi-scheduler.php';

		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'register_gateway' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( MAXFI_PAYMENTS_FILE ), array( __CLASS__, 'action_links' ) );

		Maxfi_Webhook::init();
		Maxfi_Connect::init();
		Maxfi_Scheduler::init();

		if ( get_option( self::OPTION_VERSION ) !== MAXFI_PAYMENTS_VERSION ) {
			update_option( self::OPTION_VERSION, MAXFI_PAYMENTS_VERSION, false );
			// The Action Scheduler data store is ready only from action_scheduler_init.
			add_action( 'action_scheduler_init', array( 'Maxfi_Scheduler', 'schedule_heartbeat_soon' ), 20 );
		}
	}

	/**
	 * Activation: schedules background jobs.
	 */
	public static function activate() {
		update_option( self::OPTION_VERSION, '', false );
	}

	/**
	 * Deactivation: removes background jobs.
	 */
	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_RECONCILE, array(), self::AS_GROUP );
			as_unschedule_all_actions( self::HOOK_HEARTBEAT, array(), self::AS_GROUP );
		}
	}

	/**
	 * Adds the gateway to WooCommerce.
	 *
	 * @param array $gateways Gateways.
	 * @return array
	 */
	public static function register_gateway( $gateways ) {
		$gateways[] = 'Maxfi_Gateway';
		return $gateways;
	}

	/**
	 * Registers the block checkout integration.
	 */
	public static function register_blocks() {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}
		require_once MAXFI_PAYMENTS_DIR . 'includes/class-maxfi-blocks.php';
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ) {
				$registry->register( new Maxfi_Blocks() );
			}
		);
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( self::settings_url() ),
				esc_html__( 'Settings', 'maxfi-payments' )
			)
		);
		return $links;
	}

	/**
	 * Notice when WooCommerce is not active.
	 */
	public static function notice_woocommerce_missing() {
		if ( ! self::is_notice_screen( array( 'plugins' ) ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'MAXFI Payments requires WooCommerce to be installed and active.', 'maxfi-payments' ) . '</p></div>';
	}

	/**
	 * Whether the current admin screen may show a MAXFI notice. Notices stay on the plugins
	 * screen and the WooCommerce payment and order screens only.
	 *
	 * @param string[] $screens Screen ids; defaults to the plugins and WooCommerce screens.
	 * @return bool
	 */
	public static function is_notice_screen( array $screens = array() ) {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		if ( ! $screen ) {
			return false;
		}
		if ( ! $screens ) {
			$screens = array( 'plugins', 'woocommerce_page_wc-settings', 'woocommerce_page_wc-orders', 'edit-shop_order' );
		}
		return in_array( $screen->id, $screens, true );
	}

	/**
	 * URL of the gateway settings page.
	 *
	 * @return string
	 */
	public static function settings_url() {
		return admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . self::GATEWAY_ID );
	}

	/**
	 * Gateway settings (WooCommerce option).
	 *
	 * @return array
	 */
	public static function settings() {
		$settings = get_option( 'woocommerce_' . self::GATEWAY_ID . '_settings', array() );
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Single setting value.
	 *
	 * @param string $key     Key.
	 * @param mixed  $fallback Default.
	 * @return mixed
	 */
	public static function setting( $key, $fallback = '' ) {
		$settings = self::settings();
		return isset( $settings[ $key ] ) && '' !== $settings[ $key ] ? $settings[ $key ] : $fallback;
	}

	/**
	 * Keys received through "Connect website" (empty array when not connected).
	 *
	 * @return array
	 */
	public static function connected_credentials() {
		$creds = get_option( self::OPTION_CREDS, array() );
		return is_array( $creds ) && ! empty( $creds['site_id'] ) ? $creds : array();
	}

	/**
	 * Effective credentials: from "Connect website", otherwise entered by hand.
	 *
	 * @return array{source:string,mode:string,secret_key:string,publishable_key:string,webhook_secret:string,gateway_url:string,live_enabled:bool,allowed_currencies:array,site_id:string}
	 */
	public static function credentials() {
		$connected = self::connected_credentials();
		$want_live = 'live' === self::setting( 'mode', 'test' );

		if ( $connected ) {
			$live_ok = ! empty( $connected['live_enabled'] ) && ! empty( $connected['keys']['live'] );
			$mode    = ( $want_live && $live_ok ) ? 'live' : 'test';
			return array(
				'source'             => 'connect',
				'mode'               => $mode,
				'secret_key'         => isset( $connected['keys'][ $mode ] ) ? (string) $connected['keys'][ $mode ] : '',
				'publishable_key'    => isset( $connected['publishable_keys'][ $mode ] ) ? (string) $connected['publishable_keys'][ $mode ] : '',
				'webhook_secret'     => isset( $connected['webhook_secret'] ) ? (string) $connected['webhook_secret'] : '',
				'gateway_url'        => Maxfi_Api::normalize_base_url( isset( $connected['gateway_url'] ) ? $connected['gateway_url'] : '' ),
				'live_enabled'       => $live_ok,
				'allowed_currencies' => isset( $connected['allowed_currencies'] ) && is_array( $connected['allowed_currencies'] ) ? $connected['allowed_currencies'] : array(),
				'site_id'            => (string) $connected['site_id'],
			);
		}

		$live_key = trim( (string) self::setting( 'live_secret_key' ) );
		$mode     = ( $want_live && '' !== $live_key ) ? 'live' : 'test';
		$secret   = 'live' === $mode ? $live_key : trim( (string) self::setting( 'test_secret_key' ) );
		return array(
			'source'             => '' === $secret ? 'none' : 'manual',
			'mode'               => self::key_mode( $secret, $mode ),
			'secret_key'         => $secret,
			'publishable_key'    => trim( (string) self::setting( 'live' === $mode ? 'live_publishable_key' : 'test_publishable_key' ) ),
			'webhook_secret'     => trim( (string) self::setting( 'webhook_secret' ) ),
			'gateway_url'        => Maxfi_Api::normalize_base_url( (string) apply_filters( 'maxfi_payments_gateway_url', Maxfi_Api::DEFAULT_GATEWAY_URL ) ),
			'live_enabled'       => '' !== $live_key,
			'allowed_currencies' => array(),
			'site_id'            => '',
		);
	}

	/**
	 * Mode by key prefix: the key decides, not the setting.
	 *
	 * @param string $key      Secret key.
	 * @param string $fallback Mode when the key is empty.
	 * @return string test|live
	 */
	public static function key_mode( $key, $fallback = 'test' ) {
		if ( preg_match( '/^(sk|rk)_live_/', (string) $key ) ) {
			return 'live';
		}
		if ( preg_match( '/^(sk|rk)_test_/', (string) $key ) ) {
			return 'test';
		}
		return $fallback;
	}

	/**
	 * Whether payments run in test mode.
	 *
	 * @return bool
	 */
	public static function is_test_mode() {
		$creds = self::credentials();
		return 'live' !== $creds['mode'];
	}

	/**
	 * API client with the effective key.
	 *
	 * @return Maxfi_Api
	 */
	public static function api() {
		$creds = self::credentials();
		return new Maxfi_Api( $creds['secret_key'], $creds['gateway_url'] );
	}

	/**
	 * Runtime state (last webhook, heartbeat results).
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::OPTION_STATE, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Updates runtime state.
	 *
	 * @param array $values Values to merge.
	 */
	public static function update_state( array $values ) {
		update_option( self::OPTION_STATE, array_merge( self::state(), $values ), false );
	}

	/**
	 * Number of minor units in a currency (ISO 4217 exponent).
	 *
	 * @param string $currency Currency.
	 * @return int
	 */
	public static function currency_exponent( $currency ) {
		$currency = strtoupper( (string) $currency );
		$zero     = array( 'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' );
		$three    = array( 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' );
		if ( in_array( $currency, $zero, true ) ) {
			return 0;
		}
		if ( in_array( $currency, $three, true ) ) {
			return 3;
		}
		return 2;
	}

	/**
	 * Amount in minor units (integer), as the MAXFI API expects.
	 *
	 * @param float|string $amount   Amount in major units.
	 * @param string       $currency Currency.
	 * @return int
	 */
	public static function to_minor( $amount, $currency ) {
		$exp = self::currency_exponent( $currency );
		return (int) round( (float) $amount * pow( 10, $exp ) );
	}

	/**
	 * Amount in major units from minor units.
	 *
	 * @param int    $minor    Minor units.
	 * @param string $currency Currency.
	 * @return float
	 */
	public static function from_minor( $minor, $currency ) {
		$exp = self::currency_exponent( $currency );
		return round( (int) $minor / pow( 10, $exp ), $exp );
	}

	/**
	 * Payment page language from the site language: az, ru or en.
	 *
	 * @return string
	 */
	public static function language() {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$lang   = strtolower( substr( (string) $locale, 0, 2 ) );
		return in_array( $lang, array( 'az', 'ru', 'en' ), true ) ? $lang : 'en';
	}

	/**
	 * Site URL used for "Connect website" and the webhook (must be https).
	 *
	 * @return string
	 */
	public static function site_url() {
		return home_url( '/' );
	}

	/**
	 * Webhook URL on this site.
	 *
	 * @return string
	 */
	public static function webhook_url() {
		return add_query_arg( 'wc-api', self::GATEWAY_ID, home_url( '/' ) );
	}

	/**
	 * WordPress and WooCommerce versions, no longer than 40 characters.
	 *
	 * @return string
	 */
	public static function cms_version() {
		$wc = defined( 'WC_VERSION' ) ? WC_VERSION : '?';
		return substr( 'WordPress ' . get_bloginfo( 'version' ) . ' / WooCommerce ' . $wc, 0, 40 );
	}
}
