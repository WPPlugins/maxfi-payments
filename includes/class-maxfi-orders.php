<?php
/**
 * Applies MAXFI payment results to WooCommerce orders.
 *
 * Used by the webhook and by reconciliation, so both paths change orders the same way.
 *
 * @package MaxfiPayments
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order helper.
 */
class Maxfi_Orders {

	/**
	 * Identifier from MAXFI (session, payment, event): letters, digits, "_" and "-", up to 128
	 * characters. Anything else gives an empty string.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function clean_id( $value ) {
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return '';
		}
		$value = sanitize_text_field( (string) $value );
		return preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $value ) ? $value : '';
	}

	/**
	 * Finds the order created for a MAXFI checkout session.
	 *
	 * @param string $session_id Session id (cs_…).
	 * @return WC_Order|null
	 */
	public static function find_by_session( $session_id ) {
		$session_id = self::clean_id( $session_id );
		if ( '' === $session_id || 0 !== strpos( $session_id, 'cs_' ) ) {
			return null;
		}
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'type'       => 'shop_order',
				// meta_key/meta_value work with both order storages; meta_query is ignored by the legacy one.
				'meta_key'   => Maxfi_Plugin::META_SESSION, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one lookup per webhook.
				'meta_value' => $session_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one lookup per webhook.
			)
		);
		if ( empty( $orders ) || $orders[0]->get_meta( Maxfi_Plugin::META_SESSION ) !== $session_id ) {
			return null;
		}
		return $orders[0];
	}

	/**
	 * Applies a session or payment status to an order.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $status MAXFI status: succeeded, failed, expired, refunded, partially_refunded, requires_action, processing, open.
	 * @param array    $data   Event data or session object.
	 * @param string   $source webhook|reconcile.
	 * @return string What happened (for logs and tests).
	 */
	public static function apply_status( WC_Order $order, $status, array $data, $source ) {
		if ( Maxfi_Plugin::GATEWAY_ID !== $order->get_payment_method() ) {
			return 'ignored_other_gateway';
		}
		$via = 'webhook' === $source
			? __( 'MAXFI event', 'maxfi-payments' )
			: __( 'MAXFI status check', 'maxfi-payments' );

		switch ( $status ) {
			case 'succeeded':
				return self::mark_paid( $order, $data, $via );

			case 'failed':
				if ( $order->has_status( array( 'pending', 'on-hold' ) ) && ! $order->is_paid() ) {
					/* translators: %s: source of the update */
					$order->update_status( 'failed', sprintf( __( '%s: payment failed.', 'maxfi-payments' ), $via ) );
					return 'failed';
				}
				return 'noop';

			case 'expired':
				if ( $order->has_status( array( 'pending', 'failed' ) ) && ! $order->is_paid() ) {
					/* translators: %s: source of the update */
					$order->update_status( 'cancelled', sprintf( __( '%s: the payment session expired without payment.', 'maxfi-payments' ), $via ) );
					return 'cancelled';
				}
				return 'noop';

			case 'refunded':
			case 'partially_refunded':
				return self::sync_refund( $order, $data, $via );

			default:
				return 'noop';
		}
	}

	/**
	 * Marks an order as paid after checking the amount and currency.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  Data with amount, currency, payment_id.
	 * @param string   $via   Source label.
	 * @return string
	 */
	private static function mark_paid( WC_Order $order, array $data, $via ) {
		if ( $order->is_paid() ) {
			return 'already_paid';
		}
		$currency = $order->get_currency();
		$expected = Maxfi_Plugin::to_minor( $order->get_total(), $currency );
		$amount   = isset( $data['amount'] ) && is_numeric( $data['amount'] ) ? (int) $data['amount'] : -1;
		$got_cur  = isset( $data['currency'] ) && is_string( $data['currency'] ) && preg_match( '/^[A-Za-z]{3}$/', $data['currency'] ) ? strtoupper( $data['currency'] ) : '';

		if ( $expected !== $amount || strtoupper( $currency ) !== $got_cur ) {
			$order->update_status(
				'on-hold',
				sprintf(
					/* translators: 1: source, 2: paid amount, 3: paid currency, 4: order amount, 5: order currency */
					__( '%1$s: payment succeeded for %2$s %3$s, but the order total is %4$s %5$s. Check the payment in the MAXFI merchant portal before shipping.', 'maxfi-payments' ),
					$via,
					$amount >= 0 ? Maxfi_Plugin::from_minor( $amount, $got_cur ? $got_cur : $currency ) : '?',
					$got_cur ? $got_cur : '?',
					$order->get_total(),
					$currency
				)
			);
			return 'amount_mismatch';
		}

		$payment_id = isset( $data['payment_id'] ) ? self::clean_id( $data['payment_id'] ) : '';
		if ( '' === $payment_id && isset( $data['id'] ) ) {
			$payment_id = self::clean_id( $data['id'] );
		}
		if ( '' !== $payment_id ) {
			$order->update_meta_data( Maxfi_Plugin::META_PAYMENT_ID, $payment_id );
		}
		if ( isset( $data['livemode'] ) ) {
			$order->update_meta_data( Maxfi_Plugin::META_LIVEMODE, $data['livemode'] ? 'yes' : 'no' );
		}
		$card  = '';
		$last4 = isset( $data['card_last4'] ) && is_scalar( $data['card_last4'] ) && preg_match( '/^[0-9]{4}$/', (string) $data['card_last4'] ) ? (string) $data['card_last4'] : '';
		$brand = isset( $data['card_brand'] ) && is_string( $data['card_brand'] ) ? sanitize_key( $data['card_brand'] ) : '';
		if ( '' !== $last4 ) {
			$card = ' ' . sprintf(
				/* translators: 1: card brand, 2: last 4 digits */
				__( 'Card %1$s •••• %2$s.', 'maxfi-payments' ),
				$brand,
				$last4
			);
		}
		$order->save();
		$order->payment_complete( $payment_id );
		/* translators: 1: source, 2: MAXFI payment id */
		$order->add_order_note( sprintf( __( '%1$s: payment succeeded (MAXFI payment %2$s).', 'maxfi-payments' ), $via, $payment_id ) . $card );
		return 'paid';
	}

	/**
	 * Mirrors a refund made in the MAXFI merchant portal into WooCommerce.
	 *
	 * Refunds started from the WooCommerce order screen are counted before the API call,
	 * so their webhook does not create a second WooCommerce refund.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  Event data.
	 * @param string   $via   Source label.
	 * @return string
	 */
	private static function sync_refund( WC_Order $order, array $data, $via ) {
		$refund   = isset( $data['refund'] ) && is_array( $data['refund'] ) ? $data['refund'] : array();
		$currency = $order->get_currency();
		if ( ! isset( $refund['total_refunded'] ) || ! is_numeric( $refund['total_refunded'] ) ) {
			return 'noop';
		}
		$total_minor = (int) $refund['total_refunded'];
		$known_minor = (int) $order->get_meta( Maxfi_Plugin::META_REFUNDED_SUM );
		$diff        = $total_minor - $known_minor;
		if ( $diff <= 0 ) {
			return 'refund_already_recorded';
		}
		$amount = Maxfi_Plugin::from_minor( $diff, $currency );
		if ( $amount > (float) $order->get_remaining_refund_amount() ) {
			$amount = (float) $order->get_remaining_refund_amount();
		}
		if ( $amount <= 0 ) {
			return 'noop';
		}
		$order->update_meta_data( Maxfi_Plugin::META_REFUNDED_SUM, $total_minor );
		$order->save();
		$result = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => $amount,
				/* translators: %s: source */
				'reason'         => sprintf( __( '%s: refund made in the MAXFI merchant portal.', 'maxfi-payments' ), $via ),
				'refund_payment' => false,
				'restock_items'  => false,
			)
		);
		if ( is_wp_error( $result ) ) {
			$order->update_meta_data( Maxfi_Plugin::META_REFUNDED_SUM, $known_minor );
			$order->save();
			/* translators: 1: source, 2: error */
			$order->add_order_note( sprintf( __( '%1$s: a refund was made in MAXFI, but it could not be recorded in WooCommerce: %2$s', 'maxfi-payments' ), $via, $result->get_error_message() ) );
			return 'refund_record_failed';
		}
		return 'refund_recorded';
	}
}
