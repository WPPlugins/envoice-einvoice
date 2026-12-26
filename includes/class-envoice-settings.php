<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings page (WooCommerce > envoice e-Invoice): pairing with envoice via the connect
 * popup + claim-status polling, automation rules, checkout field and email toggles.
 * Auto-submit rules are evaluated HERE in the plugin (WP hooks fire on this server),
 * unlike Shopify where the webhook lands on envoice's server.
 */
class Envoice_Settings {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_envoice_save_settings', array( __CLASS__, 'save' ) );
		add_action( 'wp_ajax_envoice_connect_start', array( __CLASS__, 'ajax_connect_start' ) );
		add_action( 'wp_ajax_envoice_connect_poll', array( __CLASS__, 'ajax_connect_poll' ) );
		add_action( 'wp_ajax_envoice_connect_decide', array( __CLASS__, 'ajax_connect_decide' ) );
		add_action( 'wp_ajax_envoice_disconnect', array( __CLASS__, 'ajax_disconnect' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest' ) );
	}

	// The approve key is the second pairing secret (approval flow, envoice plan
	// docs/plans/2026-11-connect-binding). The claim travels in the popup URL, so anyone holding
	// that URL can ask to pair; only this install, which holds the approve key, can approve.
	// It stays in a non-autoload option and only leaves this server inside the server-to-server
	// claim-approve call: never in a URL, a log line, the page or a JS global.
	private static function mint_pairing_secrets() {
		$claim       = bin2hex( random_bytes( 16 ) );
		$approve_key = bin2hex( random_bytes( 32 ) );
		update_option( 'envoice_claim_token', $claim, false );
		update_option( 'envoice_approve_key', $approve_key, false );
		return array( $claim, $approve_key );
	}

	private static function clear_pairing_secrets() {
		delete_option( 'envoice_claim_token' );
		delete_option( 'envoice_approve_key' );
	}

	// Anti-squatting proof of install. The envoice server fetches
	// {site}/?rest_route=/envoice/v1/claim-check during the merchant's claim in the connect
	// popup and compares this hash to the claim it was handed, proving the pairing request
	// comes from the real plugin install (a squatter cannot know the claim token). Only
	// SHA-256 hashes are exposed here, never the claim token or the approve key. The approve
	// key hash lets envoice trust the hash sent to the unauthenticated /register.
	public static function register_rest() {
		register_rest_route( 'envoice/v1', '/claim-check', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => array( __CLASS__, 'rest_claim_check' ),
		) );
	}

