<?php
/**
 * Small HTTP client for the MAXFI public API.
 *
 * Built on wp_remote_request() so it follows the site's proxy and TLS settings.
 * TLS certificates are always verified.
 *
 * @package MaxfiPayments
 */

defined( 'ABSPATH' ) || exit;

/**
 * MAXFI API client.
 */
class Maxfi_Api {

	const DEFAULT_GATEWAY_URL = 'https://maxfi-api.exezine.az';

	/**
	 * Base URL without a trailing slash.
	 *
	 * @var string
	 */
	private $base_url;

	/**
	 * Secret key (rk_/sk_), empty for unauthenticated calls.
	 *
	 * @var string
	 */
	private $secret_key;

	/**
	 * Constructor.
	 *
	 * @param string $secret_key Secret key or empty string.
	 * @param string $base_url   Gateway URL.
	 */
	public function __construct( $secret_key = '', $base_url = '' ) {
		$this->secret_key = (string) $secret_key;
		$this->base_url   = self::normalize_base_url( $base_url );
	}

	/**
	 * Returns a safe base URL: https only (http only for localhost), no trailing slash.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function normalize_base_url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			$url = self::DEFAULT_GATEWAY_URL;
		}
		$url    = untrailingslashit( $url );
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! $host ) {
			return self::DEFAULT_GATEWAY_URL;
		}
		if ( 'https' === $scheme ) {
			return $url;
		}
		if ( 'http' === $scheme && in_array( $host, array( 'localhost', '127.0.0.1', 'host.docker.internal' ), true ) ) {
			return $url;
		}
		return self::DEFAULT_GATEWAY_URL;
	}

	/**
	 * Base URL.
	 *
	 * @return string
	 */
	public function get_base_url() {
		return $this->base_url;
	}

	/**
	 * GET request.
	 *
	 * @param string $path  Path starting with a slash.
	 * @param array  $query Query parameters.
	 * @return array Decoded JSON.
	 * @throws Maxfi_Api_Error On error.
	 */
	public function get( $path, array $query = array() ) {
		if ( $query ) {
			$path = add_query_arg( array_map( 'rawurlencode', $query ), $path );
		}
		return $this->request( 'GET', $path, null, array() );
	}

	/**
	 * POST request.
	 *
	 * @param string      $path            Path starting with a slash.
	 * @param array       $body            JSON body.
	 * @param string|null $idempotency_key Idempotency-Key header or null.
	 * @return array Decoded JSON.
	 * @throws Maxfi_Api_Error On error.
	 */
	public function post( $path, array $body, $idempotency_key = null ) {
		$headers = array();
		if ( null !== $idempotency_key && '' !== $idempotency_key ) {
			$headers['Idempotency-Key'] = substr( (string) $idempotency_key, 0, 128 );
		}
		return $this->request( 'POST', $path, $body, $headers );
	}

	/**
	 * Sends a request.
	 *
	 * A GET that did not reach the server is retried once. A POST is retried once only
	 * with an Idempotency-Key (the server then returns the first result instead of
	 * performing the operation twice).
	 *
	 * @param string     $method  HTTP method.
	 * @param string     $path    Path.
	 * @param array|null $body    Body.
	 * @param array      $headers Extra headers.
	 * @return array
	 * @throws Maxfi_Api_Error On error.
	 */
	private function request( $method, $path, $body, array $headers ) {
		$headers = array_merge(
			array(
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
				'User-Agent'   => self::user_agent(),
			),
			$headers
		);
		if ( '' !== $this->secret_key ) {
			$headers['X-API-Key'] = $this->secret_key;
		}

		$args = array(
			'method'      => $method,
			'headers'     => $headers,
			'timeout'     => 30,
			'redirection' => 0,
			'sslverify'   => true,
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( (object) $body );
		}

		$can_retry = 'GET' === $method || isset( $headers['Idempotency-Key'] );
		$attempts  = $can_retry ? 2 : 1;
		$last      = null;

		for ( $i = 0; $i < $attempts; $i++ ) {
			$response = wp_remote_request( $this->base_url . $path, $args );
			if ( is_wp_error( $response ) ) {
				$last = new Maxfi_Api_Error( $response->get_error_message(), 'TRANSPORT_ERROR', 0 );
				continue;
			}
			$status  = (int) wp_remote_retrieve_response_code( $response );
			$raw     = (string) wp_remote_retrieve_body( $response );
			$decoded = json_decode( $raw, true );
			if ( ! is_array( $decoded ) ) {
				$decoded = array();
			}
			if ( $status >= 200 && $status < 300 ) {
				return $decoded;
			}
			$error = isset( $decoded['error'] ) && is_array( $decoded['error'] ) ? $decoded['error'] : array();
			$code  = isset( $error['code'] ) ? (string) $error['code'] : 'HTTP_' . $status;
			$msg   = isset( $error['message'] ) ? (string) $error['message'] : sprintf( 'MAXFI API returned HTTP %d', $status );
			$rid   = isset( $error['request_id'] ) ? (string) $error['request_id'] : (string) wp_remote_retrieve_header( $response, 'x-request-id' );
			$last  = new Maxfi_Api_Error( $msg, $code, $status, $rid );
			// Gateway busy: a retry is safe for GET and for idempotent POST.
			if ( in_array( $status, array( 502, 503, 504 ), true ) || 'IDEMPOTENCY_IN_PROGRESS' === $code ) {
				continue;
			}
			throw $last;
		}
		throw $last;
	}

	/**
	 * User agent with plugin, WooCommerce and PHP versions.
	 *
	 * @return string
	 */
	public static function user_agent() {
		$wc = defined( 'WC_VERSION' ) ? WC_VERSION : 'unknown';
		return sprintf( 'maxfi-woocommerce/%s WooCommerce/%s PHP/%s', MAXFI_PAYMENTS_VERSION, $wc, PHP_VERSION );
	}
}
