/* global jQuery, envoiceAdmin */
( function ( $ ) {
	'use strict';

	if ( typeof envoiceAdmin === 'undefined' ) {
		return;
	}

	var ajaxUrl = envoiceAdmin.ajaxUrl;
	var nonce = envoiceAdmin.nonce;
	var i18n = envoiceAdmin.i18n || {};

	function post( action, data ) {
		return $.post( ajaxUrl, $.extend( { action: action, nonce: nonce }, data || {} ) );
	}

	/* -----------------------------------------------------------------
	 * Settings page: connect / disconnect
	 * --------------------------------------------------------------- */

	function bindConnect() {
		var $connect = $( '#envoice-connect' );
		var $disconnect = $( '#envoice-disconnect' );
		var $status = $( '#envoice-connect-status' );

		$connect.on( 'click', function () {
			$connect.prop( 'disabled', true );
			$status.text( '' );
			// A poll during the registration would ask for the new code before envoice knows it.
			window.clearInterval( pollTimer );
			post( 'envoice_connect_start' ).done( function ( res ) {
				if ( ! res || ! res.success || ! res.data || ! res.data.popupUrl ) {
					$connect.prop( 'disabled', false );
					window.alert( ( res && res.data && res.data.message ) || 'Could not start the connection.' );
					return;
				}
				window.open( res.data.popupUrl, 'envoice-connect', 'width=480,height=720' );
				$status.text( res.data.updateRequired ? ( i18n.updateRequired || '' ) : ( i18n.waiting || '' ) );
				pollPairing( $connect, $status );
			} ).fail( function () {
				$connect.prop( 'disabled', false );
				window.alert( 'Could not start the connection.' );
			} );
		} );

		$disconnect.on( 'click', function () {
			if ( ! window.confirm( 'Disconnect this store from envoice?' ) ) {
				return;
			}
			$disconnect.prop( 'disabled', true );
			post( 'envoice_disconnect' ).always( function () {
				window.location.reload();
			} );
		} );

		// A claim from an earlier Connect click may already have a request waiting for approval.
		if ( '1' === String( $connect.data( 'awaiting' ) ) ) {
			pollPairing( $connect, $status );
		}
	}

	var pollTimer = null;

	// Polls while unpaired. With approval on, envoice answers with a pending request that the
	// store admin approves or declines here; the approve key stays on the WordPress server.
	// envoice expires a request after 15 minutes, so polling stops then too.
	function pollPairing( $connect, $status ) {
		var $pending = $( '#envoice-pending' );
		var deadline = Date.now() + 15 * 60 * 1000;
		if ( pollTimer ) {
			window.clearInterval( pollTimer );
		}
		// Connect stays clickable, for a popup that was closed before it was finished.
		$connect.prop( 'disabled', false );

		function stop( message ) {
			window.clearInterval( pollTimer );
			pollTimer = null;
			$pending.prop( 'hidden', true );
			$status.text( message || '' );
		}

		function connected() {
			window.clearInterval( pollTimer );
			pollTimer = null;
			$pending.prop( 'hidden', true );
			$status.text( i18n.connected || '' );
			window.location.reload();
		}

		function showPending( p ) {
			var prompt = ( i18n.pendingPrompt || '%1$s %2$s' )
				.replace( '%1$s', p.shopName || '' )
				.replace( '%2$s', p.requester || '' );
			$pending.find( '.envoice-pending-text' ).text( prompt );
			$pending.data( 'request-id', p.requestId );
			$pending.find( 'button' ).prop( 'disabled', false );
			$pending.prop( 'hidden', false );
		}

		$pending.off( 'click.envoice' ).on( 'click.envoice', '[data-envoice-decision]', function () {
			var decision = $( this ).data( 'envoice-decision' );
			var requestId = $pending.data( 'request-id' );
			if ( ! requestId ) {
				return;
			}
			$pending.find( 'button' ).prop( 'disabled', true );
			post( 'envoice_connect_decide', { request_id: requestId, decision: decision } ).done( function ( res ) {
				if ( res && res.success && res.data && res.data.paired ) {
					connected();
					return;
				}
				$pending.prop( 'hidden', true ).removeData( 'request-id' );
				if ( res && res.success && res.data && res.data.declined ) {
					$status.text( i18n.declined || '' );
					return;
				}
				$status.text( ( res && res.data && res.data.message ) || i18n.failed || '' );
			} ).fail( function () {
				$pending.find( 'button' ).prop( 'disabled', false );
				$status.text( i18n.failed || '' );
			} );
		} );

		pollTimer = window.setInterval( function () {
			if ( Date.now() > deadline ) {
				stop( i18n.timedOut );
				return;
			}
			post( 'envoice_connect_poll' ).done( function ( res ) {
				if ( ! res || ! res.data ) {
					return;
				}
				if ( ! res.success ) {
					if ( res.data.stop ) {
						stop( res.data.message );
					}
					return;
				}
				if ( res.data.paired ) {
					connected();
					return;
				}
				if ( res.data.pending && res.data.pending.requestId ) {
					// Keep the buttons of a request already on screen; a newer request replaces it.
					if ( $pending.prop( 'hidden' ) || $pending.data( 'request-id' ) !== res.data.pending.requestId ) {
						showPending( res.data.pending );
					}
				} else if ( ! $pending.find( 'button:disabled' ).length ) {
					$pending.prop( 'hidden', true ).removeData( 'request-id' );
				}
			} );
		}, 3000 );
	}

	/* -----------------------------------------------------------------
	 * Order meta box
	 * --------------------------------------------------------------- */

	function bindMetabox() {
		var $box = $( '#envoice-metabox' );
		if ( ! $box.length ) {
			return;
		}

		$box.on( 'click', '[data-envoice-action]', function ( e ) {
			e.preventDefault();
			var $btn = $( this );
			var action = $btn.data( 'envoice-action' );
			var orderId = $btn.data( 'order-id' ) || $box.data( 'order-id' );

			if ( 'toggle-buyer' === action ) {
				$box.find( '.envoice-buyer-panel' ).slideToggle( 150 );
				return;
			}

			if ( 'lookup' === action ) {
				doLookup( $box, $btn );
				return;
			}

			if ( 'save-buyer' === action ) {
				doSaveBuyer( $box, $btn, orderId );
				return;
			}

			if ( 'submit' === action ) {
				runReload( $btn, 'envoice_submit_order', { order_id: orderId } );
				return;
			}

			if ( 'consolidate' === action ) {
				runReload( $btn, 'envoice_consolidate_order', { order_id: orderId } );
				return;
			}

			if ( 'creditnote' === action ) {
				runReload( $btn, 'envoice_creditnote', { order_id: orderId } );
				return;
			}

			if ( 'refresh' === action ) {
				runReload( $btn, 'envoice_refresh', { order_id: orderId } );
				return;
			}

			if ( 'cancel' === action ) {
				doCancel( $btn, orderId );
				return;
			}
		} );

		// Click-to-copy short UUID.
		$box.on( 'click', '.envoice-uuid', function () {
			var $el = $( this );
			var full = $el.data( 'uuid' );
			if ( ! full || ! navigator.clipboard ) {
				return;
			}
			var original = $el.text();
			navigator.clipboard.writeText( String( full ) ).then( function () {
				$el.text( 'Copied' );
				window.setTimeout( function () {
					$el.text( original );
				}, 1200 );
			} );
		} );
	}

	function busy( $btn ) {
		$btn.data( 'envoice-label', $btn.text() ).prop( 'disabled', true ).text( i18n.working || 'Working...' );
	}

	function unbusy( $btn ) {
		$btn.prop( 'disabled', false ).text( $btn.data( 'envoice-label' ) );
	}

	// Generic action that reloads on success and alerts on error.
	function runReload( $btn, action, data ) {
		busy( $btn );
		post( action, data ).done( function ( res ) {
			if ( res && res.success ) {
				window.location.reload();
			} else {
				unbusy( $btn );
				window.alert( ( res && res.data && res.data.message ) || 'Request failed.' );
			}
		} ).fail( function () {
			unbusy( $btn );
			window.alert( 'Request failed.' );
		} );
	}

	function doLookup( $box, $btn ) {
		busy( $btn );
		var payload = {
			id_type: $box.find( '.envoice-f-idtype' ).val(),
			id_value: $box.find( '.envoice-f-idvalue' ).val()
		};
		post( 'envoice_lookup_tin', payload ).done( function ( res ) {
			unbusy( $btn );
			if ( res && res.success && res.data ) {
				if ( res.data.tin ) {
					$box.find( '.envoice-f-tin' ).val( res.data.tin );
				} else {
					window.alert( 'No TIN found for that ID.' );
				}
			} else {
				window.alert( ( res && res.data && res.data.message ) || 'Lookup failed.' );
			}
		} ).fail( function () {
			unbusy( $btn );
			window.alert( 'Lookup failed.' );
		} );
	}

	function doSaveBuyer( $box, $btn, orderId ) {
		busy( $btn );
		var $note = $box.find( '.envoice-buyer-note' );
		$note.text( '' );
		var payload = {
			order_id: orderId,
			tin: $box.find( '.envoice-f-tin' ).val(),
			id_type: $box.find( '.envoice-f-idtype' ).val(),
			id_value: $box.find( '.envoice-f-idvalue' ).val(),
			buyer_name: $box.find( '.envoice-f-name' ).val()
		};
		post( 'envoice_save_buyer', payload ).done( function ( res ) {
			unbusy( $btn );
			if ( res && res.success ) {
				$note.text( 'Saved.' );
			} else {
				window.alert( ( res && res.data && res.data.message ) || 'Could not save.' );
			}
		} ).fail( function () {
			unbusy( $btn );
			window.alert( 'Could not save.' );
		} );
	}

	function doCancel( $btn, orderId ) {
		var saleId = $btn.data( 'sale-id' );
		var isCn = typeof saleId !== 'undefined' && saleId !== '';
		var confirmMsg = isCn ? ( i18n.confirmCancelCn || 'Cancel this credit note?' ) : ( i18n.confirmCancel || 'Cancel this e-invoice?' );
		if ( ! window.confirm( confirmMsg ) ) {
			return;
		}
		var reason = window.prompt( i18n.reason || 'Cancellation reason', 'Cancelled by merchant' );
		if ( null === reason ) {
			return;
		}
		var data = { order_id: orderId, reason: reason };
		if ( isCn ) {
			data.sale_id = saleId;
		}
		runReload( $btn, 'envoice_cancel', data );
	}

	$( function () {
		bindConnect();
		bindMetabox();
	} );

} )( jQuery );
