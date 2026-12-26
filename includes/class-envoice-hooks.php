<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Automation: auto-submit paid orders and auto-file credit notes on refunds.
 * These run on the merchant's own server (WP hooks), so all the rule checks live here
 * (unlike the Shopify integration where webhooks land on envoice's server).
 * Nothing here may ever break checkout: failures are logged, never thrown.
 */
class Envoice_Hooks {

	// envoice answers 503 when a document has to wait (no Bank Negara exchange rate right now, LHDN still
	// validating). It is sent again every half hour, for a week at most. No answer at all, or an error on
	// the way, is tried for a day.
	const RETRY_SECONDS   = 1800;
	const MAX_TRIES       = 336;
	const MAX_ERROR_TRIES = 48;

	public static function init() {
		// Auto-submit: whichever paid signal fires first wins (idempotent downstream).
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'maybe_auto_submit' ) );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'maybe_auto_submit' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'maybe_auto_submit' ) );

		// Auto credit note on refund.
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'maybe_auto_credit_note' ), 10, 2 );

		// A cancelled order leaves the monthly consolidated e-invoice, while that is not filed yet.
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'maybe_remove_recorded' ) );
		add_action( 'envoice_retry_remove', array( __CLASS__, 'maybe_remove_recorded' ), 10, 2 );

		// The first two, sent again.
		add_action( 'envoice_retry_submit', array( __CLASS__, 'maybe_auto_submit' ), 10, 2 );
		add_action( 'envoice_retry_credit_note', array( __CLASS__, 'maybe_auto_credit_note' ), 10, 3 );
	}

	/** @return bool Whether it will be sent again. */
	private static function retry_later( $hook, $res, $args, $tries ) {
		// An answer without a status never left this site (not connected).
		if ( ! isset( $res['status'] ) ) {
			return false;
		}
		$status = (int) $res['status'];
		$error  = 0 === $status || 429 === $status || $status >= 500;
		if ( $tries < ( 503 === $status ? self::MAX_TRIES : ( $error ? self::MAX_ERROR_TRIES : 0 ) ) ) {
			wp_schedule_single_event( time() + self::RETRY_SECONDS, $hook, array_merge( $args, array( $tries + 1 ) ) );
			return true;
		}
		return false;
	}

	// Nobody is on the screen when automation is refused, so the reason goes on the order. Several hooks
	// fire for one payment: once per request is enough.
	private static function tell_shop( $order, $error ) {
		static $told = array();
		$key = $order->get_id() . $error;
		if ( ! isset( $told[ $key ] ) ) {
			$told[ $key ] = true;
			$order->add_order_note( 'envoice: ' . $error );
		}
	}

	public static function maybe_auto_submit( $order_id, $tries = 0 ) {
		try {
			if ( 'yes' !== get_option( 'envoice_auto_submit', 'no' ) ) {
				return;
			}
			if ( ! Envoice_Api::connected() ) {
				return;
			}
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			// Already filed (or recorded): nothing to do.
			if ( '' !== (string) $order->get_meta( '_envoice_status' ) ) {
				return;
			}
			// Never file cancelled/refunded/failed orders.
			if ( in_array( $order->get_status(), array( 'cancelled', 'refunded', 'failed' ), true ) ) {
				if ( $tries > 0 ) {
					self::settle_lost_answer( $order_id, $tries );
				}
				return;
			}
			// Foreign-currency guard.
			if ( 'yes' === get_option( 'envoice_skip_non_myr', 'yes' ) && 'MYR' !== strtoupper( $order->get_currency() ) ) {
				return;
			}
			// Minimum total guard.
			$min = get_option( 'envoice_min_total', '' );
			if ( '' !== $min && is_numeric( $min ) && (float) $order->get_total() < (float) $min ) {
				return;
			}
			// Mode: consolidated unless the order carries a buyer identity, in which case always
			// file individually (a B2B buyer with a TIN cannot be consolidated).
			$mode = get_option( 'envoice_auto_mode', 'individual' );
			if ( 'consolidated' === $mode && Envoice_Payload::buyer( $order ) ) {
				$mode = 'individual';
			}
			$res = Envoice_Orders::submit_order_internal( $order, $mode );
			if ( empty( $res['ok'] ) ) {
				self::log( 'Auto-submit failed for order ' . $order_id . ': ' . ( isset( $res['error'] ) ? $res['error'] : 'unknown error' ) );
				if ( ! self::retry_later( 'envoice_retry_submit', $res, array( $order_id ), $tries ) ) {
					self::tell_shop( $order, isset( $res['error'] ) ? $res['error'] : 'unknown error' );
				}
			}
		} catch ( \Throwable $e ) {
			self::log( 'Auto-submit exception for order ' . $order_id . ': ' . $e->getMessage() );
		}
	}

	public static function maybe_auto_credit_note( $order_id, $refund_id, $tries = 0 ) {
		try {
			if ( 'yes' !== get_option( 'envoice_auto_cn', 'yes' ) ) {
				return;
			}
			if ( ! Envoice_Api::connected() ) {
				return;
			}
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			// SUBMITTED is what envoice answered when the order was filed. LHDN has usually validated it since,
			// and if not, envoice answers 503 and the credit note is sent again.
			if ( ! in_array( (string) $order->get_meta( '_envoice_status' ), array_merge( Envoice_Orders::CREDITABLE_STATUSES, array( 'SUBMITTED' ) ), true ) ) {
				return;
			}
			// File ONLY the newly created refund.
			$this_refund = null;
			foreach ( Envoice_Payload::refunds( $order ) as $refund ) {
				if ( (int) $refund['id'] === (int) $refund_id ) {
					$this_refund = $refund;
					break;
				}
			}
			if ( null === $this_refund ) {
				return;
			}
			$res = Envoice_Api::post( '/creditnote', array(
				'orderId'     => $order->get_id(),
				'orderNumber' => (string) $order->get_order_number(),
				'refunds'     => array( $this_refund ),
			) );
			if ( ! $res['ok'] ) {
				self::log( 'Auto credit note failed for order ' . $order_id . ' refund ' . $refund_id . ': ' . $res['error'] );
				if ( ! self::retry_later( 'envoice_retry_credit_note', $res, array( $order_id, $refund_id ), $tries ) ) {
					self::tell_shop( $order, $res['error'] );
				}
				return;
			}
			Envoice_Orders::merge_creditnote_response( $order, $res['body'] );
		} catch ( \Throwable $e ) {
			self::log( 'Auto credit note exception for order ' . $order_id . ' refund ' . $refund_id . ': ' . $e->getMessage() );
		}
	}

	/**
	 * Refunds made before the order was filed. The e-invoice reports the whole order, so each of them
	 * still needs its credit note.
	 *
	 * @param WC_Order $order
	 */
	public static function credit_earlier_refunds( $order ) {
		foreach ( Envoice_Payload::refunds( $order ) as $refund ) {
			self::maybe_auto_credit_note( $order->get_id(), $refund['id'] );
		}
	}

	/**
	 * An order that waited to be sent again was refunded or cancelled meanwhile. envoice may have filed it
	 * the first time and only its answer got lost, so ask, and credit or remove what stands there.
	 */
	private static function settle_lost_answer( $order_id, $tries ) {
		$res = Envoice_Orders::sync_history();
		if ( ! $res['ok'] ) {
			self::retry_later( 'envoice_retry_submit', array( 'status' => 0 ), array( $order_id ), $tries );
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order && '' !== (string) $order->get_meta( '_envoice_status' ) ) {
			self::credit_earlier_refunds( $order );
			self::maybe_remove_recorded( $order_id );
		}
	}

	public static function maybe_remove_recorded( $order_id, $tries = 0 ) {
		try {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order || ! Envoice_Api::connected() || 'cancelled' !== $order->get_status() ) {
				return;
			}
			if ( ! in_array( (string) $order->get_meta( '_envoice_status' ), array( 'RECORDED', 'NOT_FILED' ), true ) ) {
				return;
			}
			$res = Envoice_Api::post( '/cancel', array(
				'orderId' => $order->get_id(),
				'reason'  => 'Order cancelled in WooCommerce',
			) );
			if ( ! $res['ok'] ) {
				self::log( 'Order ' . $order_id . ' was cancelled but stays in the monthly e-invoice: ' . $res['error'] );
				if ( ! self::retry_later( 'envoice_retry_remove', $res, array( $order_id ), $tries ) || 0 === $tries ) {
					self::tell_shop( $order, $res['error'] );
				}
				return;
			}
			$order->update_meta_data( '_envoice_status', 'CANCELLED' );
			$order->save();
		} catch ( \Throwable $e ) {
			self::log( 'Cancel exception for order ' . $order_id . ': ' . $e->getMessage() );
		}
	}

	private static function log( $message ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( $message, array( 'source' => 'envoice-einvoice' ) );
		}
	}
}
