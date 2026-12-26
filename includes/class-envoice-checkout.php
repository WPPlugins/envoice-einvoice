<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Optional "Request e-invoice" checkout fields (TIN + registration number) for both the
 * block-based checkout (Woo 8.9+ additional checkout fields API) and the classic checkout.
 * Everything is guarded so an older WooCommerce never fatals.
 * Captured values land in the same order meta the buyer panel uses: _envoice_tin / _envoice_id_value.
 */
class Envoice_Checkout {

	public static function init() {
		if ( 'yes' !== get_option( 'envoice_checkout_tin', 'yes' ) ) {
			return;
		}

		// Block-based checkout.
		add_action( 'woocommerce_init', array( __CLASS__, 'register_block_fields' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'capture_block_fields' ) );
		add_action( 'woocommerce_blocks_checkout_order_processed', array( __CLASS__, 'capture_block_fields' ) );

		// Classic checkout.
		add_action( 'woocommerce_after_order_notes', array( __CLASS__, 'render_classic_fields' ) );
		add_action( 'woocommerce_checkout_update_order_meta', array( __CLASS__, 'save_classic_fields' ) );
	}

	/* ---------------------------------------------------------------------
	 * Block checkout
	 * ------------------------------------------------------------------- */

	public static function register_block_fields() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		try {
			woocommerce_register_additional_checkout_field( array(
				'id'       => 'envoice/tin',
				'label'    => __( 'Tax ID (TIN) for e-invoice', 'envoice-einvoice' ),
				'location' => 'contact',
				'type'     => 'text',
				'required' => false,
			) );
			woocommerce_register_additional_checkout_field( array(
				'id'       => 'envoice/reg-no',
				'label'    => __( 'Business/IC number (BRN or NRIC)', 'envoice-einvoice' ),
				'location' => 'contact',
				'type'     => 'text',
				'required' => false,
			) );
		} catch ( \Exception $e ) {
			// Re-registering on a repeated init pass throws; safe to ignore.
			return;
		}
	}

	public static function capture_block_fields( $order ) {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order );
		}
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$tin     = self::read_additional_field( $order, 'envoice/tin' );
		$reg     = self::read_additional_field( $order, 'envoice/reg-no' );
		$changed = false;
		if ( '' !== $tin ) {
			$order->update_meta_data( '_envoice_tin', sanitize_text_field( $tin ) );
			$changed = true;
		}
		if ( '' !== $reg ) {
			$order->update_meta_data( '_envoice_id_value', sanitize_text_field( $reg ) );
			$changed = true;
		}
		if ( $changed ) {
			$order->save();
		}
	}

	/** Read an additional checkout field, preferring the CheckoutFields service, then order meta. */
	private static function read_additional_field( $order, $id ) {
		$service_class = '\Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields';
		if ( class_exists( $service_class ) && function_exists( 'wc_get_container' ) ) {
			try {
				$fields = wc_get_container()->get( $service_class );
				if ( $fields && method_exists( $fields, 'get_field_from_object' ) ) {
					$val = $fields->get_field_from_object( $id, $order, 'other' );
					if ( is_string( $val ) && '' !== $val ) {
						return $val;
					}
				}
			} catch ( \Throwable $e ) {
				// Fall through to the meta lookup.
			}
		}
		// Additional "other" fields are persisted as order meta under _wc_other/{id}.
		$val = $order->get_meta( '_wc_other/' . $id );
		return is_string( $val ) ? $val : '';
	}

	/* ---------------------------------------------------------------------
	 * Classic checkout
	 * ------------------------------------------------------------------- */

	public static function render_classic_fields( $checkout ) {
		echo '<div id="envoice-checkout-fields" class="envoice-checkout-fields">';
		echo '<h3>' . esc_html__( 'e-Invoice (optional)', 'envoice-einvoice' ) . '</h3>';
		woocommerce_form_field(
			'envoice_tin',
			array(
				'type'     => 'text',
				'label'    => __( 'Tax ID (TIN) for e-invoice', 'envoice-einvoice' ),
				'required' => false,
				'class'    => array( 'form-row-wide' ),
			),
			( $checkout instanceof WC_Checkout ) ? $checkout->get_value( 'envoice_tin' ) : ''
		);
		woocommerce_form_field(
			'envoice_reg_no',
			array(
				'type'     => 'text',
				'label'    => __( 'Business/IC number (BRN or NRIC)', 'envoice-einvoice' ),
				'required' => false,
				'class'    => array( 'form-row-wide' ),
			),
			( $checkout instanceof WC_Checkout ) ? $checkout->get_value( 'envoice_reg_no' ) : ''
		);
		echo '</div>';
	}

	public static function save_classic_fields( $order_id ) {
		// WooCommerce verifies the checkout nonce before this hook fires.
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$changed = false;
		if ( ! empty( $_POST['envoice_tin'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checkout nonce handled by WooCommerce.
			$order->update_meta_data( '_envoice_tin', sanitize_text_field( wp_unslash( $_POST['envoice_tin'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$changed = true;
		}
		if ( ! empty( $_POST['envoice_reg_no'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checkout nonce handled by WooCommerce.
			$order->update_meta_data( '_envoice_id_value', sanitize_text_field( wp_unslash( $_POST['envoice_reg_no'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$changed = true;
		}
		if ( $changed ) {
			$order->save();
		}
	}
}
