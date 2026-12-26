<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Customer-facing email touches: the LHDN validation link (QR) inside order emails, and an
 * optional receipt PDF attachment on the completed-order email. Both are opt-in via settings
 * and only ever appear once the e-invoice is VALIDATED.
 */
class Envoice_Emails {

	public static function init() {
		if ( 'yes' === get_option( 'envoice_email_qr', 'yes' ) ) {
			add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'qr_section' ), 20, 4 );
		}
		if ( 'yes' === get_option( 'envoice_email_attach_pdf', 'no' ) ) {
			add_filter( 'woocommerce_email_attachments', array( __CLASS__, 'attach_pdf' ), 10, 4 );
		}
	}

	/**
	 * Print the validation link in customer emails (never admin copies).
	 *
	 * @param WC_Order $order
	 * @param bool     $sent_to_admin
	 * @param bool     $plain_text
	 * @param WC_Email $email
	 */
	public static function qr_section( $order, $sent_to_admin, $plain_text, $email ) {
		if ( $sent_to_admin || ! $order instanceof WC_Order ) {
			return;
		}
		if ( 'VALIDATED' !== (string) $order->get_meta( '_envoice_status' ) ) {
			return;
		}
		$qr = (string) $order->get_meta( '_envoice_qr_link' );
		if ( '' === $qr ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . esc_html__( 'LHDN e-Invoice:', 'envoice-einvoice' ) . ' ' . esc_url_raw( $qr ) . "\n";
			return;
		}
		echo '<div style="margin:24px 0;padding:16px;border:1px solid #e0e0e0;border-radius:8px;">';
		echo '<h2 style="margin:0 0 8px;font-size:16px;">' . esc_html__( 'LHDN e-Invoice', 'envoice-einvoice' ) . '</h2>';
		echo '<p style="margin:0 0 12px;">' . esc_html__( 'Your e-invoice has been validated by LHDN.', 'envoice-einvoice' ) . '</p>';
		echo '<p style="margin:0;"><a href="' . esc_url( $qr ) . '" target="_blank" rel="noreferrer noopener" style="color:#1a56db;font-weight:600;">' . esc_html__( 'View validated e-invoice', 'envoice-einvoice' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Attach the receipt PDF to the completed-order email when validated.
	 *
	 * @param array    $attachments
	 * @param string   $email_id
	 * @param mixed    $order
	 * @param WC_Email $email
	 * @return array
	 */
	public static function attach_pdf( $attachments, $email_id, $order, $email = null ) {
		if ( 'customer_completed_order' !== $email_id || ! $order instanceof WC_Order ) {
			return $attachments;
		}
		if ( 'VALIDATED' !== (string) $order->get_meta( '_envoice_status' ) ) {
			return $attachments;
		}
		$sale_id = (string) $order->get_meta( '_envoice_sale_id' );
		if ( '' === $sale_id ) {
			return $attachments;
		}
		$pdf = Envoice_Api::get_raw( '/receipt?saleId=' . rawurlencode( $sale_id ) );
		if ( null === $pdf || '' === $pdf ) {
			return $attachments;
		}

		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return $attachments;
		}
		$dir = trailingslashit( $uploads['basedir'] ) . 'envoice-einvoice';
		if ( ! wp_mkdir_p( $dir ) ) {
			return $attachments;
		}
		// Guard the directory against listing.
		$guard = $dir . '/index.html';
		if ( ! file_exists( $guard ) ) {
			@file_put_contents( $guard, '<!-- silence is golden -->' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
		// Block direct web access to this dir. These are tax documents with buyer PII, so
		// serving them over HTTP (even at an unguessable path) is unacceptable.
		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			@file_put_contents( $htaccess, "Deny from all\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
		// Unguessable filename so the PDF cannot be enumerated by order id even if the
		// dir guard is bypassed by a misconfigured server.
		$path = $dir . '/e-invoice-' . $order->get_id() . '-' . bin2hex( random_bytes( 8 ) ) . '.pdf';
		if ( false === file_put_contents( $path, $pdf ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return $attachments;
		}
		// The mailer reads the attachment off disk while sending, so by shutdown it is safe
		// to remove the file and avoid leaving PII behind in the uploads dir.
		register_shutdown_function( function () use ( $path ) {
			if ( file_exists( $path ) ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
		} );
		$attachments[] = $path;
		return $attachments;
	}
}
