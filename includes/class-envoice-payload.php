<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the normalized order payload the envoice server validates (lib/woo/types.ts on the
 * server side is the schema twin of this builder; keep them in lockstep).
 */
class Envoice_Payload {

	/** @param WC_Order $order */
	public static function order( $order ) {
		$items   = array();
		$credits = array();
		foreach ( $order->get_items() as $item ) {
			/** @var WC_Order_Item_Product $item */
			$qty = max( 1, (float) $item->get_quantity() );
			// Line total AFTER discounts, tax-exclusive; unit price derived from it so the
			// document total reconciles with what the customer actually paid.
			$line_total = (float) $item->get_total();
			$line_tax   = (float) $item->get_total_tax();
			$rate       = $line_total > 0 ? round( ( $line_tax / $line_total ) * 100, 2 ) : 0;
			$items[]    = array(
				'name'      => $item->get_name(),
				'quantity'  => $qty,
				'unitPrice' => round( $line_total / $qty, 4 ),
				'taxRate'   => $rate,
			);
		}
		// Shipping as its own line so totals reconcile (LHDN accepts service lines).
		$shipping_total = (float) $order->get_shipping_total();
		if ( $shipping_total > 0 ) {
			$shipping_tax = (float) $order->get_shipping_tax();
			$items[]      = array(
				'name'      => __( 'Shipping', 'envoice-einvoice' ),
				'quantity'  => 1,
				'unitPrice' => $shipping_total,
				'taxRate'   => $shipping_total > 0 ? round( ( $shipping_tax / $shipping_total ) * 100, 2 ) : 0,
			);
		}
		// Fees (e.g. payment surcharges) likewise.
		foreach ( $order->get_fees() as $fee ) {
			$fee_total = (float) $fee->get_total();
			$fee_tax   = (float) $fee->get_total_tax();
			// A negative fee is a discount: envoice takes it off the items taxed at the same rate.
			if ( $fee_total < 0 ) {
				foreach ( self::discount_by_rate( $order, $fee ) as $rate => $amount ) {
					$credits[] = array(
						'name'    => $fee->get_name() ? $fee->get_name() : __( 'Discount', 'envoice-einvoice' ),
						'amount'  => $amount,
						'taxRate' => (float) $rate,
					);
				}
			}
			if ( $fee_total <= 0 ) {
				continue;
			}
			$items[] = array(
				'name'      => $fee->get_name() ? $fee->get_name() : __( 'Fee', 'envoice-einvoice' ),
				'quantity'  => 1,
				'unitPrice' => $fee_total,
				'taxRate'   => $fee_total > 0 ? round( ( $fee_tax / $fee_total ) * 100, 2 ) : 0,
			);
		}

		// The server schema requires at least one item. A fully discounted order (100% coupon)
		// with no positive shipping or fee leaves $items empty, so fall back to a single line
		// carrying the order total (which may itself be 0) to keep the payload valid.
		if ( empty( $items ) ) {
			$items[] = array(
				'name'      => __( 'Order', 'envoice-einvoice' ),
				'quantity'  => 1,
				'unitPrice' => (float) $order->get_total(),
				'taxRate'   => 0,
			);
		}

		$date_paid = $order->get_date_paid();
		$payload   = array(
			'id'        => $order->get_id(),
			'number'    => (string) $order->get_order_number(),
			'status'    => $order->get_status(),
			'currency'  => $order->get_currency(),
			'total'     => (float) $order->get_total(),
			'createdAt' => $order->get_date_created() ? $order->get_date_created()->date( DATE_ATOM ) : null,
			'datePaid'  => $date_paid ? $date_paid->date( DATE_ATOM ) : null,
			'email'     => (string) $order->get_billing_email(),
			'phone'     => (string) $order->get_billing_phone(),
			'billing'   => array(
				'name'     => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
				'address1' => (string) $order->get_billing_address_1(),
				'address2' => (string) $order->get_billing_address_2(),
				'city'     => (string) $order->get_billing_city(),
				'postcode' => (string) $order->get_billing_postcode(),
				'state'    => (string) $order->get_billing_state(),
				'country'  => (string) $order->get_billing_country(),
			),
			'items'     => $items,
		);
		if ( $credits ) {
			$payload['credits'] = $credits;
		}

		$buyer = self::buyer( $order );
		if ( $buyer ) {
			$payload['buyer'] = $buyer;
		}
		return $payload;
	}

	/**
	 * WooCommerce spreads a negative fee over everything on the order, untaxed things included, and lowers
	 * the tax by the taxed shares only. Those shares are read back from the tax the fee took off.
	 *
	 * @param WC_Order          $order
	 * @param WC_Order_Item_Fee $fee
	 * @return array<string,float> tax rate => amount before tax
	 */
	private static function discount_by_rate( $order, $fee ) {
		$percents = array();
		foreach ( $order->get_items( 'tax' ) as $tax ) {
			$percents[ $tax->get_rate_id() ] = (float) $tax->get_rate_percent();
		}
		$amount    = abs( (float) $fee->get_total() );
		$taxes     = $fee->get_taxes();
		$shares    = array();
		$tolerance = 0.0;
		foreach ( isset( $taxes['total'] ) ? (array) $taxes['total'] : array() as $rate_id => $tax ) {
			$percent = isset( $percents[ $rate_id ] ) ? $percents[ $rate_id ] : 0.0;
			if ( 0.0 === (float) $tax || $percent <= 0 ) {
				continue;
			}
			$key            = sprintf( '%.4F', $percent );
			$shares[ $key ] = ( isset( $shares[ $key ] ) ? $shares[ $key ] : 0.0 ) + round( abs( (float) $tax ) / $percent * 100, 2 );
			// What half a sen of tax stands for, when the store keeps the tax rounded.
			$tolerance += 0.5 / $percent + 0.01;
		}
		$untaxed = round( $amount - array_sum( $shares ), 2 );
		if ( $shares && abs( $untaxed ) <= $tolerance ) {
			arsort( $shares );
			$largest             = key( $shares );
			$shares[ $largest ] = round( $shares[ $largest ] + $untaxed, 2 );
			return $shares;
		}
		if ( $untaxed < 0 ) {
			return array( sprintf( '%.4F', abs( (float) $fee->get_total_tax() ) / $amount * 100 ) => $amount );
		}
		$shares['0'] = $untaxed;
		return $shares;
	}

	/** Buyer identity: the Add buyer TIN modal (order meta) wins over the checkout field. */
	public static function buyer( $order ) {
		$tin      = (string) $order->get_meta( '_envoice_tin' );
		$id_type  = (string) $order->get_meta( '_envoice_id_type' );
		$id_value = (string) $order->get_meta( '_envoice_id_value' );
		$name     = (string) $order->get_meta( '_envoice_buyer_name' );
		if ( '' === $tin && '' === $id_value ) {
			return null;
		}
		return array_filter( array(
			'tin'     => $tin,
			'idType'  => $id_type,
			'idValue' => $id_value,
			'name'    => $name,
		) );
	}

	/** @param WC_Order $order */
	public static function refunds( $order ) {
		$out = array();
		foreach ( $order->get_refunds() as $refund ) {
			/** @var WC_Order_Refund $refund */
			$out[] = array(
				'id'        => $refund->get_id(),
				'amount'    => abs( (float) $refund->get_amount() ),
				'currency'  => $refund->get_currency(),
				'createdAt' => $refund->get_date_created() ? $refund->get_date_created()->date( DATE_ATOM ) : null,
				'reason'    => (string) $refund->get_reason(),
			);
		}
		return $out;
	}
}
