<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * HTTP client to the envoice API. Auth is a PER-STORE token minted when the merchant pairs
 * the site in the connect popup (never a shared secret: this code runs on merchant servers).
 * The token lives in wp_options and is sent as a Bearer header.
 */
class Envoice_Api {

	public static function base() {
		return untrailingslashit( apply_filters( 'envoice_api_base', ENVOICE_API_BASE ) );
	}

	// Browser-facing base for popup/link URLs. Identical to base() in production; differs in
	// dev setups where PHP reaches the envoice server through a docker-internal hostname the
	// merchant's browser cannot resolve.
	public static function public_base() {
		$base = defined( 'ENVOICE_PUBLIC_BASE' ) ? ENVOICE_PUBLIC_BASE : self::base();
		return untrailingslashit( apply_filters( 'envoice_public_base', $base ) );
	}

	public static function token() {
		return (string) get_option( 'envoice_api_token', '' );
	}

	public static function connected() {
		return self::token() !== '';
	}

	/** @return array{ok:bool,status:int,body:array,error:string} */
	public static function request( $method, $path, $body = null, $with_auth = true ) {
		$args = array(
			'method'  => $method,
			'timeout' => 45,
			'headers' => array( 'Content-Type' => 'application/json' ),
		);
		if ( $with_auth ) {
			$token = self::token();
			if ( '' === $token ) {
				return array( 'ok' => false, 'status' => 0, 'body' => array(), 'error' => __( 'Not connected to envoice yet.', 'envoice-einvoice' ) );
			}
			$args['headers']['Authorization'] = 'Bearer ' . $token;
		}
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res = wp_remote_request( self::base() . '/api/v1/woo' . $path, $args );
		if ( is_wp_error( $res ) ) {
			return array( 'ok' => false, 'status' => 0, 'body' => array(), 'error' => $res->get_error_message() );
		}
		$status  = (int) wp_remote_retrieve_response_code( $res );
		$decoded = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $decoded ) ) {
			$decoded = array();
		}
		$ok = $status >= 200 && $status < 300;
		return array(
			'ok'     => $ok,
			'status' => $status,
			'body'   => $decoded,
			'error'  => $ok ? '' : ( isset( $decoded['error'] ) ? (string) $decoded['error'] : __( 'envoice request failed.', 'envoice-einvoice' ) ),
		);
	}

	public static function post( $path, $body = null, $with_auth = true ) {
		return self::request( 'POST', $path, $body, $with_auth );
	}

	public static function get( $path, $with_auth = true ) {
		return self::request( 'GET', $path, null, $with_auth );
	}

	/** Raw binary GET (receipt PDF). Returns body string or null. */
	public static function get_raw( $path ) {
		$token = self::token();
		if ( '' === $token ) {
			return null;
		}
		$res = wp_remote_get( self::base() . '/api/v1/woo' . $path, array(
			'timeout' => 45,
			'headers' => array( 'Authorization' => 'Bearer ' . $token ),
		) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		return wp_remote_retrieve_body( $res );
	}

	public static function site_url() {
		return home_url();
	}
}
