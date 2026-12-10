<?php
/**
 * MAXFI API error.
 *
 * @package MaxfiPayments
 */

defined( 'ABSPATH' ) || exit;

/**
 * Error returned by the MAXFI API or by the transport.
 */
class Maxfi_Api_Error extends Exception {

	/**
	 * Error code from the API (for example IDEMPOTENCY_KEY_REUSED) or a transport code.
	 *
	 * @var string
	 */
	public $error_code;

	/**
	 * HTTP status, 0 when the request did not reach the server.
	 *
	 * @var int
	 */
	public $http_status;

	/**
	 * Request id from the API, quoted when contacting MAXFI support.
	 *
	 * @var string
	 */
	public $request_id;

	/**
	 * Constructor.
	 *
	 * @param string $message     Message.
	 * @param string $error_code  Error code.
	 * @param int    $http_status HTTP status.
	 * @param string $request_id  Request id.
	 */
	public function __construct( $message, $error_code = '', $http_status = 0, $request_id = '' ) {
		parent::__construct( $message );
		$this->error_code  = (string) $error_code;
		$this->http_status = (int) $http_status;
		$this->request_id  = (string) $request_id;
	}

	/**
	 * Whether the request may not have reached the server (timeout, network).
	 *
	 * @return bool
	 */
	public function is_transport_error() {
		return 0 === $this->http_status;
	}
}
