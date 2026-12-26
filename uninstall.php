<?php
/**
 * Uninstall cleanup for envoice e-Invoice for WooCommerce.
 * Best-effort tells the envoice server to drop this store's pairing, then removes all options.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Best-effort disconnect: if we still hold a token, let the server revoke it. Ignore all errors.
$envoice_token = get_option( 'envoice_api_token', '' );
if ( ! empty( $envoice_token ) ) {
	// The main plugin file is not loaded during uninstall, so resolve the base the same way
	// Envoice_Api::base() does: wp-config constant, then the envoice_api_base filter.
	$envoice_api_base = defined( 'ENVOICE_API_BASE' ) ? ENVOICE_API_BASE : 'https://envoice.my';
	$envoice_api_base = untrailingslashit( apply_filters( 'envoice_api_base', $envoice_api_base ) );
	wp_remote_post( $envoice_api_base . '/api/v1/woo/disconnect', array(
		'timeout'  => 8,
		'blocking' => false,
		'headers'  => array(
			'Authorization' => 'Bearer ' . $envoice_token,
			'Content-Type'  => 'application/json',
		),
		'body'     => wp_json_encode( array( 'siteUrl' => home_url() ) ),
	) );
}

$envoice_options = array(
	'envoice_auto_submit',
	'envoice_auto_mode',
	'envoice_skip_non_myr',
	'envoice_min_total',
	'envoice_auto_cn',
	'envoice_checkout_tin',
	'envoice_email_qr',
	'envoice_email_attach_pdf',
	'envoice_api_token',
	'envoice_claim_token',
	'envoice_approve_key',
	'envoice_update_required',
);

foreach ( $envoice_options as $envoice_option ) {
	delete_option( $envoice_option );
}

foreach ( array( 'envoice_retry_submit', 'envoice_retry_credit_note', 'envoice_retry_remove' ) as $envoice_hook ) {
	wp_unschedule_hook( $envoice_hook );
}
