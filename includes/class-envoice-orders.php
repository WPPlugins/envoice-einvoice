<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Orders surface: the "e-Invoice" column, bulk actions, the order meta box, and every
 * admin-ajax handler that drives them. Works on BOTH the legacy post-table orders screen
 * and the HPOS (custom order tables) screen, so hooks are registered in pairs.
 *
 * The envoice server is the source of truth for a document; the order meta keys
 * (_envoice_status et al.) are a local cache refreshed via /refresh-status + /history.
 */
class Envoice_Orders {

	/**
	 * Order statuses whose refunds envoice can credit: a validated individual e-invoice, or an order
	 * pooled into the monthly consolidated e-invoice (envoice nets the refund out of the pool before
	 * the month is filed, or files a credit note against the consolidated e-invoice after).
	 */
	const CREDITABLE_STATUSES = array( 'VALIDATED', 'RECORDED', 'CONSOLIDATED', 'NOT_FILED' );

	public static function init() {
		// Orders list column (legacy post table + HPOS).
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'add_column' ) );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'add_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'render_column_legacy' ), 10, 2 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'render_column_hpos' ), 10, 2 );

		// Bulk actions (legacy + HPOS).
		add_filter( 'bulk_actions-edit-shop_order', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'bulk_notice' ) );

		// Order edit meta box (legacy + HPOS).
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );

		// AJAX handlers.
		add_action( 'wp_ajax_envoice_submit_order', array( __CLASS__, 'ajax_submit_order' ) );
		add_action( 'wp_ajax_envoice_consolidate_order', array( __CLASS__, 'ajax_consolidate_order' ) );
		add_action( 'wp_ajax_envoice_save_buyer', array( __CLASS__, 'ajax_save_buyer' ) );
		add_action( 'wp_ajax_envoice_lookup_tin', array( __CLASS__, 'ajax_lookup_tin' ) );
		add_action( 'wp_ajax_envoice_creditnote', array( __CLASS__, 'ajax_creditnote' ) );
		add_action( 'wp_ajax_envoice_cancel', array( __CLASS__, 'ajax_cancel' ) );
		add_action( 'wp_ajax_envoice_refresh', array( __CLASS__, 'ajax_refresh' ) );
		add_action( 'wp_ajax_envoice_receipt', array( __CLASS__, 'ajax_receipt' ) );
	}

	/* ---------------------------------------------------------------------
	 * Orders list column
	 * ------------------------------------------------------------------- */

	public static function add_column( $columns ) {
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$new['envoice_status'] = __( 'e-Invoice', 'envoice-einvoice' );
			}
		}
		if ( ! isset( $new['envoice_status'] ) ) {
			$new['envoice_status'] = __( 'e-Invoice', 'envoice-einvoice' );
		}
		return $new;
	}

	public static function render_column_legacy( $column, $post_id ) {
		if ( 'envoice_status' !== $column ) {
			return;
		}
		$order = wc_get_order( $post_id );
		if ( $order ) {
			echo self::status_cell_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with escaped parts.
		}
	}

	public static function render_column_hpos( $column, $order ) {
		if ( 'envoice_status' !== $column ) {
			return;
		}
		if ( $order instanceof WC_Order ) {
			echo self::status_cell_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with escaped parts.
		}
	}

	/* ---------------------------------------------------------------------
	 * Bulk actions
	 * ------------------------------------------------------------------- */

	public static function bulk_actions( $actions ) {
		$actions['envoice_bulk_submit']      = __( 'Submit e-invoice (envoice)', 'envoice-einvoice' );
		$actions['envoice_bulk_consolidate'] = __( 'Record for consolidation (envoice)', 'envoice-einvoice' );
		return $actions;
	}

	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( 'envoice_bulk_submit' !== $action && 'envoice_bulk_consolidate' !== $action ) {
			return $redirect;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return $redirect;
		}
		$mode   = 'envoice_bulk_consolidate' === $action ? 'consolidated' : 'individual';
		$ok     = 0;
		$failed = 0;
		// Serial loop: each order is a separate API call and we count outcomes.
		foreach ( (array) $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order ) {
				$failed++;
				continue;
			}
			$res = self::submit_order_internal( $order, $mode );
			if ( ! empty( $res['ok'] ) ) {
				$ok++;
			} else {
				$failed++;
			}
		}
		return add_query_arg(
			array(
				'envoice_bulk'   => 1,
				'envoice_ok'     => $ok,
				'envoice_failed' => $failed,
			),
			$redirect
		);
	}

	public static function bulk_notice() {
		// Display-only summary of the redirect counts; no state change, so no nonce needed.
		if ( empty( $_GET['envoice_bulk'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$orders = array( 'edit-shop_order', function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'woocommerce_page_wc-orders' );
		if ( ! $screen || ! in_array( $screen->id, $orders, true ) ) {
			return;
		}
		$ok     = isset( $_GET['envoice_ok'] ) ? absint( $_GET['envoice_ok'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$failed = isset( $_GET['envoice_failed'] ) ? absint( $_GET['envoice_failed'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$class  = $failed > 0 ? 'notice-warning' : 'notice-success';
		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( sprintf(
			/* translators: 1: number filed, 2: number skipped or failed */
			__( 'envoice: %1$d filed, %2$d skipped or failed.', 'envoice-einvoice' ),
			$ok,
			$failed
		) ) . '</p></div>';
	}

	/* ---------------------------------------------------------------------
	 * Meta box
	 * ------------------------------------------------------------------- */

	public static function add_meta_box() {
		add_meta_box(
			'envoice-einvoice-box',
			__( 'envoice e-Invoice', 'envoice-einvoice' ),
			array( __CLASS__, 'render_meta_box' ),
			'shop_order',
			'side',
			'default'
		);
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			add_meta_box(
				'envoice-einvoice-box',
				__( 'envoice e-Invoice', 'envoice-einvoice' ),
				array( __CLASS__, 'render_meta_box' ),
				wc_get_page_screen_id( 'shop-order' ),
				'side',
				'default'
			);
		}
	}

	public static function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$order_id = $order->get_id();

		echo '<div id="envoice-metabox" data-order-id="' . esc_attr( $order_id ) . '">';

		if ( ! Envoice_Api::connected() ) {
			echo '<p>';
			printf(
				wp_kses(
					/* translators: %s: settings page URL */
					__( 'Connect your store to envoice to file e-invoices. <a href="%s">Open settings</a>.', 'envoice-einvoice' ),
					array( 'a' => array( 'href' => array() ) )
				),
				esc_url( admin_url( 'admin.php?page=envoice-einvoice' ) )
			);
			echo '</p></div>';
			return;
		}

		$status  = (string) $order->get_meta( '_envoice_status' );
		$sale_id = (string) $order->get_meta( '_envoice_sale_id' );
		$uuid    = (string) $order->get_meta( '_envoice_uuid' );
		$qr      = (string) $order->get_meta( '_envoice_qr_link' );
		$cns     = self::get_cns( $order );

		if ( '' === $status ) {
			self::render_no_document( $order );
		} else {
			self::render_document( $order, $status, $sale_id, $uuid, $qr, $cns );
		}

		echo '</div>';
	}

	private static function render_no_document( $order ) {
		$order_id  = $order->get_id();
		?>
		<p class="envoice-metabox-row">
			<button type="button" class="button button-primary" data-envoice-action="submit" data-order-id="<?php echo esc_attr( $order_id ); ?>"><?php esc_html_e( 'Submit e-invoice', 'envoice-einvoice' ); ?></button>
			<button type="button" class="button" data-envoice-action="consolidate" data-order-id="<?php echo esc_attr( $order_id ); ?>"><?php esc_html_e( 'Record for consolidation', 'envoice-einvoice' ); ?></button>
		</p>
		<?php
		self::render_buyer_form( $order );
	}

	private static function render_buyer_form( $order ) {
		$order_id  = $order->get_id();
		$tin       = (string) $order->get_meta( '_envoice_tin' );
		$id_type   = (string) $order->get_meta( '_envoice_id_type' );
		$id_value  = (string) $order->get_meta( '_envoice_id_value' );
		$name      = (string) $order->get_meta( '_envoice_buyer_name' );
		$id_types  = array( 'BRN', 'NRIC', 'PASSPORT', 'ARMY' );
		?>
		<p class="envoice-metabox-row">
			<a href="#" data-envoice-action="toggle-buyer" data-order-id="<?php echo esc_attr( $order_id ); ?>"><?php esc_html_e( 'Add buyer TIN', 'envoice-einvoice' ); ?></a>
		</p>
		<div class="envoice-buyer-panel">
			<p class="envoice-metabox-row">
				<label><?php esc_html_e( 'TIN', 'envoice-einvoice' ); ?><br />
				<input type="text" class="envoice-f-tin widefat" value="<?php echo esc_attr( $tin ); ?>" /></label>
			</p>
			<p class="envoice-metabox-row">
				<label><?php esc_html_e( 'ID type', 'envoice-einvoice' ); ?><br />
				<select class="envoice-f-idtype">
					<?php foreach ( $id_types as $t ) : ?>
						<option value="<?php echo esc_attr( $t ); ?>" <?php selected( $id_type, $t ); ?>><?php echo esc_html( $t ); ?></option>
					<?php endforeach; ?>
				</select></label>
			</p>
			<p class="envoice-metabox-row">
				<label><?php esc_html_e( 'ID value', 'envoice-einvoice' ); ?><br />
				<input type="text" class="envoice-f-idvalue widefat" value="<?php echo esc_attr( $id_value ); ?>" /></label>
			</p>
			<p class="envoice-metabox-row">
				<label><?php esc_html_e( 'Business name', 'envoice-einvoice' ); ?><br />
				<input type="text" class="envoice-f-name widefat" value="<?php echo esc_attr( $name ); ?>" /></label>
			</p>
			<p class="envoice-metabox-row">
				<button type="button" class="button" data-envoice-action="lookup" data-order-id="<?php echo esc_attr( $order_id ); ?>"><?php esc_html_e( 'Verify TIN', 'envoice-einvoice' ); ?></button>
				<button type="button" class="button" data-envoice-action="save-buyer" data-order-id="<?php echo esc_attr( $order_id ); ?>"><?php esc_html_e( 'Save buyer', 'envoice-einvoice' ); ?></button>
				<span class="envoice-buyer-note"></span>
			</p>
		</div>
		<?php
	}

	private static function render_document( $order, $status, $sale_id, $uuid, $qr, $cns ) {
		$order_id = $order->get_id();
		$number   = $order->get_order_number();

		// Status badge + document number.
		echo '<p class="envoice-metabox-row">';
		echo self::badge_html( $status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		echo ' <strong>#' . esc_html( $number ) . '</strong></p>';
		$error = (string) $order->get_meta( '_envoice_error' );
		if ( '' !== $error && in_array( $status, array( 'REJECTED', 'FAILED' ), true ) ) {
			echo '<p class="envoice-metabox-row envoice-reason">' . esc_html( $error ) . '</p>';
		}
		if ( 'NOT_FILED' === $status ) {
			echo '<p class="description">' . esc_html__( "Over your plan's consolidated sales limit. Upgrade your envoice plan before the monthly filing deadline and envoice files it, or file it in the MyInvois portal.", 'envoice-einvoice' ) . '</p>';
		}

		// Short UUID (click to copy).
		if ( '' !== $uuid ) {
			echo '<p class="envoice-metabox-row">' . esc_html__( 'LHDN UUID:', 'envoice-einvoice' ) . ' ';
			echo '<span class="envoice-uuid" data-uuid="' . esc_attr( $uuid ) . '" title="' . esc_attr( $uuid ) . '">' . esc_html( substr( $uuid, 0, 8 ) ) . '</span></p>';
		}

		// Links row.
		$links = array();
		if ( '' !== $qr ) {
			$links[] = '<a href="' . esc_url( $qr ) . '" target="_blank" rel="noreferrer noopener">' . esc_html__( 'View QR', 'envoice-einvoice' ) . '</a>';
			$wa_text = sprintf(
				/* translators: 1: order number, 2: e-invoice QR link */
				__( 'Your e-invoice for order %1$s: %2$s', 'envoice-einvoice' ),
				$number,
				$qr
			);
			$wa      = 'https://wa.me/?text=' . rawurlencode( $wa_text );
			$links[] = '<a href="' . esc_url( $wa ) . '" target="_blank" rel="noreferrer noopener">' . esc_html__( 'WhatsApp', 'envoice-einvoice' ) . '</a>';
		}
		if ( '' !== $sale_id ) {
			$receipt = add_query_arg(
				array(
					'action'   => 'envoice_receipt',
					'sale_id'  => rawurlencode( $sale_id ),
					'order_id' => $order_id,
					'nonce'    => wp_create_nonce( 'envoice_admin' ),
				),
				admin_url( 'admin-ajax.php' )
			);
			$links[] = '<a href="' . esc_url( $receipt ) . '" target="_blank" rel="noreferrer noopener">' . esc_html__( 'Receipt PDF', 'envoice-einvoice' ) . '</a>';
		}
		if ( ! empty( $links ) ) {
			echo '<p class="envoice-metabox-row">' . implode( ' &middot; ', $links ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped parts.
		}

		echo '<p class="envoice-metabox-row"><button type="button" class="button" data-envoice-action="refresh" data-order-id="' . esc_attr( $order_id ) . '">' . esc_html__( 'Refresh', 'envoice-einvoice' ) . '</button></p>';

		// Cancel (only for VALIDATED, blocked while an active CN exists).
		if ( 'VALIDATED' === $status ) {
			if ( self::has_active_cn( $cns ) ) {
				echo '<p class="description">' . esc_html__( 'Cancel the credit note first.', 'envoice-einvoice' ) . '</p>';
			} else {
				echo '<p class="envoice-metabox-row"><button type="button" class="button envoice-danger" data-envoice-action="cancel" data-order-id="' . esc_attr( $order_id ) . '">' . esc_html__( 'Cancel e-invoice', 'envoice-einvoice' ) . '</button></p>';
			}
		}

		// Resubmit for terminal-but-recoverable states (server supersedes the old doc).
		if ( in_array( $status, array( 'CANCELLED', 'REJECTED', 'FAILED' ), true ) ) {
			echo '<p class="envoice-metabox-row"><button type="button" class="button button-primary" data-envoice-action="submit" data-order-id="' . esc_attr( $order_id ) . '">' . esc_html__( 'Resubmit', 'envoice-einvoice' ) . '</button></p>';
			self::render_buyer_form( $order );
		}

		$refunds = $order->get_refunds();
		if ( in_array( $status, array_merge( self::CREDITABLE_STATUSES, array( 'SUBMITTED' ) ), true ) && ! empty( $refunds ) ) {
			echo '<p class="envoice-metabox-row"><button type="button" class="button" data-envoice-action="creditnote" data-order-id="' . esc_attr( $order_id ) . '">' . esc_html__( 'File credit note', 'envoice-einvoice' ) . '</button></p>';
		}

		if ( ! empty( $cns ) ) {
			echo '<div class="envoice-cn-list"><p class="envoice-metabox-row"><strong>' . esc_html__( 'Credit notes', 'envoice-einvoice' ) . '</strong></p>';
			foreach ( $cns as $cn ) {
				$cn_status = isset( $cn['status'] ) ? (string) $cn['status'] : '';
				$cn_uuid   = isset( $cn['lhdnUuid'] ) ? (string) $cn['lhdnUuid'] : '';
				$cn_sale   = isset( $cn['saleId'] ) ? (string) $cn['saleId'] : '';
				echo '<p class="envoice-metabox-row">';
				echo self::badge_html( $cn_status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
				if ( '' !== $cn_uuid ) {
					echo ' <span class="envoice-uuid" data-uuid="' . esc_attr( $cn_uuid ) . '" title="' . esc_attr( $cn_uuid ) . '">' . esc_html( substr( $cn_uuid, 0, 8 ) ) . '</span>';
				}
				if ( 'VALIDATED' === $cn_status && '' !== $cn_sale ) {
					echo ' <button type="button" class="button envoice-danger" data-envoice-action="cancel" data-order-id="' . esc_attr( $order_id ) . '" data-sale-id="' . esc_attr( $cn_sale ) . '">' . esc_html__( 'Cancel credit note', 'envoice-einvoice' ) . '</button>';
				}
				echo '</p>';
			}
			echo '</div>';
		}
	}

	/* ---------------------------------------------------------------------
	 * AJAX handlers
	 * ------------------------------------------------------------------- */

	public static function ajax_submit_order() {
		self::verify();
		$order  = self::order_from_request();
		$result = self::submit_order_internal( $order, 'individual' );
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( array( 'message' => isset( $result['error'] ) ? $result['error'] : __( 'Submission failed.', 'envoice-einvoice' ) ) );
		}
		$fresh = wc_get_order( $order->get_id() );
		wp_send_json_success( array( 'status' => $fresh ? (string) $fresh->get_meta( '_envoice_status' ) : '' ) );
	}

	public static function ajax_consolidate_order() {
		self::verify();
		$order  = self::order_from_request();
		$result = self::submit_order_internal( $order, 'consolidated' );
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( array( 'message' => isset( $result['error'] ) ? $result['error'] : __( 'Recording failed.', 'envoice-einvoice' ) ) );
		}
		$fresh = wc_get_order( $order->get_id() );
		wp_send_json_success( array( 'status' => $fresh ? (string) $fresh->get_meta( '_envoice_status' ) : '' ) );
	}

	public static function ajax_save_buyer() {
		self::verify();
		$order   = self::order_from_request();
		$tin     = isset( $_POST['tin'] ) ? sanitize_text_field( wp_unslash( $_POST['tin'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in self::verify().
		$id_type = isset( $_POST['id_type'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['id_type'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in self::verify().
		if ( ! in_array( $id_type, array( 'BRN', 'NRIC', 'PASSPORT', 'ARMY' ), true ) ) {
			$id_type = '';
		}
		$id_value = isset( $_POST['id_value'] ) ? sanitize_text_field( wp_unslash( $_POST['id_value'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in self::verify().
		$name     = isset( $_POST['buyer_name'] ) ? sanitize_text_field( wp_unslash( $_POST['buyer_name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in self::verify().
		$order->update_meta_data( '_envoice_tin', $tin );
		$order->update_meta_data( '_envoice_id_type', $id_type );
		$order->update_meta_data( '_envoice_id_value', $id_value );
		$order->update_meta_data( '_envoice_buyer_name', $name );
		$order->save();
		wp_send_json_success( array( 'saved' => true ) );
	}

	public static function ajax_lookup_tin() {
		self::verify();
		$id_type  = isset( $_POST['id_type'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['id_type'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in self::verify().
		$id_value = isset( $_POST['id_value'] ) ? sanitize_text_field( wp_unslash( $_POST['id_value'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in self::verify().
		if ( ! in_array( $id_type, array( 'BRN', 'NRIC', 'PASSPORT', 'ARMY' ), true ) ) {
			$id_type = 'BRN';
		}
		if ( '' === $id_value ) {
			wp_send_json_error( array( 'message' => __( 'Enter an ID value first.', 'envoice-einvoice' ) ) );
		}
		$res = Envoice_Api::post( '/lookup-tin', array(
			'idType'  => $id_type,
			'idValue' => $id_value,
		) );
		if ( ! $res['ok'] ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		wp_send_json_success( array( 'tin' => isset( $res['body']['tin'] ) ? (string) $res['body']['tin'] : '' ) );
	}

	public static function ajax_creditnote() {
		self::verify();
		$order   = self::order_from_request();
		$refunds = Envoice_Payload::refunds( $order );
		if ( empty( $refunds ) ) {
			wp_send_json_error( array( 'message' => __( 'No refunds on this order yet.', 'envoice-einvoice' ) ) );
		}
		$res = Envoice_Api::post( '/creditnote', array(
			'orderId'     => $order->get_id(),
			'orderNumber' => (string) $order->get_order_number(),
			'refunds'     => $refunds,
		) );
		if ( ! $res['ok'] ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		$counts = self::merge_creditnote_response( $order, $res['body'] );
		wp_send_json_success( array(
			'filed'   => $counts['filed'],
			'applied' => $counts['applied'],
			'skipped' => isset( $res['body']['skipped'] ) ? (int) $res['body']['skipped'] : 0,
		) );
	}

	public static function ajax_cancel() {
		self::verify();
		$order   = self::order_from_request();
		$sale_id = isset( $_POST['sale_id'] ) ? sanitize_text_field( wp_unslash( $_POST['sale_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in self::verify().
		$reason  = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in self::verify().
		if ( strlen( $reason ) < 5 ) {
			wp_send_json_error( array( 'message' => __( 'Please give a cancellation reason of at least 5 characters.', 'envoice-einvoice' ) ) );
		}
		$body = array( 'reason' => $reason );
		if ( '' !== $sale_id ) {
			$body['saleId'] = $sale_id;
		} else {
			$body['orderId'] = $order->get_id();
		}
		$res = Envoice_Api::post( '/cancel', $body );
		if ( ! $res['ok'] ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		if ( '' !== $sale_id ) {
			// Targeted a specific document. If it is one of our credit notes, mark it; else the invoice.
			$cns        = self::get_cns( $order );
			$matched_cn = false;
			foreach ( $cns as &$cn ) {
				if ( isset( $cn['saleId'] ) && (string) $cn['saleId'] === $sale_id ) {
					$cn['status'] = 'CANCELLED';
					$matched_cn   = true;
				}
			}
			unset( $cn );
			if ( $matched_cn ) {
				$order->update_meta_data( '_envoice_cns', wp_json_encode( array_values( $cns ) ) );
			} else {
				$order->update_meta_data( '_envoice_status', 'CANCELLED' );
			}
			$order->save();
		} else {
			$order->update_meta_data( '_envoice_status', 'CANCELLED' );
			$order->save();
		}
		wp_send_json_success( array( 'ok' => true ) );
	}

	public static function ajax_refresh() {
		self::verify();
		$res = self::sync_history();
		if ( ! $res['ok'] ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		wp_send_json_success( array( 'updated' => $res['updated'] ) );
	}

	/**
	 * Bring the orders here in line with the latest documents at envoice.
	 *
	 * @return array{ok:bool,error?:string,updated?:int}
	 */
	public static function sync_history() {
		// Nudge the server to sync pending docs with LHDN, then pull the fresh history.
		Envoice_Api::post( '/refresh-status', array() );
		$res = Envoice_Api::get( '/history' );
		if ( ! $res['ok'] ) {
			return array( 'ok' => false, 'error' => $res['error'] );
		}
		$rows    = isset( $res['body']['history'] ) && is_array( $res['body']['history'] ) ? $res['body']['history'] : array();
		$updated = 0;
		foreach ( $rows as $row ) {
			$is_cn = ! empty( $row['isCreditNote'] ) || ! empty( $row['refundId'] );
			if ( $is_cn ) {
				$refund_id = isset( $row['refundId'] ) ? absint( $row['refundId'] ) : 0;
				if ( ! $refund_id ) {
					continue;
				}
				$refund = wc_get_order( $refund_id );
				if ( ! $refund ) {
					continue;
				}
				$parent_id = $refund->get_parent_id();
				$parent    = $parent_id ? wc_get_order( $parent_id ) : null;
				if ( ! $parent ) {
					continue;
				}
				self::update_cn_from_row( $parent, $row );
				$updated++;
			} else {
				$order_id = isset( $row['orderId'] ) ? absint( $row['orderId'] ) : 0;
				if ( ! $order_id ) {
					continue;
				}
				$order = wc_get_order( $order_id );
				if ( ! $order ) {
					continue;
				}
				// Do not clobber the order's current document with a different (superseded) sale. A refused or
				// cancelled one is the exception: envoice lists what replaced it, such as a correction made there.
				$stored   = (string) $order->get_meta( '_envoice_sale_id' );
				$row_sale = isset( $row['saleId'] ) ? (string) $row['saleId'] : '';
				$ended    = in_array( (string) $order->get_meta( '_envoice_status' ), array( 'REJECTED', 'FAILED', 'CANCELLED' ), true );
				if ( ! $ended && '' !== $stored && '' !== $row_sale && $stored !== $row_sale ) {
					continue;
				}
				$row_status = isset( $row['status'] ) ? (string) $row['status'] : '';
				if ( '' !== $row_status ) {
					$order->update_meta_data( '_envoice_status', $row_status );
				}
				if ( '' !== $row_sale ) {
					$order->update_meta_data( '_envoice_sale_id', $row_sale );
				}
				$order->update_meta_data( '_envoice_error', isset( $row['error'] ) && is_string( $row['error'] ) ? sanitize_text_field( $row['error'] ) : '' );
				$order->update_meta_data( '_envoice_uuid', isset( $row['lhdnUuid'] ) ? (string) $row['lhdnUuid'] : '' );
				$order->update_meta_data( '_envoice_qr_link', isset( $row['lhdnQrLink'] ) ? (string) $row['lhdnQrLink'] : '' );
				$order->save();
				$updated++;
			}
		}
		return array( 'ok' => true, 'updated' => $updated );
	}

	public static function ajax_receipt() {
		check_ajax_referer( 'envoice_admin', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( -1 );
		}
		$sale_id  = isset( $_GET['sale_id'] ) ? sanitize_text_field( wp_unslash( $_GET['sale_id'] ) ) : '';
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		if ( '' === $sale_id ) {
			wp_die( esc_html__( 'Missing sale id.', 'envoice-einvoice' ) );
		}
		$pdf = Envoice_Api::get_raw( '/receipt?saleId=' . rawurlencode( $sale_id ) );
		if ( null === $pdf ) {
			wp_die( esc_html__( 'Could not fetch the receipt PDF.', 'envoice-einvoice' ) );
		}
		$order  = $order_id ? wc_get_order( $order_id ) : null;
		$number = $order ? $order->get_order_number() : $sale_id;
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="e-invoice-' . sanitize_file_name( $number ) . '.pdf"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw PDF stream.
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Shared helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Submit or record an order. Shared by AJAX, bulk actions, and Envoice_Hooks.
	 * Idempotent: skips when the order already carries a live document status.
	 *
	 * @param WC_Order $order
	 * @param string   $mode  'individual' or 'consolidated'.
	 * @return array{ok:bool,error?:string,skipped?:bool}
	 */
	public static function submit_order_internal( $order, $mode ) {
		if ( ! Envoice_Api::connected() ) {
			return array( 'ok' => false, 'error' => __( 'Not connected to envoice yet.', 'envoice-einvoice' ) );
		}
		$existing = (string) $order->get_meta( '_envoice_status' );
		// NOT_FILED is a recorded walk-in the plan's walk-in limit left out; submitting again cannot file it.
		if ( in_array( $existing, array( 'SUBMITTED', 'VALIDATED', 'RECORDED', 'CONSOLIDATED', 'NOT_FILED' ), true ) ) {
			return array( 'ok' => true, 'skipped' => true );
		}
		$payload = Envoice_Payload::order( $order );
		if ( 'consolidated' === $mode ) {
			$res = Envoice_Api::post( '/consolidate', array( 'order' => $payload ) );
		} else {
			$body  = array( 'order' => $payload );
			$buyer = Envoice_Payload::buyer( $order );
			if ( $buyer ) {
				$body['buyer'] = $buyer;
			}
			$res = Envoice_Api::post( '/submit', $body );
		}
		if ( ! $res['ok'] ) {
			return array( 'ok' => false, 'status' => $res['status'], 'error' => $res['error'] );
		}
		self::apply_document_response( $order, $res['body'] );
		Envoice_Hooks::credit_earlier_refunds( $order );
		return array( 'ok' => true );
	}

	/** Write the document metas from a /submit or /consolidate response. PAID maps to RECORDED. */
	private static function apply_document_response( $order, $body ) {
		$status = isset( $body['status'] ) ? (string) $body['status'] : '';
		if ( 'PAID' === $status ) {
			$status = 'RECORDED';
		}
		if ( isset( $body['saleId'] ) ) {
			$order->update_meta_data( '_envoice_sale_id', (string) $body['saleId'] );
		}
		if ( '' !== $status ) {
			$order->update_meta_data( '_envoice_status', $status );
		}
		$order->delete_meta_data( '_envoice_error' );
		$order->update_meta_data( '_envoice_uuid', isset( $body['lhdnUuid'] ) ? (string) $body['lhdnUuid'] : '' );
		$order->update_meta_data( '_envoice_qr_link', isset( $body['lhdnQrLink'] ) ? (string) $body['lhdnQrLink'] : '' );
		$order->save();
	}

	/**
	 * Record a /creditnote response on the order. A refund netted out of the monthly pool before
	 * filing comes back in applied[]: nothing went to LHDN, so it is listed as APPLIED.
	 *
	 * @return array{filed:int,applied:int}
	 */
	public static function merge_creditnote_response( $order, $body ) {
		$filed   = isset( $body['filed'] ) && is_array( $body['filed'] ) ? $body['filed'] : array();
		$applied = isset( $body['applied'] ) && is_array( $body['applied'] ) ? $body['applied'] : array();
		$rows    = $filed;
		foreach ( $applied as $row ) {
			if ( isset( $row['refundId'] ) ) {
				$rows[] = array( 'refundId' => $row['refundId'], 'status' => 'APPLIED' );
			}
		}
		self::merge_cns( $order, $rows );
		return array( 'filed' => count( $filed ), 'applied' => count( $applied ) );
	}

	/** Merge credit note rows into _envoice_cns, deduped by refundId (newest wins). */
	public static function merge_cns( $order, $filed ) {
		$existing = self::get_cns( $order );
		$by_refund = array();
		foreach ( $existing as $cn ) {
			if ( isset( $cn['refundId'] ) ) {
				$by_refund[ (string) $cn['refundId'] ] = $cn;
			}
		}
		foreach ( (array) $filed as $cn ) {
			if ( ! isset( $cn['refundId'] ) ) {
				continue;
			}
			$by_refund[ (string) $cn['refundId'] ] = array(
				'refundId' => $cn['refundId'],
				'saleId'   => isset( $cn['saleId'] ) ? $cn['saleId'] : '',
				'status'   => isset( $cn['status'] ) ? $cn['status'] : '',
				'lhdnUuid' => isset( $cn['lhdnUuid'] ) ? $cn['lhdnUuid'] : '',
			);
		}
		$order->update_meta_data( '_envoice_cns', wp_json_encode( array_values( $by_refund ) ) );
		$order->save();
	}

	/** Update a single CN entry (matched by refundId) from a /history row. */
	private static function update_cn_from_row( $order, $row ) {
		$refund_id = isset( $row['refundId'] ) ? (string) $row['refundId'] : '';
		if ( '' === $refund_id ) {
			return;
		}
		$cns   = self::get_cns( $order );
		$found = false;
		foreach ( $cns as &$cn ) {
			if ( isset( $cn['refundId'] ) && (string) $cn['refundId'] === $refund_id ) {
				$cn['status']   = isset( $row['status'] ) ? (string) $row['status'] : ( isset( $cn['status'] ) ? $cn['status'] : '' );
				$cn['saleId']   = isset( $row['saleId'] ) ? (string) $row['saleId'] : ( isset( $cn['saleId'] ) ? $cn['saleId'] : '' );
				$cn['lhdnUuid'] = isset( $row['lhdnUuid'] ) ? (string) $row['lhdnUuid'] : ( isset( $cn['lhdnUuid'] ) ? $cn['lhdnUuid'] : '' );
				$found          = true;
			}
		}
		unset( $cn );
		if ( ! $found ) {
			$cns[] = array(
				'refundId' => $refund_id,
				'saleId'   => isset( $row['saleId'] ) ? (string) $row['saleId'] : '',
				'status'   => isset( $row['status'] ) ? (string) $row['status'] : '',
				'lhdnUuid' => isset( $row['lhdnUuid'] ) ? (string) $row['lhdnUuid'] : '',
			);
		}
		$order->update_meta_data( '_envoice_cns', wp_json_encode( array_values( $cns ) ) );
		$order->save();
	}

	private static function get_cns( $order ) {
		$cns = json_decode( (string) $order->get_meta( '_envoice_cns' ), true );
		return is_array( $cns ) ? $cns : array();
	}

	private static function has_active_cn( $cns ) {
		foreach ( (array) $cns as $cn ) {
			$s = isset( $cn['status'] ) ? (string) $cn['status'] : '';
			if ( in_array( $s, array( 'VALIDATED', 'SUBMITTED' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/** [colorKey, label] for a status, or null when there is nothing to show. */
	private static function badge_meta( $status ) {
		switch ( $status ) {
			case 'VALIDATED':
				return array( 'green', __( 'Validated', 'envoice-einvoice' ) );
			case 'SUBMITTED':
				return array( 'amber', __( 'Pending', 'envoice-einvoice' ) );
			case 'RECORDED':
				return array( 'blue', __( 'Awaiting consolidation', 'envoice-einvoice' ) );
			case 'CONSOLIDATED':
				return array( 'blue', __( 'Consolidated', 'envoice-einvoice' ) );
			case 'REJECTED':
				return array( 'red', __( 'Rejected', 'envoice-einvoice' ) );
			case 'FAILED':
				return array( 'red', __( 'Failed', 'envoice-einvoice' ) );
			case 'CANCELLED':
				return array( 'gray', __( 'Cancelled', 'envoice-einvoice' ) );
			case 'NOT_FILED':
				return array( 'red', __( 'Not filed', 'envoice-einvoice' ) );
			case 'APPLIED':
				return array( 'blue', __( 'Applied to monthly e-invoice', 'envoice-einvoice' ) );
			default:
				return null;
		}
	}

	private static function badge_html( $status ) {
		$m = self::badge_meta( $status );
		if ( ! $m ) {
			return '';
		}
		return '<span class="envoice-badge envoice-badge-' . esc_attr( $m[0] ) . '">' . esc_html( $m[1] ) . '</span>';
	}

	private static function status_cell_html( $order ) {
		$status = (string) $order->get_meta( '_envoice_status' );
		$html   = self::badge_html( $status );
		if ( '' === $html ) {
			$html = '<span class="envoice-muted">' . esc_html( '-' ) . '</span>';
		}
		$cns = self::get_cns( $order );
		if ( ! empty( $cns ) ) {
			$latest = end( $cns );
			$cm     = self::badge_meta( isset( $latest['status'] ) ? (string) $latest['status'] : '' );
			$color  = $cm ? $cm[0] : 'gray';
			$html  .= ' <span class="envoice-badge envoice-badge-' . esc_attr( $color ) . '" title="' . esc_attr__( 'Credit note', 'envoice-einvoice' ) . '">' . esc_html__( 'CN', 'envoice-einvoice' ) . '</span>';
		}
		return $html;
	}

	private static function verify() {
		check_ajax_referer( 'envoice_admin', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'envoice-einvoice' ) ), 403 );
		}
	}

	private static function order_from_request() {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in self::verify().
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof WC_Order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'envoice-einvoice' ) ), 404 );
		}
		return $order;
	}
}
