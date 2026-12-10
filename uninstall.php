<?php
/**
 * Removes the plugin options on uninstall. Orders and their notes stay untouched.
 *
 * @package MaxfiPayments
 */

defined( 'ABSPATH' ) || exit;
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'maxfi_payments_credentials' );
delete_option( 'maxfi_payments_connect_request' );
delete_option( 'maxfi_payments_state' );
delete_option( 'maxfi_payments_version' );
delete_option( 'woocommerce_maxfi_settings' );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'maxfi_payments_reconcile', array(), 'maxfi-payments' );
	as_unschedule_all_actions( 'maxfi_payments_heartbeat', array(), 'maxfi-payments' );
}
