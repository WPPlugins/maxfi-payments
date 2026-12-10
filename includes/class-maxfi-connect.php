<?php
/**
 * "Connect website": OAuth 2.0 style connection with PKCE (RFC 7636).
 *
 * The module asks MAXFI for a connection, the merchant approves it in the MAXFI
 * merchant portal, and the module receives its keys once. The code_verifier never
 * leaves this server except in the claim request.
 *
 * @package MaxfiPayments
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connect flow.
 */
class Maxfi_Connect {

	/**
	 * Registers hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_maxfi_connect_start', array( __CLASS__, 'ajax_start' ) );
		add_action( 'wp_ajax_maxfi_connect_poll', array( __CLASS__, 'ajax_poll' ) );
		add_action( 'wp_ajax_maxfi_disconnect', array( __CLASS__, 'ajax_disconnect' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
	}

	/**
	 * Base64url encoding without padding.
	 *
	 * @param string $bytes Bytes.
	 * @return string
	 */
	public static function base64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE encoding (RFC 7636).
	}

	/**
	 * New PKCE pair.
	 *
	 * @return array{verifier:string,challenge:string}
	 */
	public static function pkce_pair() {
		$verifier = self::base64url( random_bytes( 48 ) );
		return array(
			'verifier'  => $verifier,
			'challenge' => self::base64url( hash( 'sha256', $verifier, true ) ),
		);
	}

	/**
	 * Common checks for AJAX actions.
	 */
	private static function guard() {
		check_ajax_referer( 'maxfi_connect', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to change payment settings.', 'maxfi-payments' ) ), 403 );
		}
	}

	/**
	 * Starts a connection request.
	 */
	public static function ajax_start() {
		self::guard();

		$site_url = Maxfi_Plugin::site_url();
		if ( 'https' !== wp_parse_url( $site_url, PHP_URL_SCHEME ) ) {
			wp_send_json_error( array( 'message' => __( 'Your website must open over https to connect to MAXFI. Set up an SSL certificate and change the site address to https.', 'maxfi-payments' ) ), 400 );
		}

		$pkce = self::pkce_pair();
		$body = array(
			'platform'              => 'woocommerce',
			'site_url'              => $site_url,
			'webhook_url'           => Maxfi_Plugin::webhook_url(),
			'code_challenge'        => $pkce['challenge'],
			'code_challenge_method' => 'S256',
			'site_name'             => substr( wp_strip_all_tags( get_bloginfo( 'name' ) ), 0, 120 ),
			'plugin_version'        => MAXFI_PAYMENTS_VERSION,
			'cms_version'           => Maxfi_Plugin::cms_version(),
			'language'              => Maxfi_Plugin::language(),
		);
		if ( '' === $body['site_name'] ) {
			unset( $body['site_name'] );
		}

		try {
			$api      = new Maxfi_Api( '', (string) apply_filters( 'maxfi_payments_gateway_url', Maxfi_Api::DEFAULT_GATEWAY_URL ) );
			$response = $api->post( '/v2/connect/requests', $body );
		} catch ( Maxfi_Api_Error $e ) {
			wp_send_json_error( array( 'message' => self::error_text( $e ) ), 400 );
		}
		$data = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();
		if ( empty( $data['id'] ) || empty( $data['approve_url'] ) ) {
			wp_send_json_error( array( 'message' => __( 'MAXFI returned an unexpected answer. Try again later.', 'maxfi-payments' ) ), 502 );
		}

		update_option(
			Maxfi_Plugin::OPTION_CONNECT,
			array(
				'id'          => sanitize_text_field( (string) $data['id'] ),
				'verifier'    => $pkce['verifier'],
				'expires_at'  => isset( $data['expires_at'] ) ? sanitize_text_field( (string) $data['expires_at'] ) : '',
				'gateway_url' => $api->get_base_url(),
			),
			false
		);

		wp_send_json_success(
			array(
				'approve_url'   => esc_url_raw( (string) $data['approve_url'] ),
				'poll_interval' => isset( $data['poll_interval_seconds'] ) ? max( 2, (int) $data['poll_interval_seconds'] ) : 3,
			)
		);
	}

	/**
	 * Polls the request; claims the keys once it is approved.
	 */
	public static function ajax_poll() {
		self::guard();
		$pending = get_option( Maxfi_Plugin::OPTION_CONNECT, array() );
		if ( ! is_array( $pending ) || empty( $pending['id'] ) ) {
			wp_send_json_error(
				array(
					'status'  => 'none',
					'message' => __( 'There is no connection request in progress.', 'maxfi-payments' ),
				)
			);
		}
		$api = new Maxfi_Api( '', $pending['gateway_url'] );
		$id  = rawurlencode( $pending['id'] );

		try {
			$response = $api->get( '/v2/connect/requests/' . $id );
		} catch ( Maxfi_Api_Error $e ) {
			if ( $e->is_transport_error() || $e->http_status >= 500 ) {
				wp_send_json_success( array( 'status' => 'pending' ) );
			}
			delete_option( Maxfi_Plugin::OPTION_CONNECT );
			wp_send_json_error(
				array(
					'status'  => 'error',
					'message' => self::error_text( $e ),
				)
			);
		}
		$status = isset( $response['data']['status'] ) ? (string) $response['data']['status'] : 'pending';

		if ( 'pending' === $status ) {
			wp_send_json_success( array( 'status' => 'pending' ) );
		}
		if ( 'approved' !== $status ) {
			delete_option( Maxfi_Plugin::OPTION_CONNECT );
			$messages = array(
				'rejected' => __( 'The connection was rejected in the MAXFI merchant portal.', 'maxfi-payments' ),
				'expired'  => __( 'The connection request expired. Start again.', 'maxfi-payments' ),
				'claimed'  => __( 'Keys for this request were already issued. Start a new connection.', 'maxfi-payments' ),
			);
			wp_send_json_error(
				array(
					'status'  => $status,
					'message' => isset( $messages[ $status ] ) ? $messages[ $status ] : __( 'The connection could not be completed.', 'maxfi-payments' ),
				)
			);
		}

		try {
			$claim = $api->post( '/v2/connect/requests/' . $id . '/claim', array( 'code_verifier' => $pending['verifier'] ) );
		} catch ( Maxfi_Api_Error $e ) {
			if ( 'CONNECT_TEMPORARILY_UNAVAILABLE' === $e->error_code || $e->is_transport_error() || $e->http_status >= 500 ) {
				wp_send_json_success( array( 'status' => 'pending' ) );
			}
			delete_option( Maxfi_Plugin::OPTION_CONNECT );
			wp_send_json_error(
				array(
					'status'  => 'error',
					'message' => self::error_text( $e ),
				)
			);
		}

		$saved = self::save_claim( isset( $claim['data'] ) && is_array( $claim['data'] ) ? $claim['data'] : array() );
		delete_option( Maxfi_Plugin::OPTION_CONNECT );
		if ( ! $saved ) {
			wp_send_json_error(
				array(
					'status'  => 'error',
					'message' => __( 'MAXFI returned incomplete keys. Disconnect the website in the MAXFI merchant portal and connect again.', 'maxfi-payments' ),
				)
			);
		}
		Maxfi_Scheduler::schedule_heartbeat_soon();
		wp_send_json_success( array( 'status' => 'connected' ) );
	}

	/**
	 * Saves keys from the claim response.
	 *
	 * @param array $data Claim data.
	 * @return bool
	 */
	public static function save_claim( array $data ) {
		$test = isset( $data['keys']['test']['secret_key'] ) ? (string) $data['keys']['test']['secret_key'] : '';
		$live = isset( $data['keys']['live']['secret_key'] ) ? (string) $data['keys']['live']['secret_key'] : '';
		if ( empty( $data['site_id'] ) || ! preg_match( '/^(sk|rk)_test_/', $test ) || empty( $data['webhook']['secret'] ) ) {
			return false;
		}
		$pub     = isset( $data['publishable_keys'] ) && is_array( $data['publishable_keys'] ) ? $data['publishable_keys'] : array();
		$allowed = array();
		if ( isset( $data['allowed_currencies'] ) && is_array( $data['allowed_currencies'] ) ) {
			foreach ( $data['allowed_currencies'] as $currency ) {
				$allowed[] = strtoupper( sanitize_text_field( (string) $currency ) );
			}
		}
		update_option(
			Maxfi_Plugin::OPTION_CREDS,
			array(
				'site_id'            => sanitize_text_field( (string) $data['site_id'] ),
				'channel_id'         => isset( $data['channel_id'] ) ? sanitize_text_field( (string) $data['channel_id'] ) : '',
				'gateway_url'        => isset( $data['gateway_url'] ) ? esc_url_raw( (string) $data['gateway_url'] ) : '',
				'live_enabled'       => ! empty( $data['live_enabled'] ),
				'keys'               => array(
					'test' => $test,
					'live' => preg_match( '/^(sk|rk)_live_/', $live ) ? $live : '',
				),
				'publishable_keys'   => array(
					'test' => isset( $pub['test'] ) && 0 === strpos( (string) $pub['test'], 'pk_' ) ? (string) $pub['test'] : '',
					'live' => isset( $pub['live'] ) && 0 === strpos( (string) $pub['live'], 'pk_' ) ? (string) $pub['live'] : '',
				),
				'webhook_secret'     => (string) $data['webhook']['secret'],
				'default_currency'   => isset( $data['default_currency'] ) ? strtoupper( sanitize_text_field( (string) $data['default_currency'] ) ) : '',
				'allowed_currencies' => $allowed,
				'connected_at'       => gmdate( 'c' ),
			),
			false
		);
		Maxfi_Plugin::update_state( array( 'site_disconnected' => false ) );
		return true;
	}

	/**
	 * Disconnects the site: forgets every key (connected and entered by hand) and turns the
	 * payment method off, so no payment can be taken until the store connects again.
	 */
	public static function ajax_disconnect() {
		self::guard();
		self::forget_all_keys();
		wp_send_json_success( array( 'status' => 'disconnected' ) );
	}

	/**
	 * Removes all keys and disables the payment method.
	 */
	public static function forget_all_keys() {
		$settings = Maxfi_Plugin::settings();
		foreach ( array( 'test_secret_key', 'test_publishable_key', 'live_secret_key', 'live_publishable_key', 'webhook_secret' ) as $key ) {
			$settings[ $key ] = '';
		}
		$settings['enabled'] = 'no';
		update_option( 'woocommerce_' . Maxfi_Plugin::GATEWAY_ID . '_settings', $settings );
		delete_option( Maxfi_Plugin::OPTION_CREDS );
		delete_option( Maxfi_Plugin::OPTION_CONNECT );
		Maxfi_Plugin::update_state( array( 'site_disconnected' => false ) );
	}

	/**
	 * Text for an API error shown to the store administrator.
	 *
	 * @param Maxfi_Api_Error $e Error.
	 * @return string
	 */
	private static function error_text( Maxfi_Api_Error $e ) {
		$known = array(
			'INVALID_SITE_URL'          => __( 'MAXFI does not accept the site address. It must be a public https address.', 'maxfi-payments' ),
			'INVALID_WEBHOOK_URL'       => __( 'MAXFI cannot reach the webhook address of this site. The site must be public and open over https.', 'maxfi-payments' ),
			'WEBHOOK_HOST_MISMATCH'     => __( 'The webhook address is on a different host than the site address.', 'maxfi-payments' ),
			'TOO_MANY_CONNECT_REQUESTS' => __( 'Too many connection attempts. Try again in an hour.', 'maxfi-payments' ),
			'CONNECT_REJECTED'          => __( 'The connection was rejected in the MAXFI merchant portal.', 'maxfi-payments' ),
			'CONNECT_EXPIRED'           => __( 'The connection request expired. Start again.', 'maxfi-payments' ),
			'CONNECT_CLAIMED'           => __( 'Keys for this request were already issued. Start a new connection.', 'maxfi-payments' ),
			'INVALID_CODE_VERIFIER'     => __( 'The connection could not be confirmed. Start again.', 'maxfi-payments' ),
		);
		if ( isset( $known[ $e->error_code ] ) ) {
			return $known[ $e->error_code ];
		}
		if ( $e->is_transport_error() ) {
			return __( 'MAXFI could not be reached from this server. Check that outgoing https connections are allowed.', 'maxfi-payments' );
		}
		/* translators: 1: error message, 2: request id */
		return sprintf( __( 'MAXFI error: %1$s (request %2$s)', 'maxfi-payments' ), $e->getMessage(), $e->request_id );
	}

	/**
	 * Loads the settings script on the gateway settings page only.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue( $hook ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the current admin page.
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		if ( 'woocommerce_page_wc-settings' !== $hook || Maxfi_Plugin::GATEWAY_ID !== $section ) {
			return;
		}
		wp_enqueue_script( 'maxfi-admin', MAXFI_PAYMENTS_URL . 'assets/js/admin.js', array(), MAXFI_PAYMENTS_VERSION, true );
		wp_localize_script(
			'maxfi-admin',
			'maxfiAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'maxfi_connect' ),
				'i18n'    => array(
					'waiting'      => __( 'Waiting for approval in the MAXFI merchant portal… Keep this page open.', 'maxfi-payments' ),
					'openAgain'    => __( 'Open the approval page again', 'maxfi-payments' ),
					'connected'    => __( 'Connected. Reloading…', 'maxfi-payments' ),
					'confirmLeave' => __( 'Disconnect this website from MAXFI? All MAXFI keys are removed from this site and the payment method is turned off until you connect again. Also disconnect the website in the MAXFI merchant portal (Integrations → Connected websites) so its keys stop working.', 'maxfi-payments' ),
					'genericError' => __( 'Something went wrong. Try again.', 'maxfi-payments' ),
					'popupBlocked' => __( 'The browser blocked the new tab. Use the link below.', 'maxfi-payments' ),
					'pollTimedOut' => __( 'No answer for 30 minutes. Start the connection again.', 'maxfi-payments' ),
				),
			)
		);
	}

	/**
	 * Connection block on the settings page.
	 *
	 * @param string $title Row title.
	 */
	public static function render_settings_block( $title ) {
		$connected = Maxfi_Plugin::connected_credentials();
		$creds     = Maxfi_Plugin::credentials();
		$state     = Maxfi_Plugin::state();
		$is_https  = 'https' === wp_parse_url( Maxfi_Plugin::site_url(), PHP_URL_SCHEME );
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $title ); ?></th>
			<td class="forminp" id="maxfi-connection">
				<?php if ( $connected ) : ?>
					<p>
						<strong><?php esc_html_e( 'This website is connected to MAXFI.', 'maxfi-payments' ); ?></strong><br>
						<?php
						/* translators: %s: connection date */
						printf( esc_html__( 'Connected: %s', 'maxfi-payments' ), esc_html( isset( $connected['connected_at'] ) ? $connected['connected_at'] : '' ) );
						?>
						<br>
						<?php
						echo $creds['live_enabled']
							? esc_html__( 'Live payments are enabled for your account.', 'maxfi-payments' )
							: esc_html__( 'Live payments are not enabled for your account yet; the module works in test mode.', 'maxfi-payments' );
						?>
					</p>
					<?php if ( ! empty( $state['site_disconnected'] ) ) : ?>
						<p class="notice notice-error inline" style="padding:8px"><?php esc_html_e( 'MAXFI reports that this website was disconnected in the merchant portal. Disconnect here and connect again.', 'maxfi-payments' ); ?></p>
					<?php endif; ?>
					<p><button type="button" class="button" id="maxfi-disconnect"><?php esc_html_e( 'Disconnect', 'maxfi-payments' ); ?></button></p>
				<?php else : ?>
					<p><?php esc_html_e( 'Connect this website to your MAXFI account: you approve the connection in the MAXFI merchant portal and the keys are saved here automatically.', 'maxfi-payments' ); ?></p>
					<?php if ( ! $is_https ) : ?>
						<p class="notice notice-error inline" style="padding:8px"><?php esc_html_e( 'Your website does not use https. MAXFI connects only websites that open over https.', 'maxfi-payments' ); ?></p>
					<?php endif; ?>
					<p><button type="button" class="button button-primary" id="maxfi-connect" <?php disabled( ! $is_https ); ?>><?php esc_html_e( 'Connect website', 'maxfi-payments' ); ?></button></p>
					<p id="maxfi-connect-status" role="status"></p>
					<p class="description">
						<?php
						if ( 'manual' === $creds['source'] ) {
							esc_html_e( 'Keys entered by hand are in use.', 'maxfi-payments' );
							echo ' ';
						}
						esc_html_e( 'Webhook URL of this website (needed only for keys entered by hand):', 'maxfi-payments' );
						?>
						<br><code><?php echo esc_html( Maxfi_Plugin::webhook_url() ); ?></code>
					</p>
				<?php endif; ?>
				<?php if ( ! empty( $state['last_webhook_at'] ) ) : ?>
					<p class="description">
						<?php
						/* translators: %s: date */
						printf( esc_html__( 'Last MAXFI event received: %s', 'maxfi-payments' ), esc_html( $state['last_webhook_at'] ) );
						?>
					</p>
				<?php endif; ?>
				<?php if ( isset( $state['webhook_ok'] ) && false === $state['webhook_ok'] ) : ?>
					<p class="description" style="color:#b32d2e"><?php esc_html_e( 'The last MAXFI event was rejected: its signature did not match the webhook secret.', 'maxfi-payments' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Notice on the plugins and WooCommerce screens when MAXFI reports the website as disconnected.
	 */
	public static function admin_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! Maxfi_Plugin::is_notice_screen() ) {
			return;
		}
		$state = Maxfi_Plugin::state();
		if ( empty( $state['site_disconnected'] ) || ! Maxfi_Plugin::connected_credentials() ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'MAXFI: this website was disconnected in the MAXFI merchant portal, card payments do not work.', 'maxfi-payments' ),
			esc_url( Maxfi_Plugin::settings_url() ),
			esc_html__( 'Connect again', 'maxfi-payments' )
		);
	}
}