	public static function rest_claim_check() {
		$claim = (string) get_option( 'envoice_claim_token', '' );
		if ( '' === $claim ) {
			return new WP_REST_Response( array( 'error' => 'no-claim' ), 404 );
		}
		$body        = array( 'check' => hash( 'sha256', $claim ) );
		$approve_key = (string) get_option( 'envoice_approve_key', '' );
		if ( '' !== $approve_key ) {
			$body['approveKeyHash'] = hash( 'sha256', $approve_key );
		}
		return new WP_REST_Response( $body, 200 );
	}

	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'envoice e-Invoice', 'envoice-einvoice' ),
			__( 'envoice e-Invoice', 'envoice-einvoice' ),
			'manage_woocommerce',
			'envoice-einvoice',
			array( __CLASS__, 'render' )
		);
	}

	public static function assets( $hook ) {
		$is_orders = in_array( $hook, array( 'edit.php', 'post.php', 'woocommerce_page_wc-orders' ), true );
		if ( 'woocommerce_page_envoice-einvoice' !== $hook && ! $is_orders ) {
			return;
		}
		wp_enqueue_script( 'envoice-admin', ENVOICE_PLUGIN_URL . 'assets/admin.js', array( 'jquery' ), ENVOICE_VERSION, true );
		wp_enqueue_style( 'envoice-admin', ENVOICE_PLUGIN_URL . 'assets/admin.css', array(), ENVOICE_VERSION );
		wp_localize_script( 'envoice-admin', 'envoiceAdmin', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'envoice_admin' ),
			'i18n'    => array(
				'confirmCancel'   => __( 'Cancel this validated e-invoice with LHDN? This cannot be undone.', 'envoice-einvoice' ),
				'confirmCancelCn' => __( 'Cancel this credit note with LHDN? This cannot be undone.', 'envoice-einvoice' ),
				'working'         => __( 'Working...', 'envoice-einvoice' ),
				'reason'          => __( 'Cancellation reason', 'envoice-einvoice' ),
				/* translators: 1: envoice shop name, 2: masked email of the person asking to connect */
				'pendingPrompt'   => __( 'Connect to envoice shop %1$s, requested by %2$s?', 'envoice-einvoice' ),
				'waiting'         => __( 'Waiting for you to finish in the popup...', 'envoice-einvoice' ),
				'declined'        => __( 'Request declined.', 'envoice-einvoice' ),
				'connected'       => __( 'Connected. Reloading...', 'envoice-einvoice' ),
				'timedOut'        => __( 'Timed out. Please try again.', 'envoice-einvoice' ),
				'updateRequired'  => __( 'Update the plugin to connect new stores.', 'envoice-einvoice' ),
				'failed'          => __( 'Could not reach envoice. Please try again.', 'envoice-einvoice' ),
			),
		) );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$connected = Envoice_Api::connected();
		$status    = null;
		if ( $connected ) {
			$res = Envoice_Api::get( '/status' );
			if ( $res['ok'] ) {
				$status = $res['body'];
			} elseif ( 401 === $res['status'] ) {
				$connected = false; // token revoked server-side
			}
		}
		$opt = function ( $k, $d = '' ) {
			return get_option( $k, $d );
		};
		?>
		<div class="wrap envoice-settings">
			<h1><?php esc_html_e( 'envoice e-Invoice', 'envoice-einvoice' ); ?></h1>

			<div class="card" style="max-width:680px;">
				<h2><?php esc_html_e( 'Connection', 'envoice-einvoice' ); ?></h2>
				<?php if ( $connected && $status ) : ?>
					<p>
						<span class="envoice-badge envoice-badge-green"><?php esc_html_e( 'Connected', 'envoice-einvoice' ); ?></span>
						<?php /* translators: %s: envoice shop name */ echo esc_html( sprintf( __( 'Linked to %s', 'envoice-einvoice' ), $status['envoiceShopName'] ) ); ?>
						<?php if ( ! empty( $status['sandboxMode'] ) ) : ?>
							<span class="envoice-badge envoice-badge-amber"><?php esc_html_e( 'Sandbox', 'envoice-einvoice' ); ?></span>
						<?php endif; ?>
					</p>
					<?php if ( ! empty( $status['usage'] ) ) : ?>
						<p><?php echo esc_html( sprintf(
							/* translators: 1: plan name, 2: documents used, 3: document limit or "unlimited" */
							__( 'Plan: %1$s. %2$d of %3$s documents used this period.', 'envoice-einvoice' ),
							$status['usage']['planName'],
							$status['usage']['used'],
							$status['usage']['limit'] >= 999999 ? __( 'unlimited', 'envoice-einvoice' ) : $status['usage']['limit']
						) ); ?></p>
						<?php $walk_in = isset( $status['usage']['walkIn'] ) && is_array( $status['usage']['walkIn'] ) ? $status['usage']['walkIn'] : null; ?>
						<?php if ( $walk_in ) : ?>
							<p><?php echo esc_html(
								'unlimited' === $walk_in['allowance']
									/* translators: %d: walk-in sales recorded this month */
									? sprintf( __( '%d consolidated sales this month, unlimited.', 'envoice-einvoice' ), (int) $walk_in['recorded'] )
									/* translators: 1: walk-in sales recorded this month, 2: the plan's monthly walk-in allowance */
									: sprintf( __( '%1$d of %2$d consolidated sales this month.', 'envoice-einvoice' ), (int) $walk_in['recorded'], (int) $walk_in['allowance'] )
							); ?></p>
						<?php endif; ?>
					<?php endif; ?>
					<p>
						<button type="button" class="button" id="envoice-disconnect"><?php esc_html_e( 'Disconnect', 'envoice-einvoice' ); ?></button>
					</p>
				<?php else : ?>
					<p><?php esc_html_e( 'Connect this store to your envoice account to start filing LHDN e-invoices. A popup opens: sign in and pick your shop. If envoice asks for approval, approve the request on this page.', 'envoice-einvoice' ); ?></p>
					<?php if ( 'yes' === get_option( 'envoice_update_required', 'no' ) ) : ?>
						<div class="notice notice-warning inline"><p><?php esc_html_e( 'Update the plugin to connect new stores.', 'envoice-einvoice' ); ?></p></div>
					<?php endif; ?>
					<p>
						<button type="button" class="button button-primary" id="envoice-connect" data-awaiting="<?php echo '' !== get_option( 'envoice_claim_token', '' ) ? '1' : '0'; ?>"><?php esc_html_e( 'Connect to envoice', 'envoice-einvoice' ); ?></button>
						<span id="envoice-connect-status" style="margin-left:8px;"></span>
					</p>
					<div id="envoice-pending" class="envoice-pending" hidden>
						<p class="envoice-pending-text"></p>
						<p>
							<button type="button" class="button button-primary" data-envoice-decision="approve"><?php esc_html_e( 'Approve', 'envoice-einvoice' ); ?></button>
							<button type="button" class="button" data-envoice-decision="decline"><?php esc_html_e( 'Decline', 'envoice-einvoice' ); ?></button>
						</p>
					</div>
					<p class="description">
						<?php
						printf(
							/* translators: %s: envoice signup URL */
							esc_html__( 'No account yet? Create one free at %s first.', 'envoice-einvoice' ),
							'<a href="' . esc_url( Envoice_Api::base() . '/signup?ref=woo' ) . '" target="_blank" rel="noreferrer">envoice.my</a>'
						);
						?>
					</p>
				<?php endif; ?>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="envoice_save_settings" />
				<?php wp_nonce_field( 'envoice_save_settings' ); ?>

				<div class="card" style="max-width:680px;">
					<h2><?php esc_html_e( 'Automation', 'envoice-einvoice' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Auto-submit paid orders', 'envoice-einvoice' ); ?></th>
							<td>
								<label><input type="checkbox" name="auto_submit" value="yes" <?php checked( $opt( 'envoice_auto_submit', 'no' ), 'yes' ); ?> />
								<?php esc_html_e( 'File automatically when an order is paid', 'envoice-einvoice' ); ?></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Submission mode', 'envoice-einvoice' ); ?></th>
							<td>
								<select name="auto_mode">
									<option value="individual" <?php selected( $opt( 'envoice_auto_mode', 'individual' ), 'individual' ); ?>><?php esc_html_e( 'Individual e-invoice per order', 'envoice-einvoice' ); ?></option>
									<option value="consolidated" <?php selected( $opt( 'envoice_auto_mode', 'individual' ), 'consolidated' ); ?>><?php esc_html_e( 'Record for monthly consolidated e-invoice (B2C)', 'envoice-einvoice' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( 'Consolidated: orders are pooled and you file ONE monthly e-invoice from the envoice portal. Orders with a buyer TIN, above RM10,000, or in foreign currency always file individually.', 'envoice-einvoice' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Skip non-MYR orders', 'envoice-einvoice' ); ?></th>
							<td>
								<label><input type="checkbox" name="skip_non_myr" value="yes" <?php checked( $opt( 'envoice_skip_non_myr', 'yes' ), 'yes' ); ?> />
								<?php esc_html_e( 'Do not auto-submit foreign-currency orders (submit them manually instead)', 'envoice-einvoice' ); ?></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Minimum order total', 'envoice-einvoice' ); ?></th>
							<td>
								<input type="number" step="0.01" min="0" name="min_total" value="<?php echo esc_attr( $opt( 'envoice_min_total', '' ) ); ?>" placeholder="0.00" />
								<p class="description"><?php esc_html_e( 'Only auto-submit orders at or above this amount. Leave empty for all orders.', 'envoice-einvoice' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Auto credit notes', 'envoice-einvoice' ); ?></th>
							<td>
								<label><input type="checkbox" name="auto_cn" value="yes" <?php checked( $opt( 'envoice_auto_cn', 'yes' ), 'yes' ); ?> />
								<?php esc_html_e( 'File an LHDN credit note automatically when a refund is created', 'envoice-einvoice' ); ?></label>
							</td>
						</tr>
					</table>
				</div>

				<div class="card" style="max-width:680px;">
					<h2><?php esc_html_e( 'Checkout and emails', 'envoice-einvoice' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Buyer TIN at checkout', 'envoice-einvoice' ); ?></th>
							<td>
								<label><input type="checkbox" name="checkout_tin" value="yes" <?php checked( $opt( 'envoice_checkout_tin', 'yes' ), 'yes' ); ?> />
								<?php esc_html_e( 'Show optional "Request e-invoice" fields (TIN + registration number) at checkout', 'envoice-einvoice' ); ?></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'QR in customer emails', 'envoice-einvoice' ); ?></th>
							<td>
								<label><input type="checkbox" name="email_qr" value="yes" <?php checked( $opt( 'envoice_email_qr', 'yes' ), 'yes' ); ?> />
								<?php esc_html_e( 'Add the LHDN validation link to customer order emails once the e-invoice is validated', 'envoice-einvoice' ); ?></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Attach receipt PDF', 'envoice-einvoice' ); ?></th>
							<td>
								<label><input type="checkbox" name="email_attach_pdf" value="yes" <?php checked( $opt( 'envoice_email_attach_pdf', 'no' ), 'yes' ); ?> />
								<?php esc_html_e( 'Attach the e-invoice receipt PDF to the customer completed-order email (when validated)', 'envoice-einvoice' ); ?></label>
							</td>
						</tr>
					</table>
				</div>

				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save settings', 'envoice-einvoice' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	public static function save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( -1 );
		}
		check_admin_referer( 'envoice_save_settings' );
		$yes_no = function ( $k ) {
			return isset( $_POST[ $k ] ) && 'yes' === $_POST[ $k ] ? 'yes' : 'no'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
		};
		update_option( 'envoice_auto_submit', $yes_no( 'auto_submit' ) );
		update_option( 'envoice_auto_mode', in_array( $_POST['auto_mode'] ?? '', array( 'individual', 'consolidated' ), true ) ? sanitize_key( $_POST['auto_mode'] ) : 'individual' );
		update_option( 'envoice_skip_non_myr', $yes_no( 'skip_non_myr' ) );
		update_option( 'envoice_min_total', is_numeric( $_POST['min_total'] ?? '' ) ? (string) floatval( $_POST['min_total'] ) : '' );
		update_option( 'envoice_auto_cn', $yes_no( 'auto_cn' ) );
		update_option( 'envoice_checkout_tin', $yes_no( 'checkout_tin' ) );
		update_option( 'envoice_email_qr', $yes_no( 'email_qr' ) );
		update_option( 'envoice_email_attach_pdf', $yes_no( 'email_attach_pdf' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=envoice-einvoice&saved=1' ) );
		exit;
	}

	// Pairing step 1: register this site (with a fresh claim code the plugin mints) and hand
	// the popup URL back to the browser.
	public static function ajax_connect_start() {
		check_ajax_referer( 'envoice_admin', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		list( $claim, $approve_key ) = self::mint_pairing_secrets();
		$res = Envoice_Api::post( '/register', array(
			'siteUrl'        => Envoice_Api::site_url(),
			'claimToken'     => $claim,
			'approveKeyHash' => hash( 'sha256', $approve_key ),
			'storeName'      => get_bloginfo( 'name' ),
			'wooVersion'     => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'pluginVersion'  => ENVOICE_VERSION,
		), false );
		if ( ! $res['ok'] ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		// A server that wants a newer plugin says so here; servers without approval omit it.
		$update_required = ! empty( $res['body']['updateRequired'] );
		update_option( 'envoice_update_required', $update_required ? 'yes' : 'no', false );
		wp_send_json_success( array(
			'popupUrl'       => Envoice_Api::public_base() . '/woo/connect?site=' . rawurlencode( Envoice_Api::site_url() ) . '&claim=' . rawurlencode( $claim ),
			'updateRequired' => $update_required,
		) );
	}

	// Pairing step 2: poll while unpaired. Two server modes answer here:
	// - approval: a request made in the popup comes back as `pending` for the store admin to
	//   approve or decline (see ajax_connect_decide); the token never comes from this call.
	// - legacy (approval off): once the merchant has claimed the site, the per-store token
	//   comes back exactly once and is stored in wp_options.
	public static function ajax_connect_poll() {
		check_ajax_referer( 'envoice_admin', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		$claim = (string) get_option( 'envoice_claim_token', '' );
		if ( '' === $claim ) {
			wp_send_json_error( array( 'message' => 'no-claim' ) );
		}
		$res = Envoice_Api::post( '/claim-status', array(
			'siteUrl'    => Envoice_Api::site_url(),
			'claimToken' => $claim,
		), false );
		if ( 404 === $res['status'] ) {
			// Claim unknown or expired on envoice: stop polling until the next Connect click. That click may
			// have come while this answer was on its way, and its new secrets have to stay.
			wp_cache_delete( 'envoice_claim_token', 'options' );
			if ( get_option( 'envoice_claim_token', '' ) !== $claim ) {
				wp_send_json_success( array( 'paired' => false ) );
			}
			self::clear_pairing_secrets();
			wp_send_json_error( array( 'message' => $res['error'], 'stop' => true ) );
		}
		if ( ! $res['ok'] ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		if ( empty( $res['body']['paired'] ) ) {
			$pending = isset( $res['body']['pending'] ) && is_array( $res['body']['pending'] ) ? $res['body']['pending'] : null;
			if ( $pending && isset( $pending['requestId'] ) && self::valid_request_id( $pending['requestId'] ) ) {
				wp_send_json_success( array(
					'paired'  => false,
					'pending' => array(
						'requestId' => (string) $pending['requestId'],
						'shopName'  => sanitize_text_field( (string) ( $pending['shopName'] ?? '' ) ),
						'requester' => sanitize_text_field( (string) ( $pending['requester'] ?? '' ) ),
					),
				) );
			}
			wp_send_json_success( array( 'paired' => false ) );
		}
		if ( ! empty( $res['body']['token'] ) ) {
			self::store_token( (string) $res['body']['token'] );
		}
		wp_send_json_success( array( 'paired' => true ) );
	}

	// Pairing step 3 (approval flow): the store admin answers a pending request. The approve key
	// is read from the option here and sent server to server; the browser only sends the
	// request id and the decision.
	public static function ajax_connect_decide() {
		check_ajax_referer( 'envoice_admin', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		$request_id = isset( $_POST['request_id'] ) ? sanitize_text_field( wp_unslash( $_POST['request_id'] ) ) : '';
		$decision   = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		if ( ! self::valid_request_id( $request_id ) || ! in_array( $decision, array( 'approve', 'decline' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request.', 'envoice-einvoice' ) ), 400 );
		}
		$approve_key = (string) get_option( 'envoice_approve_key', '' );
		if ( '' === $approve_key ) {
			wp_send_json_error( array( 'message' => __( 'This connection request has expired. Click Connect to envoice again.', 'envoice-einvoice' ) ) );
		}
		$res = Envoice_Api::post( '/claim-approve', array(
			'siteUrl'    => Envoice_Api::site_url(),
			'requestId'  => $request_id,
			'approveKey' => $approve_key,
			'decision'   => $decision,
		), false );
		if ( ! $res['ok'] ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		if ( ! empty( $res['body']['declined'] ) ) {
			wp_send_json_success( array( 'declined' => true ) );
		}
		if ( empty( $res['body']['token'] ) ) {
			wp_send_json_error( array( 'message' => __( 'envoice request failed.', 'envoice-einvoice' ) ) );
		}
		self::store_token( (string) $res['body']['token'] );
		wp_send_json_success( array( 'paired' => true ) );
	}

	private static function store_token( $token ) {
		update_option( 'envoice_api_token', $token, false );
		self::clear_pairing_secrets();
		delete_option( 'envoice_update_required' );
	}

	// envoice request ids are cuids; this only keeps junk out of the outgoing call.
	private static function valid_request_id( $id ) {
		return is_string( $id ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $id );
	}

	public static function ajax_disconnect() {
		check_ajax_referer( 'envoice_admin', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		Envoice_Api::post( '/disconnect' );
		delete_option( 'envoice_api_token' );
		self::clear_pairing_secrets();
		wp_send_json_success();
	}
}
